<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Tests\Unit\Client;

require_once __DIR__ . '/../Support/FakeBank.php';

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpFailure;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinancePagBank\Client\PagBankCredentials;
use OCA\LibreFinancePagBank\Tests\Unit\Support\FakeBank;
use PHPUnit\Framework\TestCase;

final class PagBankClientTest extends TestCase {
    public function testPixTokenIsBasicJsonWithMtlsAndReused(): void {
        $bank = (new FakeBank())->on('GET', '#/instant-payments/pix/E1#', ['endToEndId' => 'E1']);
        $client = $bank->client();
        $client->pixByEndToEndId('E1');
        $client->pixByEndToEndId('E1');
        $token = $bank->requests[0];
        $this->assertSame('POST', $token->method);
        $this->assertSame('https://secure.sandbox.api.pagseguro.com/pix/oauth2', $token->url);
        $this->assertSame('Basic ' . base64_encode('pix-id:pix-secret'), FakeBank::header($token, 'Authorization'));
        $this->assertSame(['grant_type' => 'client_credentials', 'scope' => 'cob.read cob.write pix.read pix.write webhook.read webhook.write'],
            json_decode((string)$token->body, true));
        $this->assertNotNull($token->tls);
        $this->assertCount(3, $bank->requests, 'one token for both calls');
        $this->assertSame('Bearer test-token-1', FakeBank::header($bank->requests[1], 'Authorization'));
        $this->assertNotNull($bank->requests[1]->tls);
    }

    public function testUnauthorizedCallRenewsTheTokenOnce(): void {
        $bank = (new FakeBank())->on('GET', '#/instant-payments/pix/E1#', [new HttpResponse(401), new HttpResponse(200, '{"endToEndId":"E1"}')]);
        $this->assertSame(['endToEndId' => 'E1'], $bank->client()->pixByEndToEndId('E1'));
        $this->assertCount(4, $bank->requests);
    }

    public function testChargeIsPutWithOurTxid(): void {
        $bank = (new FakeBank())->on('PUT', '#/instant-payments/cob/ABCDEFGHIJKLMNOPQRSTUVWXYZ$#', ['txid' => 'x']);
        $bank->client()->pixChargeCreate('cob', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', ['valor' => ['original' => '1.00']]);
        $call = $bank->calls()[0];
        $this->assertSame('{"valor":{"original":"1.00"}}', $call->body);
        $this->assertSame('application/json', FakeBank::header($call, 'Content-Type'));
    }

    public function testReceivedPixReadsEveryPage(): void {
        $bank = (new FakeBank())->on('GET', '#/instant-payments/pix\?#', function ($r): HttpResponse {
            parse_str((string)parse_url($r->url, PHP_URL_QUERY), $q);
            $page = (int)$q['paginacao_paginaAtual'];
            return new HttpResponse(200, json_encode(['parametros' => ['paginacao' => ['paginaAtual' => $page,
                'quantidadeDePaginas' => 2]], 'pix' => [['n' => $page]]]));
        });
        $items = $bank->client()->pixReceived(new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z'));
        $this->assertSame([['n' => 0], ['n' => 1]], $items);
        $this->assertStringContainsString('inicio=2026-12-01T00%3A00%3A00Z', $bank->calls()[0]->url);
    }

    public function testOrdersUseTheAccountTokenWithoutMtls(): void {
        $bank = (new FakeBank())->on('POST', '#^https://sandbox\.api\.pagseguro\.com/orders$#', ['id' => 'ORDE_1']);
        $bank->client()->orderCreate(['reference_id' => 'r'], 'KEY123');
        $call = $bank->requests[0];
        $this->assertNull($call->tls);
        $this->assertSame('Bearer orders-token-value', FakeBank::header($call, 'Authorization'));
        $this->assertSame('KEY123', FakeBank::header($call, 'x-idempotency-key'));
    }

    public function testTransfersHaveTheirOwnToken(): void {
        $bank = (new FakeBank())->on('GET', '#/transfers/TRAN_1$#', ['id' => 'TRAN_1']);
        $bank->client()->transfer('TRAN_1');
        $this->assertSame('https://secure.sandbox.api.pagseguro.com/oauth2/token', $bank->requests[0]->url);
        $this->assertSame('Basic ' . base64_encode('tr-id:tr-secret'), FakeBank::header($bank->requests[0], 'Authorization'));
        $this->assertSame('transfer.create transfer.read', json_decode((string)$bank->requests[0]->body, true)['scope']);
    }

    public function testEdiDayPagesAndValidation(): void {
        $bank = (new FakeBank())->on('GET', '#^https://edi\.api\.pagbank\.com\.br/movement/v3\.01/financial/2026-12-01\?#',
            function ($r): HttpResponse {
                parse_str((string)parse_url($r->url, PHP_URL_QUERY), $q);
                return new HttpResponse(200, json_encode(['detalhes' => [['p' => (int)$q['pageNumber']]],
                    'pagination' => ['totalPages' => 2, 'page' => (int)$q['pageNumber']]]),
                    ['validado' => $q['pageNumber'] === '1' ? 'TRUE' : 'FALSE']);
            });
        $day = $bank->client()->ediDay('financial', '2026-12-01');
        $this->assertSame([['p' => 1], ['p' => 2]], $day['lines']);
        $this->assertFalse($day['validated']);
        $this->assertSame('Basic ' . base64_encode(FakeBank::ESTABLISHMENT . ':edi-token-value'),
            FakeBank::header($bank->requests[0], 'Authorization'));
        $this->assertNull($bank->requests[0]->tls);
    }

    public function testEdiDayWithoutMovementIsEmpty(): void {
        $bank = (new FakeBank())->on('GET', '#/movement/#', new HttpResponse(404, '', ['validado' => 'TRUE']));
        $this->assertSame(['validated' => true, 'lines' => []], $bank->client()->ediDay('balances', '2026-12-01'));
    }

    public function testBankErrorsSurfaceAsHttpFailure(): void {
        $bank = (new FakeBank())->on('GET', '#/charges/#', new HttpResponse(422,
            '{"error_messages":[{"code":"40002","description":"invalid_parameter"}]}'));
        try {
            $bank->client()->charge('CHAR_1');
            $this->fail('expected failure');
        } catch (HttpFailure $e) {
            $this->assertSame(422, $e->status);
            $this->assertNotNull($e->problem);
        }
    }

    public function testMissingCapabilityFilesAreUnavailable(): void {
        $bank = new FakeBank();
        $client = $bank->client(['orders-token']);
        $this->assertFalse($client->credentials()->pixEnabled());
        $this->assertTrue($client->credentials()->boletoEnabled());
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('pagbank_credentials_unavailable');
        $client->pixByEndToEndId('E1');
    }

    public function testReadableByOthersSecretIsIgnored(): void {
        $root = FakeBank::secrets(['orders-token']);
        chmod($root . '/pagbank/space-1/account-2/orders-token', 0644);
        $this->assertFalse(PagBankCredentials::forContext(FakeBank::context(), $root)->boletoEnabled());
    }

    public function testOtherProviderIsRefused(): void {
        $this->expectExceptionMessage('pagbank_credentials_unavailable');
        PagBankCredentials::forContext(new \OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext(1, 2, 'sicoob', 'BRL',
            'sicoob/space-1/account-2', '1'), FakeBank::secrets(['orders-token']));
    }
}
