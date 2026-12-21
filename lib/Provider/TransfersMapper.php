<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Provider;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use RuntimeException;

/**
 * Pure rules for Pix sent through the PagBank Transfers API. The transfer's
 * reference_id is the core request key, so a send whose answer was lost is found
 * again; PagBank ids (TRAN_<uuid>) are kept as "TRAN" + 32 hex digits, the
 * shape the core allows for bank references.
 */
final class TransfersMapper {
    public const FAILURE_REJECTED = 'bank_rejected';
    public const FAILURE_NOT_COMPLETED = 'bank_not_completed';
    public const DESCRIPTION_MAX = 72;
    /** Core account types to PagBank's (CC corrente, PP poupança, PG pagamento, CS salário). */
    public const ACCOUNT_TYPES = ['checking' => 'CC', 'savings' => 'PP', 'payment' => 'PG', 'salary' => 'CS'];
    private const TRANSFER_ID = '/^TRAN_([0-9A-Fa-f]{8})-([0-9A-Fa-f]{4})-([0-9A-Fa-f]{4})-([0-9A-Fa-f]{4})-([0-9A-Fa-f]{12})$/D';
    private const BANK_REFERENCE = '/^TRAN([0-9A-F]{32})$/D';
    private const TAX_ID = '/^(?:[0-9]{11}|[0-9]{14})$/D';

    private function __construct() {
    }

    /**
     * Transfer body; invalid data fails before anything is sent.
     *
     * @throws OutboundPaymentException payment_rejected, payment_capability_unsupported
     */
    public static function body(OutboundPayment $payment, string $notificationUrl): array {
        $d = $payment->destination;
        if ($payment->scheduledFor !== null && $payment->scheduledFor->getTimestamp() > time() + 60) {
            // PagBank sends at once; scheduling is the core's job (it calls us on the day).
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
        }
        if ($payment->amountCents < 1 || $payment->amountCents > 999_999_999) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_REJECTED);
        }
        if ($d->method === PaymentDestination::PIX_KEY) {
            $taxId = $payment->payeeTaxId ?? (in_array($d->keyType, ['cpf', 'cnpj'], true) ? $d->key : null);
            if ($taxId === null || !preg_match(self::TAX_ID, $taxId) || $d->key === null) {
                throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_REJECTED);
            }
            $pix = ['key' => $d->key, 'tax_id' => $taxId];
        } elseif ($d->method === PaymentDestination::PIX_ACCOUNT) {
            $type = self::ACCOUNT_TYPES[(string)$d->accountType] ?? null;
            $account = (string)$d->account . ($d->accountDigit ?? '');
            if ($type === null || !preg_match('/^[0-9]{8}$/D', (string)$d->ispb) || !preg_match('/^[0-9]{1,8}$/D', (string)$d->branch)
                || !preg_match('/^[0-9A-Za-z]{1,20}$/D', $account) || !preg_match(self::TAX_ID, (string)$d->holderTaxId)) {
                throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_REJECTED);
            }
            $pix = ['tax_id' => (string)$d->holderTaxId, 'bank_ispb' => (string)$d->ispb, 'bank_branch' => (string)$d->branch,
                'account_number' => $account, 'account_type' => $type];
        } else {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
        }
        if ($d->holderName !== null && trim($d->holderName) !== '') {
            $pix['name'] = mb_substr(trim($d->holderName), 0, 140);
        }
        $body = ['amount' => ['value' => $payment->amountCents, 'currency' => 'BRL'], 'reference_id' => $payment->requestKey,
            'instrument' => ['type' => 'PIX', 'pix' => $pix], 'notification_urls' => [$notificationUrl]];
        $description = self::description($payment->description);
        if ($description !== '') {
            $body['description'] = $description;
        }
        return $body;
    }

    /** "alphanumeric", 1 to 72 characters: letters (accents kept), digits, space and basic punctuation. */
    public static function description(string $text): string {
        $clean = preg_replace('/[^\p{L}\p{N} .,\/-]+/u', ' ', $text) ?? '';
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $clean) ?? ''), 0, self::DESCRIPTION_MAX);
    }

    /** One transfer answer to the core result; the transfer must be the request's. */
    public static function result(string $requestKey, mixed $transfer): OutboundPaymentResult {
        if (!is_array($transfer) || ($transfer['reference_id'] ?? null) !== $requestKey) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $reference = self::bankReference($transfer['id'] ?? null);
        return match (strtoupper((string)($transfer['status'] ?? ''))) {
            'CREATED' => new OutboundPaymentResult($requestKey, OutboundPaymentResult::SENT, $reference),
            'PROCESSING' => new OutboundPaymentResult($requestKey, OutboundPaymentResult::PROCESSING, $reference),
            'SUCCESS' => new OutboundPaymentResult($requestKey, OutboundPaymentResult::PAID, $reference, null, null,
                self::instant($transfer['updated_at'] ?? null) ?? self::instant($transfer['created_at'] ?? null)),
            'FAILED' => new OutboundPaymentResult($requestKey, OutboundPaymentResult::FAILED, $reference,
                self::FAILURE_NOT_COMPLETED, self::message($transfer)),
            'CANCELED', 'CANCELLED' => new OutboundPaymentResult($requestKey, OutboundPaymentResult::CANCELLED, $reference),
            default => throw new RuntimeException('bank_api_response_invalid'),
        };
    }

    public static function bankReference(mixed $transferId): string {
        if (!is_string($transferId) || !preg_match(self::TRANSFER_ID, $transferId, $m)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        return 'TRAN' . strtoupper($m[1] . $m[2] . $m[3] . $m[4] . $m[5]);
    }

    public static function transferId(string $bankReference): ?string {
        if (!preg_match(self::BANK_REFERENCE, $bankReference, $m)) {
            return null;
        }
        $h = $m[1];
        return 'TRAN_' . substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4)
            . '-' . substr($h, 20, 12);
    }

    private static function message(array $transfer): ?string {
        foreach (['error_messages', 'errors'] as $key) {
            $first = $transfer[$key][0] ?? null;
            if (is_array($first) && is_string($first['description'] ?? null)) {
                return mb_substr($first['description'], 0, OutboundPaymentResult::BANK_MESSAGE_MAX_LENGTH);
            }
        }
        return null;
    }

    private static function instant(mixed $value): ?DateTimeImmutable {
        if (!is_string($value)) {
            return null;
        }
        return DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.vP', $value)
            ?: (DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $value) ?: null);
    }
}
