<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Provider;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;
use RuntimeException;

/**
 * Pure rules for PagBank EDI lines (EDI manual v3.01, "Financeiro" and "Saldo").
 *
 * The financial extract lists every movement of the PagBank balance. Its amounts
 * are unsigned in most layouts, so the sign always comes from the event type
 * table; an event we do not know is never guessed (sync_review_required).
 */
final class EdiMapper {
    /** tipo_evento => [sign, label]. 07/08 are balance markers, not movements. */
    public const EVENTS = [
        1 => [1, 'Venda ou pagamento'],
        2 => [1, 'Ajuste a crédito'],
        3 => [-1, 'Ajuste a débito'],
        4 => [-1, 'Transferência para outro banco'],
        5 => [-1, 'Chargeback'],
        6 => [-1, 'Cancelamento'],
        9 => [-1, 'Abertura de disputa'],
        10 => [1, 'Encerramento de disputa'],
        11 => [-1, 'Abertura de pré-chargeback'],
        12 => [1, 'Encerramento de pré-chargeback'],
        16 => [1, 'Rendimento'],
        18 => [1, 'Saque cancelado'],
        19 => [-1, 'Débito de divisão de pagamento'],
        20 => [1, 'Crédito de divisão de pagamento'],
        21 => [-1, 'Aquisição Envio Fácil'],
        22 => [1, 'Aporte Envio Fácil'],
        23 => [-1, 'Recuperação de empréstimo'],
        24 => [1, 'Arrecadação de empréstimo'],
        25 => [1, 'Saque estornado'],
        26 => [-1, 'Taxa de cancelamento'],
        27 => [-1, 'Taxa de chargeback'],
        28 => [1, 'Devolução de taxa de chargeback'],
        29 => [-1, 'Bloqueio de custódia'],
        30 => [1, 'Desbloqueio de custódia'],
        31 => [-1, 'Prazo adiado'],
        32 => [1, 'Prazo liberado'],
        33 => [1, 'Antecipação de outras adquirentes'],
        34 => [-1, 'Recuperação de débito de outras adquirentes'],
        35 => [1, 'Reversão de chargeback'],
    ];
    public const BALANCE_EVENTS = [7, 8];
    public const CLOSING_BALANCE = 8;
    private const METHODS = [2 => 'Boleto', 11 => 'Pix'];

    private function __construct() {
    }

    /**
     * One financial line, or null for balance markers.
     *
     * @throws DomainException sync_binding_mismatch (other establishment), sync_review_required (unknown event)
     * @throws RuntimeException bank_api_response_invalid
     */
    public static function entry(mixed $line, string $establishment): ?BankStatementEntry {
        if (!is_array($line)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        if ((string)($line['estabelecimento'] ?? '') !== $establishment) {
            throw new DomainException('sync_binding_mismatch');
        }
        $event = self::int($line['tipo_evento'] ?? null);
        if (in_array($event, self::BALANCE_EVENTS, true)) {
            return null;
        }
        $known = ($event === null ? null : (self::EVENTS[$event] ?? null)) ?? throw new DomainException('sync_review_required');
        $id = $line['movimento_api_codigo'] ?? null;
        $date = $line['data_movimentacao'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9]{1,120}$/D', $id) || !self::isDate($date)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $cents = self::cents($line['valor_parcela'] ?? null);
        if ($cents === 0) {
            return null;
        }
        $description = 'PagBank: ' . $known[1];
        $code = self::int($line['meio_pagamento'] ?? null);
        $method = $code === null ? null : (self::METHODS[$code] ?? null);
        if ($method !== null) {
            $description .= ' (' . $method . ')';
        }
        $order = $line['codigo_venda'] ?? null;
        if (is_string($order) && preg_match('/^[\x20-\x7E]{1,64}$/D', $order)) {
            $description .= ' ' . $order;
        }
        return new BankStatementEntry('pagbank:' . $id, $date, $known[0] * $cents, mb_substr($description, 0, 255));
    }

    /**
     * Closing balance (event 08) of the day in a "balances" answer, or null when the day has none yet.
     *
     * @return ?array{date:string, cents:int}
     */
    public static function closingBalance(array $lines, string $establishment): ?array {
        $found = null;
        foreach ($lines as $line) {
            if (!is_array($line) || self::int($line['tipo_evento'] ?? null) !== self::CLOSING_BALANCE) {
                continue;
            }
            if ((string)($line['estabelecimento'] ?? '') !== $establishment) {
                throw new DomainException('balance_binding_mismatch');
            }
            $date = $line['data_movimentacao'] ?? null;
            if (!self::isDate($date)) {
                throw new RuntimeException('bank_api_response_invalid');
            }
            $found = ['date' => $date, 'cents' => self::signedCents($line['valor_saldo'] ?? null)];
        }
        return $found;
    }

    /** Unsigned cents of an EDI amount (JSON number or string, "." or "," decimal). */
    public static function cents(mixed $value): int {
        return abs(self::signedCents($value));
    }

    public static function signedCents(mixed $value): int {
        if (is_int($value)) {
            return $value * 100;
        }
        if (is_float($value) && is_finite($value) && abs($value * 100 - round($value * 100)) < 1e-6) {
            return (int)round($value * 100);
        }
        if (is_string($value) && preg_match('/^(-?)([0-9]{1,13})(?:[.,]([0-9]{1,2}))?$/D', trim($value), $m)) {
            $cents = (int)$m[2] * 100 + (int)str_pad($m[3] ?? '', 2, '0');
            return $m[1] === '-' ? -$cents : $cents;
        }
        throw new RuntimeException('bank_api_response_invalid');
    }

    private static function int(mixed $value): ?int {
        if (is_int($value)) {
            return $value;
        }
        return is_string($value) && preg_match('/^[0-9]{1,3}$/D', $value) ? (int)$value : null;
    }

    private static function isDate(mixed $value): bool {
        if (!is_string($value) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }
}
