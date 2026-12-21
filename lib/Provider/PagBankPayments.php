<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Provider;

use Closure;
use OCA\LibreFinance\Domain\Banking\Connector\ConnectionBinding;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpFailure;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentReceipt;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;
use OCA\LibreFinancePagBank\Client\PagBankClient;
use Throwable;

/**
 * Pix by key or by bank data through the PagBank Transfers API. PagBank has no
 * key lookup (DICT), no bank-side scheduling and no receipt, and requires a
 * notification URL on every transfer: without the connection's webhook URL the
 * capability is off.
 *
 * Idempotency: the request key is both the transfer's reference_id and its
 * x-idempotency-key; before sending, the bank is asked whether that reference
 * already exists, so a retry after a lost answer never pays twice.
 */
final class PagBankPayments implements OutboundPaymentProviderInterface {
    /**
     * @param Closure(BankConnectionContext):PagBankClient $resolver
     * @param Closure(BankConnectionContext):?string $notificationUrl
     */
    public function __construct(
        private readonly Closure $resolver,
        private readonly Closure $notificationUrl,
    ) {
    }

    public function outboundCapabilities(BankConnectionContext $context): array {
        try {
            if (!$this->client($context)->credentials()->paymentsEnabled() || ($this->notificationUrl)($context) === null) {
                return [];
            }
        } catch (Throwable) {
            return [];
        }
        return [PaymentDestination::PIX_KEY, PaymentDestination::PIX_ACCOUNT];
    }

    public function lookupPixKey(BankConnectionContext $context, string $keyType, string $key): PixKeyOwner {
        throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
    }

    public function sendPayment(BankConnectionContext $context, OutboundPayment $payment): OutboundPaymentResult {
        if (!$payment->destination->isPix()) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
        }
        try {
            $client = $this->client($context);
            $url = ($this->notificationUrl)($context);
            $enabled = $client->credentials()->paymentsEnabled();
        } catch (Throwable) {
            // Nothing was sent: the same key may be tried again once the connection is readable.
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_NOT_SENT);
        }
        if (!$enabled || $url === null) {
            // Missing credential files or webhook URL is an operator fix, not a refused payment.
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_NOT_SENT);
        }
        $body = TransfersMapper::body($payment, $url);
        try {
            $existing = $this->byReference($client, $payment->requestKey);
        } catch (Throwable $e) {
            // Nothing was sent by this call; the same key may be tried again.
            throw new OutboundPaymentException(self::readCode($e, OutboundPaymentException::PAYMENT_NOT_SENT));
        }
        if ($existing !== null) {
            return $existing;
        }
        try {
            $answer = $client->transferCreate($body, $payment->requestKey);
        } catch (Throwable $e) {
            if ($e instanceof HttpFailure && $e->status === 409) {
                try {
                    return $this->byReference($client, $payment->requestKey)
                        ?? throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_UNKNOWN);
                } catch (OutboundPaymentException $known) {
                    throw $known;
                } catch (Throwable) {
                    throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_UNKNOWN);
                }
            }
            if ($e instanceof HttpFailure && in_array($e->status, [400, 404, 422], true)) {
                // Refused synchronously: nothing was registered; the bank text helps the operator fix the data.
                return new OutboundPaymentResult($payment->requestKey, OutboundPaymentResult::FAILED, null,
                    TransfersMapper::FAILURE_REJECTED, $e->problem);
            }
            throw new OutboundPaymentException(self::sendCode($e));
        }
        try {
            return TransfersMapper::result($payment->requestKey, $answer);
        } catch (Throwable) {
            // Accepted but not understood: report "sent"; paymentStatus() reads it back.
            return new OutboundPaymentResult($payment->requestKey, OutboundPaymentResult::SENT);
        }
    }

    public function paymentStatus(BankConnectionContext $context, string $requestKey, ?string $bankReference): OutboundPaymentResult {
        try {
            $client = $this->client($context);
        } catch (Throwable) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE);
        }
        try {
            $id = $bankReference === null ? null : TransfersMapper::transferId($bankReference);
            $result = null;
            if ($id !== null) {
                try {
                    $result = TransfersMapper::result($requestKey, $client->transfer($id));
                } catch (HttpFailure $e) {
                    if ($e->status !== 404) {
                        throw $e;
                    }
                    // The bank gave us this id: a 404 alone never proves "not sent"; ask by our key.
                }
            }
            $result ??= $this->byReference($client, $requestKey);
        } catch (Throwable $e) {
            throw new OutboundPaymentException(self::readCode($e, OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE));
        }
        return $result ?? throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_NOT_SENT);
    }

    public function receipt(BankConnectionContext $context, string $bankReference): ?PaymentReceipt {
        return null;
    }

    /** The transfer with our key, null only when the bank's complete answer has none. */
    private function byReference(PagBankClient $client, string $requestKey): ?OutboundPaymentResult {
        $found = $client->transfersByReference($requestKey);
        $mine = array_values(array_filter($found['transfers'],
            static fn (mixed $t): bool => is_array($t) && ($t['reference_id'] ?? null) === $requestKey));
        if (count($mine) > 1) {
            // Two transfers with one key must never be settled automatically.
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_UNKNOWN);
        }
        if ($mine === [] && $found['more']) {
            // A paged answer without ours does not prove it was never sent.
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_UNKNOWN);
        }
        return $mine === [] ? null : TransfersMapper::result($requestKey, $mine[0]);
    }

    private function client(BankConnectionContext $context): PagBankClient {
        try {
            return ConnectionBinding::client($context, PagBankProvider::ID, 'payment', $this->resolver, PagBankClient::class,
                static fn (PagBankClient $c): BankConnectionContext => $c->boundContext());
        } catch (Throwable $e) {
            throw new OutboundPaymentException($e->getMessage() === 'payment_binding_mismatch'
                ? OutboundPaymentException::PAYMENT_ACCESS_REJECTED : OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE);
        }
    }

    private static function readCode(Throwable $e, string $otherwise): string {
        if ($e instanceof OutboundPaymentException) {
            return $e->getMessage();
        }
        return match (true) {
            $e instanceof HttpFailure && $e->status === 429 => OutboundPaymentException::PAYMENT_RATE_LIMITED,
            $e instanceof HttpFailure && in_array($e->status, [401, 403], true) => OutboundPaymentException::PAYMENT_ACCESS_REJECTED,
            default => $otherwise,
        };
    }

    /** After a send that failed without a clear refusal the transfer may exist: unknown, never "not sent". */
    private static function sendCode(Throwable $e): string {
        return match (true) {
            $e instanceof HttpFailure && $e->status === 429 => OutboundPaymentException::PAYMENT_RATE_LIMITED,
            $e instanceof HttpFailure && in_array($e->status, [401, 403], true) => OutboundPaymentException::PAYMENT_ACCESS_REJECTED,
            $e instanceof \DomainException && $e->getMessage() === 'pagbank_credentials_unavailable'
                => OutboundPaymentException::PAYMENT_NOT_SENT,
            default => OutboundPaymentException::PAYMENT_UNKNOWN,
        };
    }
}
