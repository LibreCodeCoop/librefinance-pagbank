<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Tests\Unit\Provider;

require_once __DIR__ . '/../Support/FakeBank.php';

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinancePagBank\Provider\EdiMapper;
use OCA\LibreFinancePagBank\Provider\PagBankBalance;
use OCA\LibreFinancePagBank\Provider\PagBankStatements;
use OCA\LibreFinancePagBank\Tests\Unit\Support\FakeBank;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatementsAndBalanceTest extends TestCase {
    /** 2026-12-03 12:00 Brasília */
    private const NOW = 1796310000;

    private static function line(int $event, mixed $amount, string $id = 'A1', string $date = '2026-12-01', array $more = []): array {
        return ['movimento_api_codigo' => $id, 'tipo_registro' => '1', 'estabelecimento' => FakeBank::ESTABLISHMENT,
            'tipo_evento' => (string)$event, 'data_movimentacao' => $date, 'valor_parcela' => $amount] + $more;
    }

    public static function signs(): array {
        return [
            'sale' => [1, 107.56, 10756],
            'transfer out' => [4, '50.00', -5000],
            'already signed debit' => [19, '-2,00', -200],
            'chargeback reversal' => [35, 3, 300],
            'custody block' => [29, 1.5, -150],
        ];
    }

    #[DataProvider('signs')]
    public function testSignComesFromTheEventTable(int $event, mixed $amount, int $cents): void {
        $entry = EdiMapper::entry(self::line($event, $amount), FakeBank::ESTABLISHMENT);
        $this->assertSame($cents, $entry->amountMinor);
        $this->assertSame('pagbank:A1', $entry->externalId);
        $this->assertSame('2026-12-01', $entry->date);
    }

    public function testDescriptionNamesEventMethodAndOrder(): void {
        $entry = EdiMapper::entry(self::line(1, 10, more: ['meio_pagamento' => '11', 'codigo_venda' => 'FAT-12']),
            FakeBank::ESTABLISHMENT);
        $this->assertSame('PagBank: Venda ou pagamento (Pix) FAT-12', $entry->description);
    }

    public function testBalanceMarkersAreNotMovements(): void {
        $this->assertNull(EdiMapper::entry(self::line(8, 10), FakeBank::ESTABLISHMENT));
        $this->assertNull(EdiMapper::entry(self::line(7, 10), FakeBank::ESTABLISHMENT));
    }

    public function testUnknownEventIsSentToReview(): void {
        $this->expectExceptionMessage('sync_review_required');
        EdiMapper::entry(self::line(99, 10), FakeBank::ESTABLISHMENT);
    }

    public function testOtherEstablishmentIsRefused(): void {
        $this->expectExceptionMessage('sync_binding_mismatch');
        EdiMapper::entry(['estabelecimento' => '1'] + self::line(1, 10), FakeBank::ESTABLISHMENT);
    }

    public function testDaysFollowTheCoreWindowAndStopAtToday(): void {
        $utc = new \DateTimeZone('UTC');
        $this->assertSame(['2026-12-01', '2026-12-02'], PagBankStatements::days(
            new DateTimeImmutable('2026-12-01', $utc), new DateTimeImmutable('2026-12-06', $utc), '2026-12-03'));
        $this->expectExceptionMessage('sync_window_incomplete');
        PagBankStatements::days(new DateTimeImmutable('2026-12-01 10:00', $utc), new DateTimeImmutable('2026-12-02', $utc), '2026-12-03');
    }

    public function testFetchReadsEachDayAndDeduplicates(): void {
        $bank = (new FakeBank())->on('GET', '#/financial/2026-12-01\?#', ['detalhes' => [self::line(1, 10, 'A1'),
            self::line(1, 10, 'A1'), self::line(8, 99, 'B1')]])
            ->on('GET', '#/financial/2026-12-02\?#', ['detalhes' => [self::line(3, 1, 'A2', '2026-12-02')]]);
        $statements = new PagBankStatements($bank->resolver(), static fn (): int => self::NOW);
        $entries = $statements->fetch(FakeBank::context(), new DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-03', new \DateTimeZone('UTC')));
        $this->assertSame([1000, -100], array_map(static fn ($e): int => $e->amountMinor, $entries));
    }

    public function testDayNotYetValidatedFailsTheWindow(): void {
        $bank = (new FakeBank())->on('GET', '#/financial/2026-12-02\?#', new HttpResponse(200,
            json_encode(['detalhes' => [self::line(1, 10, 'A1', '2026-12-02')]]), ['validado' => 'FALSE']));
        $this->expectExceptionMessage('sync_provider_unavailable');
        (new PagBankStatements($bank->resolver(), static fn (): int => self::NOW))->fetch(FakeBank::context(),
            new DateTimeImmutable('2026-12-02', new \DateTimeZone('UTC')), new DateTimeImmutable('2026-12-03', new \DateTimeZone('UTC')));
    }

    public function testEmptyDayCountsOnlyWhenValidated(): void {
        $window = [new DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')), new DateTimeImmutable('2026-12-02', new \DateTimeZone('UTC'))];
        $ok = (new FakeBank())->on('GET', '#/financial/#', new HttpResponse(404, '', ['validado' => 'TRUE']));
        $this->assertSame([], (new PagBankStatements($ok->resolver(), static fn (): int => self::NOW))->fetch(FakeBank::context(), ...$window));
        $unknown = (new FakeBank())->on('GET', '#/financial/#', new HttpResponse(404));
        $this->expectExceptionMessage('sync_provider_unavailable');
        (new PagBankStatements($unknown->resolver(), static fn (): int => self::NOW))->fetch(FakeBank::context(), ...$window);
    }

    public function testFetchFailuresAreClosedCoreCodes(): void {
        $window = [new DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')), new DateTimeImmutable('2026-12-02', new \DateTimeZone('UTC'))];
        $cases = [
            [new HttpResponse(429), 'sync_rate_limited'],
            [new HttpResponse(401), 'sync_access_rejected'],
            [new HttpResponse(500), 'sync_provider_unavailable'],
            [new HttpResponse(200, 'not json'), 'sync_provider_unavailable'],
        ];
        foreach ($cases as [$answer, $code]) {
            $bank = (new FakeBank())->on('GET', '#/financial/#', $answer);
            try {
                (new PagBankStatements($bank->resolver(), static fn (): int => self::NOW))->fetch(FakeBank::context(), ...$window);
                $this->fail('expected ' . $code);
            } catch (DomainException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
    }

    public function testFetchWithoutEdiCredentialsIsUnavailable(): void {
        $bank = new FakeBank();
        $this->expectExceptionMessage('sync_reader_unavailable');
        (new PagBankStatements($bank->resolver(['orders-token'])))->fetch(FakeBank::context(),
            new DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')), new DateTimeImmutable('2026-12-02', new \DateTimeZone('UTC')));
    }

    public function testConnectionMustNameTheEstablishment(): void {
        $bank = new FakeBank();
        $context = new BankConnectionContext(1, 2, 'pagbank', 'BRL', 'pagbank/space-1/account-2', '999');
        $this->expectExceptionMessage('sync_binding_mismatch');
        (new PagBankStatements($bank->resolver()))->fetch($context,
            new DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')), new DateTimeImmutable('2026-12-02', new \DateTimeZone('UTC')));
    }

    public function testBalanceIsYesterdaysClosingOrTheDayBefore(): void {
        $bank = (new FakeBank())
            ->on('GET', '#/balances/2026-12-02\?#', new HttpResponse(200, json_encode(['detalhes' => [
                ['estabelecimento' => FakeBank::ESTABLISHMENT, 'tipo_evento' => '8', 'data_movimentacao' => '2026-12-02', 'valor_saldo' => 9],
            ]]), ['validado' => 'FALSE']))
            ->on('GET', '#/balances/2026-12-01\?#', ['detalhes' => [
                ['estabelecimento' => FakeBank::ESTABLISHMENT, 'tipo_evento' => '7', 'data_movimentacao' => '2026-12-01', 'valor_saldo' => 1],
                ['estabelecimento' => FakeBank::ESTABLISHMENT, 'tipo_evento' => '8', 'data_movimentacao' => '2026-12-01', 'valor_saldo' => 1234.5],
            ]]);
        $balance = (new PagBankBalance($bank->resolver(), static fn (): int => self::NOW))->currentBalance(FakeBank::context());
        $this->assertSame(123450, $balance->balanceMinor);
        $this->assertSame((new DateTimeImmutable('2026-12-01 23:59:59', new \DateTimeZone('America/Sao_Paulo')))->getTimestamp(), $balance->asOf);
    }

    public function testNoRecentBalanceIsUnavailable(): void {
        $bank = (new FakeBank())->on('GET', '#/balances/#', ['detalhes' => []]);
        $this->expectExceptionMessage('balance_provider_unavailable');
        (new PagBankBalance($bank->resolver(), static fn (): int => self::NOW))->currentBalance(FakeBank::context());
    }
}
