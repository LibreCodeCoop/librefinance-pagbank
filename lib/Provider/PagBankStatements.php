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
use OCA\LibreFinance\Domain\Banking\Connector\StatementSourceInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinancePagBank\Client\PagBankClient;
use OCA\LibreFinancePagBank\Client\PagBankEnvironment;
use Throwable;

/**
 * Statement lines from the EDI "financial" extract, one request per day.
 *
 * EDI is D+1: today is never read, and a day not yet VALIDADO fails the read
 * (sync_provider_unavailable) so the core tries again instead of moving on.
 * Lines carry stable ids, so reading a day again only adds what is new.
 */
final class PagBankStatements implements StatementSourceInterface {
    public const MAX_DAYS = 35;

    /**
     * @param Closure(BankConnectionContext):PagBankClient $resolver
     * @param ?Closure():int $clock
     */
    public function __construct(private readonly Closure $resolver, private readonly ?Closure $clock = null) {
    }

    public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable {
        try {
            $client = ConnectionBinding::client($context, PagBankProvider::ID, 'sync', $this->resolver,
                PagBankClient::class, static fn (PagBankClient $c): BankConnectionContext => $c->boundContext());
            if (!$client->credentials()->statementsEnabled()) {
                throw new DomainException('sync_reader_unavailable');
            }
            $establishment = $client->credentials()->value('edi-user');
            if ($establishment !== $context->providerAccountRef) {
                throw new DomainException('sync_binding_mismatch');
            }
            $days = self::days($from, $through, $this->today());
            $entries = [];
            foreach ($days as $day) {
                $extract = $client->ediDay('financial', $day);
                if (!$extract['validated']) {
                    // Not complete yet at PagBank: fail the window so the core reads it again later,
                    // instead of advancing past a day that may still grow.
                    throw new DomainException('sync_provider_unavailable');
                }
                foreach ($extract['lines'] as $line) {
                    $entry = EdiMapper::entry($line, $establishment);
                    if ($entry === null) {
                        continue;
                    }
                    if (!in_array($entry->date, $days, true)) {
                        // A line dated outside the window is not ours to place.
                        throw new DomainException('sync_review_required');
                    }
                    $entries[$entry->externalId] = $entry;
                }
            }
            return array_values($entries);
        } catch (Throwable $e) {
            $code = FailureCodes::read('sync', $e);
            throw new DomainException($code === 'sync_not_found' ? 'sync_provider_unavailable' : $code);
        }
    }

    /**
     * Days of the core window [from, through) (UTC midnights, through exclusive),
     * up to yesterday in Brasília: EDI publishes a day only on the next one.
     *
     * @return list<string>
     */
    public static function days(DateTimeImmutable $from, DateTimeImmutable $through, string $today): array {
        if ($from->format('H:i:s') !== '00:00:00' || $through->format('H:i:s') !== '00:00:00') {
            throw new DomainException('sync_window_incomplete');
        }
        $utc = new DateTimeZone('UTC');
        $day = new DateTimeImmutable($from->format('Y-m-d'), $utc);
        $end = new DateTimeImmutable($through->format('Y-m-d'), $utc);
        if ($day >= $end || (int)$day->diff($end)->format('%a') > self::MAX_DAYS) {
            throw new DomainException('sync_window_incomplete');
        }
        $days = [];
        for (; $day < $end; $day = $day->modify('+1 day')) {
            if ($day->format('Y-m-d') < $today) {
                $days[] = $day->format('Y-m-d');
            }
        }
        return $days;
    }

    private function today(): string {
        $now = $this->clock !== null ? (int)($this->clock)() : time();
        return (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(PagBankEnvironment::TIMEZONE))->format('Y-m-d');
    }
}
