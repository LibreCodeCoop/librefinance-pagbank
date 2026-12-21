<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Provider;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\ConnectionBinding;
use OCA\LibreFinance\Domain\Banking\Connector\FailureCodes;
use OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderBalance;
use OCA\LibreFinancePagBank\Client\PagBankClient;
use OCA\LibreFinancePagBank\Client\PagBankEnvironment;
use Throwable;

/**
 * PagBank has no real-time balance API for this account type: the newest
 * balance is the EDI closing balance (event 08) of yesterday, or of the day
 * before while yesterday is not yet VALIDADO. asOf says which moment it is,
 * so the core compares it with the ledger at that moment, not now.
 */
final class PagBankBalance implements BalanceProviderInterface {
    public const LOOKBACK_DAYS = 3;

    /**
     * @param Closure(BankConnectionContext):PagBankClient $resolver
     * @param ?Closure():int $clock
     */
    public function __construct(private readonly Closure $resolver, private readonly ?Closure $clock = null) {
    }

    public function currentBalance(BankConnectionContext $context): ProviderBalance {
        try {
            $client = ConnectionBinding::client($context, PagBankProvider::ID, 'balance', $this->resolver,
                PagBankClient::class, static fn (PagBankClient $c): BankConnectionContext => $c->boundContext());
            if (!$client->credentials()->statementsEnabled()) {
                throw new DomainException('balance_provider_unavailable');
            }
            $establishment = $client->credentials()->value('edi-user');
            if ($establishment !== $context->providerAccountRef) {
                throw new DomainException('balance_binding_mismatch');
            }
            $tz = new DateTimeZone(PagBankEnvironment::TIMEZONE);
            $today = (new DateTimeImmutable('@' . $this->now()))->setTimezone($tz)->setTime(0, 0);
            for ($back = 1; $back <= self::LOOKBACK_DAYS; $back++) {
                $day = $today->modify('-' . $back . ' day')->format('Y-m-d');
                $extract = $client->ediDay('balances', $day);
                $closing = $extract['validated'] ? EdiMapper::closingBalance($extract['lines'], $establishment) : null;
                if ($closing !== null) {
                    return new ProviderBalance($closing['cents'], self::endOfDay($closing['date']));
                }
            }
            throw new DomainException('balance_provider_unavailable');
        } catch (Throwable $e) {
            $code = FailureCodes::read('balance', $e);
            throw new DomainException($code === 'balance_not_found' ? 'balance_provider_unavailable' : $code);
        }
    }

    /** Last second of a Brasília day, as a Unix time. */
    public static function endOfDay(string $date): int {
        return (new DateTimeImmutable($date . ' 23:59:59', new DateTimeZone(PagBankEnvironment::TIMEZONE)))->getTimestamp();
    }

    private function now(): int {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }
}
