<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Tests\Unit\Webhook;

require_once __DIR__ . '/../Support/FakeBank.php';

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinancePagBank\Provider\PagBankProvider;
use OCA\LibreFinancePagBank\Tests\Unit\Support\FakeBank;
use OCA\LibreFinancePagBank\Webhook\WebhookUrls;
use PHPUnit\Framework\TestCase;

final class WiringTest extends TestCase {
    private const TOKEN = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUV';

    public function testOneConnectorWithEveryCapability(): void {
        $bank = (new FakeBank())->on('GET', '#/instant-payments/pix\?#', ['pix' => [
            ['endToEndId' => 'E08561701202612031500DLBG8NQRK2H', 'valor' => '1.00', 'horario' => '2026-12-03T15:00:00Z',
                'txid' => 'LF01JFTESTCHARGE0000000001'],
        ]]);
        $connector = PagBankProvider::connector($bank->resolver(), static fn (): ?string => null);
        foreach ([BankProviderInterface::class, PixProviderInterface::class, BalanceProviderInterface::class,
            ChargeProviderInterface::class, OutboundPaymentProviderInterface::class] as $interface) {
            $this->assertInstanceOf($interface, $connector);
        }
        $this->assertSame('pagbank', $connector->id());
        $this->assertSame('librefinance_pagbank', $connector->appId());
        $this->assertSame('America/Sao_Paulo', $connector->bankTimeZone());
        $pix = $connector->receivedPix(FakeBank::context(), new DateTimeImmutable('2026-12-03T00:00:00Z'),
            new DateTimeImmutable('2026-12-04T00:00:00Z'));
        $this->assertSame('LF01JFTESTCHARGE0000000001', $pix[0]->txid);
    }

    public function testWebhookEntriesResolveByHashAndKeepOneUrlPerAccount(): void {
        $url = 'https://cloud.example.org/index.php/apps/librefinance_pagbank/webhook/' . self::TOKEN;
        $entries = WebhookUrls::withEntry([], 1, 7, 2, self::TOKEN, $url);
        $this->assertSame(64, strlen($entries[0]['hash']));
        $this->assertSame(7, WebhookUrls::find($entries, self::TOKEN)['connection']);
        $this->assertNull(WebhookUrls::find($entries, str_repeat('a', 48)));
        $this->assertNull(WebhookUrls::find($entries, 'short'));
        $other = str_repeat('Z', 48);
        $rotated = WebhookUrls::withEntry($entries, 1, 7, 2, $other, 'https://cloud.example.org/webhook/' . $other);
        $this->assertCount(1, $rotated);
        $this->assertNull(WebhookUrls::find($rotated, self::TOKEN));
        $this->assertSame($rotated, WebhookUrls::decode(json_encode($rotated)));
        $this->assertSame([], WebhookUrls::without($rotated, 1, 7));
    }

    public function testWebhookUrlMustBeHttpsAndCarryTheToken(): void {
        $this->expectExceptionMessage('pagbank_webhook_invalid');
        WebhookUrls::withEntry([], 1, 7, 2, self::TOKEN, 'http://cloud.example.org/webhook/' . self::TOKEN);
    }
}
