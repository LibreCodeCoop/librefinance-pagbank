<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Tests\Unit\Provider;

require_once __DIR__ . '/../Support/FakeBank.php';

use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinance\Domain\Banking\Providers\ChargePayer;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinancePagBank\Provider\OrdersMapper;
use OCA\LibreFinancePagBank\Provider\PagBankCharges;
use OCA\LibreFinancePagBank\Tests\Unit\Support\FakeBank;
use PHPUnit\Framework\TestCase;

final class ChargesTest extends TestCase {
    private const NOW = 1796310000;
    private const TXID = 'LF01JFTESTCHARGE0000000001';
    /** Typeable line from the PagBank boleto example (documentation data). */
    private const LINE = '08197081080010000001701152240436612400000034343';

    private static function request(string $method = ChargeRequest::BOLETO, ?string $dueOn = '2026-12-20',
        ?ChargePayer $payer = null): ChargeRequest {
        $payer ??= new ChargePayer('Cliente Teste', '10642432074', 'cliente@example.org', 'Rua Exemplo, 123', 'Centro',
            'Cidade', 'RJ', '20000-000');
        return new ChargeRequest($method, self::TXID, 'FAT12', 34343, $dueOn, 3600, 'Fatura 12', $payer, '2026-12-03');
    }

    private static function charges(FakeBank $bank, ?string $url = 'https://cloud.example.org/hook/x'): PagBankCharges {
        return new PagBankCharges($bank->resolver(), static fn (): ?string => $url, static fn (): int => self::NOW);
    }

    private static function boletoCharge(string $status = 'WAITING', array $more = []): array {
        return ['id' => 'CHAR_60269EC9-9723-444D-AA49-C42813AF9613', 'reference_id' => self::TXID, 'status' => $status,
            'amount' => ['value' => 34343, 'currency' => 'BRL', 'summary' => ['total' => 34343, 'paid' => $status === 'PAID' ? 34343 : 0]],
            'payment_method' => ['type' => 'BOLETO', 'boleto' => ['barcode' => self::LINE, 'due_date' => '2026-12-20']]] + $more;
    }

    public function testMethodsFollowTheProvisionedFiles(): void {
        $bank = new FakeBank();
        $this->assertSame(['pix', 'boleto'], self::charges($bank)->chargeMethods(FakeBank::context()));
        $only = new PagBankCharges($bank->resolver(['orders-token']), static fn (): ?string => null);
        $this->assertSame(['boleto'], $only->chargeMethods(FakeBank::context()));
    }

    public function testBoletoOrderCarriesOurIdsAndTheWebhook(): void {
        $bank = (new FakeBank())->on('POST', '#/orders$#', fn ($r) => new HttpResponse(201, json_encode(['id' => 'ORDE_1',
            'reference_id' => self::TXID, 'charges' => [self::boletoCharge()]])));
        $charge = self::charges($bank)->createCharge(FakeBank::context(), self::request());
        $this->assertSame(ProviderCharge::OPEN, $charge->status);
        $this->assertSame('CHAR_60269EC9-9723-444D-AA49-C42813AF9613', $charge->providerRef);
        $this->assertSame(self::LINE, $charge->boletoLine);
        $body = json_decode((string)$bank->requests[0]->body, true);
        $this->assertSame(self::TXID, $body['reference_id']);
        $this->assertSame(['https://cloud.example.org/hook/x'], $body['notification_urls']);
        $this->assertSame('20000000', $body['charges'][0]['payment_method']['boleto']['holder']['address']['postal_code']);
        $this->assertSame(self::TXID, FakeBank::header($bank->requests[0], 'x-idempotency-key'));
    }

    public function testBarcodeIsTheFebrabanRearrangementOfTheLine(): void {
        $barcode = OrdersMapper::barcodeFromLine(self::LINE);
        $this->assertSame(44, strlen($barcode));
        // General check digit (position 5) by modulo 11 over the other 43 digits.
        $digits = substr($barcode, 0, 4) . substr($barcode, 5);
        $sum = 0;
        $weight = 2;
        for ($i = 42; $i >= 0; $i--) {
            $sum += (int)$digits[$i] * $weight;
            $weight = $weight === 9 ? 2 : $weight + 1;
        }
        $dv = 11 - ($sum % 11);
        $this->assertSame((string)(in_array($dv, [0, 10, 11], true) ? 1 : $dv), $barcode[4]);
    }

    public function testBoletoNeedsWhatPagBankRequires(): void {
        $payer = new ChargePayer('Cliente', '10642432074', null, 'Rua', 'Centro', 'Cidade', 'RJ', '20000000');
        $this->expectExceptionMessage('charge_payer_invalid');
        self::charges(new FakeBank())->createCharge(FakeBank::context(), self::request(payer: $payer));
    }

    public function testDeclinedBoletoIsRejected(): void {
        $bank = (new FakeBank())->on('POST', '#/orders$#', ['id' => 'ORDE_1', 'reference_id' => self::TXID,
            'charges' => [self::boletoCharge('DECLINED')]]);
        $this->expectExceptionMessage('charge_rejected');
        self::charges($bank)->createCharge(FakeBank::context(), self::request());
    }

    public function testLostAnswerIsUnconfirmedAndResentWithTheSameIdempotencyKey(): void {
        $lost = (new FakeBank())->on('POST', '#/orders$#', new HttpResponse(0));
        try {
            self::charges($lost)->createCharge(FakeBank::context(), self::request());
            $this->fail('expected unconfirmed');
        } catch (DomainException $e) {
            $this->assertSame('charge_unconfirmed', $e->getMessage());
        }
        // No search by reference exists: the charge reads as not found, without a call.
        $calls = count($lost->calls());
        $this->assertNull(self::charges($lost)->charge(FakeBank::context(), self::request(), null));
        $this->assertCount($calls, $lost->calls());
        // The core sends again; PagBank answers the same order for the same key.
        $bank = (new FakeBank())->on('POST', '#/orders$#', ['id' => 'ORDE_1', 'reference_id' => self::TXID,
            'charges' => [self::boletoCharge('WAITING')]]);
        self::charges($bank)->createCharge(FakeBank::context(), self::request());
        $this->assertContains('x-idempotency-key: ' . self::TXID, $lost->calls()[0]->headers);
        $this->assertContains('x-idempotency-key: ' . self::TXID, $bank->calls()[0]->headers);
    }

    public function testOrdersRequestsAcceptThePagBankMediaType(): void {
        $bank = (new FakeBank())->on('GET', '#/charges/CHAR_1$#', self::boletoCharge('WAITING'));
        self::charges($bank)->charge(FakeBank::context(), self::request(), 'CHAR_1');
        $this->assertContains('Accept: application/json, application/vnd.pagseguro.api.v1+json', $bank->calls()[0]->headers);
    }

    public function testRefusedOrderIsRejected(): void {
        $bank = (new FakeBank())->on('POST', '#/orders$#', new HttpResponse(400, '{"error_messages":[{"code":"40002"}]}'));
        $this->expectExceptionMessage('charge_rejected');
        self::charges($bank)->createCharge(FakeBank::context(), self::request());
    }

    public function testConflictMeansItMayExistSoItIsReadBack(): void {
        $bank = (new FakeBank())->on('POST', '#/orders$#', new HttpResponse(409));
        $this->expectExceptionMessage('charge_unconfirmed');
        self::charges($bank)->createCharge(FakeBank::context(), self::request());
    }

    public function testCancelBoletoByItsCharge(): void {
        $bank = (new FakeBank())->on('POST', '#/charges/CHAR_60269EC9-9723-444D-AA49-C42813AF9613/cancel$#',
            self::boletoCharge('CANCELED'));
        $charge = self::charges($bank)->cancelCharge(FakeBank::context(), self::request(), 'CHAR_60269EC9-9723-444D-AA49-C42813AF9613');
        $this->assertSame(ProviderCharge::CANCELLED, $charge->status);
        $this->assertSame(['amount' => ['value' => 34343]], json_decode((string)$bank->requests[0]->body, true));
    }

    public function testPixWithDueDateIsAnImmediateCobUntilTheLastPayableDay(): void {
        $bank = (new FakeBank())->on('PUT', '#/instant-payments/cob/' . self::TXID . '$#', function ($r): HttpResponse {
            $body = json_decode((string)$r->body, true);
            return new HttpResponse(201, json_encode(['txid' => self::TXID, 'status' => 'ATIVA',
                'calendario' => ['criacao' => '2026-12-03T15:00:00Z', 'expiracao' => (string)$body['calendario']['expiracao']],
                'valor' => ['original' => $body['valor']['original']], 'pixCopiaECola' => '00020101021226TEST']));
        });
        $charge = self::charges($bank)->createCharge(FakeBank::context(), self::request(ChargeRequest::PIX, '2026-12-20'));
        $this->assertSame(ProviderCharge::OPEN, $charge->status);
        $this->assertSame('00020101021226TEST', $charge->pixCopyPaste);
        $body = json_decode((string)$bank->calls()[0]->body, true);
        $last = (new \DateTimeImmutable('2027-01-19 23:59:59', new \DateTimeZone('America/Sao_Paulo')))->getTimestamp();
        $this->assertSame($last - self::NOW, $body['calendario']['expiracao']);
        $this->assertArrayNotHasKey('dataDeVencimento', $body['calendario']);
        $this->assertSame('00000000-0000-4000-8000-000000000001', $body['chave']);
        $this->assertSame('343.43', $body['valor']['original']);
    }

    public function testPixChargeNotFoundIsNull(): void {
        $bank = (new FakeBank())->on('GET', '#/instant-payments/cob/#', new HttpResponse(404));
        $this->assertNull(self::charges($bank)->charge(FakeBank::context(), self::request(ChargeRequest::PIX, null), null));
    }

    public function testPixCancelRemovesTheCob(): void {
        $bank = (new FakeBank())->on('PATCH', '#/instant-payments/cob/' . self::TXID . '$#', ['txid' => self::TXID,
            'status' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR', 'calendario' => ['criacao' => '2026-12-03T15:00:00Z', 'expiracao' => 3600],
            'valor' => ['original' => '343.43']]);
        $charge = self::charges($bank)->cancelCharge(FakeBank::context(), self::request(ChargeRequest::PIX, null), null);
        $this->assertSame(ProviderCharge::CANCELLED, $charge->status);
        $this->assertSame(['status' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR'], json_decode((string)$bank->calls()[0]->body, true));
    }
}
