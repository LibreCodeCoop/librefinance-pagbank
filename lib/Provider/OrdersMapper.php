<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Provider;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\Money;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use RuntimeException;

/**
 * Pure rules for boletos issued through the PagBank Orders API
 * ("Criar e pagar pedido com Boleto"). The order and its charge carry our
 * charge id as reference_id, so a charge whose answer was lost is found again.
 */
final class OrdersMapper {
    public const MIN_BOLETO_CENTS = 20;
    public const DAYS_UNTIL_EXPIRATION = 30;
    private const CHARGE_ID_PATTERN = '/^CHAR_[A-Za-z0-9-]{1,59}$/D';

    private function __construct() {
    }

    /**
     * Order body with one boleto charge.
     *
     * @throws DomainException charge_payer_invalid (payer data PagBank requires is missing), charge_rejected (amount)
     */
    public static function boletoOrder(ChargeRequest $request, ?string $notificationUrl): array {
        $payer = $request->payer;
        $text = static fn (?string $v, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v) ?? ''), 0, $max);
        $name = $text($payer->name, 120);
        $street = $text($payer->addressLine, 160);
        $district = $text($payer->district, 60);
        $city = $text($payer->city, 90);
        $region = strtoupper(trim((string)$payer->region));
        $postal = preg_replace('/[^0-9]/', '', (string)$payer->postalCode);
        $email = $payer->email !== null && filter_var($payer->email, FILTER_VALIDATE_EMAIL) !== false ? $payer->email : null;
        if ($payer->taxId === null || $name === '' || $email === null || $street === '' || $district === '' || $city === ''
            || !preg_match('/^[A-Z]{2}$/D', $region) || !is_string($postal) || !preg_match('/^[0-9]{8}$/D', $postal)) {
            throw new DomainException('charge_payer_invalid');
        }
        if ($request->amountCents < self::MIN_BOLETO_CENTS || $request->dueOn === null) {
            throw new DomainException('charge_rejected');
        }
        $description = $text($request->description, 64);
        $order = [
            'reference_id' => $request->chargeId,
            'customer' => ['name' => $name, 'email' => $email, 'tax_id' => $payer->taxId],
            'items' => [['reference_id' => $request->reference, 'name' => $description !== '' ? $description : $request->reference,
                'quantity' => 1, 'unit_amount' => $request->amountCents]],
            'charges' => [[
                'reference_id' => $request->chargeId,
                'description' => $description !== '' ? $description : $request->reference,
                'amount' => ['value' => $request->amountCents, 'currency' => 'BRL'],
                'payment_method' => [
                    'type' => 'BOLETO',
                    'boleto' => [
                        'template' => 'cobranca',
                        'due_date' => $request->dueOn,
                        'days_until_expiration' => self::DAYS_UNTIL_EXPIRATION,
                        'holder' => [
                            'name' => $name,
                            'tax_id' => $payer->taxId,
                            'email' => $email,
                            'address' => [
                                'street' => $street,
                                // The core keeps the number inside the address line.
                                'number' => 'S/N',
                                'locality' => $district,
                                'city' => $city,
                                'region' => $region,
                                'region_code' => $region,
                                'country' => 'Brasil',
                                'postal_code' => $postal,
                            ],
                        ],
                        'instruction_lines' => [
                            'line_1' => 'Referência ' . $request->reference,
                            'line_2' => 'Não receber após ' . self::DAYS_UNTIL_EXPIRATION . ' dias do vencimento',
                        ],
                    ],
                ],
            ]],
        ];
        if ($notificationUrl !== null) {
            $order['notification_urls'] = [$notificationUrl];
        }
        return $order;
    }

    /** The boleto charge of an order answer that is ours, or null when the order has none. */
    public static function chargeOfOrder(mixed $order, ChargeRequest $request): ?array {
        if (!is_array($order) || ($order['reference_id'] ?? null) !== $request->chargeId) {
            return null;
        }
        foreach (is_array($order['charges'] ?? null) ? $order['charges'] : [] as $charge) {
            if (is_array($charge) && ($charge['payment_method']['type'] ?? null) === 'BOLETO') {
                return $charge;
            }
        }
        return null;
    }

    /** One Orders API charge to the core charge object. */
    public static function chargeFrom(mixed $charge, ChargeRequest $request): ProviderCharge {
        if (!is_array($charge) || !is_string($charge['id'] ?? null) || !preg_match(self::CHARGE_ID_PATTERN, $charge['id'])) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $status = match ($charge['status'] ?? null) {
            'WAITING', 'AUTHORIZED', 'IN_ANALYSIS' => ProviderCharge::OPEN,
            'PAID' => ProviderCharge::PAID,
            'CANCELED', 'DECLINED' => ProviderCharge::CANCELLED,
            default => throw new RuntimeException('bank_api_response_invalid'),
        };
        $amount = Money::centsFromMinor($charge['amount']['value'] ?? null);
        $line = $charge['payment_method']['boleto']['barcode'] ?? null;
        $line = is_string($line) ? preg_replace('/[^0-9]/', '', $line) : null;
        $line = is_string($line) && preg_match('/^[0-9]{47}$/D', $line) ? $line : null;
        $paid = null;
        $paidAt = null;
        if ($status === ProviderCharge::PAID) {
            $paid = Money::centsFromMinor($charge['amount']['summary']['paid'] ?? $charge['amount']['value'] ?? null);
            $paidAt = self::instantOrNull($charge['paid_at'] ?? null) ?? throw new RuntimeException('bank_api_response_invalid');
        }
        try {
            return new ProviderCharge($status, $amount, $charge['id'], null, $line, $line === null ? null : self::barcodeFromLine($line),
                $paid, $paidAt, null);
        } catch (\InvalidArgumentException) {
            throw new RuntimeException('bank_api_response_invalid');
        }
    }

    /** 47-digit typeable line ("linha digitável") of a bank boleto to its 44-digit barcode (FEBRABAN layout). */
    public static function barcodeFromLine(string $line): string {
        if (!preg_match('/^[0-9]{47}$/D', $line)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        return substr($line, 0, 4) . $line[32] . substr($line, 33, 14) . substr($line, 4, 5) . substr($line, 10, 10)
            . substr($line, 21, 10);
    }

    private static function instantOrNull(mixed $value): ?int {
        if (!is_string($value)) {
            return null;
        }
        $at = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.vP', $value)
            ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $value);
        return $at === false ? null : $at->getTimestamp();
    }
}
