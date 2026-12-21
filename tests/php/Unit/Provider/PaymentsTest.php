<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Tests\Unit\Provider;

require_once __DIR__ . '/../Support/FakeBank.php';

use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinancePagBank\Provider\PagBankPayments;
use OCA\LibreFinancePagBank\Provider\TransfersMapper;
use OCA\LibreFinancePagBank\Tests\Unit\Support\FakeBank;
use PHPUnit\Framework\TestCase;

/** Every bank answer here is scripted: no test can send a real transfer. */
final class PaymentsTest extends TestCase {
    private const KEY = 'pay01JFTEST0000000001';
    private const TRAN = 'TRAN_8630BB43-1136-431E-A187-D2EA616526BE';

    private static function payment(?PaymentDestination $to = null): OutboundPayment {
        $to ??= new PaymentDestination(PaymentDestination::PIX_KEY, 'cpf', '12345678909');
        return new OutboundPayment(self::KEY, 150099, $to, 'Produção nov/2026 #12');
    }

    private static function payments(FakeBank $bank, ?string $url = 'https://cloud.example.org/hook/x'): PagBankPayments {
        return new PagBankPayments($bank->resolver(), static fn (): ?string => $url);
    }

    private static function transfer(string $status, array $more = []): array {
        return ['id' => self::TRAN, 'reference_id' => self::KEY, 'status' => $status, 'created_at' => '2026-12-03T12:00:01.000-03:00',
            'amount' => ['value' => '150099', 'currency' => 'BRL']] + $more;
    }

    public function testCapabilitiesNeedCredentialsAndTheWebhook(): void {
        $bank = new FakeBank();
        $this->assertSame([PaymentDestination::PIX_KEY, PaymentDestination::PIX_ACCOUNT],
            self::payments($bank)->outboundCapabilities(FakeBank::context()));
        $this->assertSame([], self::payments($bank, null)->outboundCapabilities(FakeBank::context()));
        $none = new PagBankPayments($bank->resolver(['orders-token']), static fn (): ?string => 'https://x.example/h');
        $this->assertSame([], $none->outboundCapabilities(FakeBank::context()));
    }

    public function testSendAsksFirstThenPostsOnceWithIdempotency(): void {
        $bank = (new FakeBank())->on('GET', '#/transfers\?#', ['transfers' => []])
            ->on('POST', '#/transfers$#', self::transfer('CREATED'));
        $result = self::payments($bank)->sendPayment(FakeBank::context(), self::payment());
        $this->assertSame(OutboundPaymentResult::SENT, $result->status);
        $this->assertSame('TRAN8630BB431136431EA187D2EA616526BE', $result->bankReference);
        $calls = $bank->calls();
        $this->assertCount(2, $calls);
        $this->assertStringContainsString('reference_id=' . self::KEY, $calls[0]->url);
        $body = json_decode((string)$calls[1]->body, true);
        $this->assertSame(['value' => 150099, 'currency' => 'BRL'], $body['amount']);
        $this->assertSame(['type' => 'PIX', 'pix' => ['key' => '12345678909', 'tax_id' => '12345678909']], $body['instrument']);
        $this->assertSame('Produção nov/2026 12', $body['description']);
        $this->assertSame(['https://cloud.example.org/hook/x'], $body['notification_urls']);
        $this->assertSame(self::KEY, FakeBank::header($calls[1], 'x-idempotency-key'));
    }

    public function testExistingTransferIsReportedNotSentAgain(): void {
        $bank = (new FakeBank())->on('GET', '#/transfers\?#', ['transfers' => [self::transfer('SUCCESS',
            ['updated_at' => '2026-12-03T12:00:05.000-03:00'])]]);
        $result = self::payments($bank)->sendPayment(FakeBank::context(), self::payment());
        $this->assertSame(OutboundPaymentResult::PAID, $result->status);
        $this->assertSame(strtotime('2026-12-03T15:00:05Z'), $result->paidAt?->getTimestamp());
        $this->assertCount(1, $bank->calls());
    }

    public function testSyncRefusalIsAFailedResultWithTheBankText(): void {
        $bank = (new FakeBank())->on('GET', '#/transfers\?#', ['transfers' => []])
            ->on('POST', '#/transfers$#', new HttpResponse(422, '{"error_messages":[{"code":"40002","description":"invalid tax_id"}]}'));
        $result = self::payments($bank)->sendPayment(FakeBank::context(), self::payment());
        $this->assertSame(OutboundPaymentResult::FAILED, $result->status);
        $this->assertSame(TransfersMapper::FAILURE_REJECTED, $result->failureCode);
    }

    public function testLostAnswerIsUnknownNeverNotSent(): void {
        foreach ([new HttpResponse(0), new HttpResponse(502)] as $answer) {
            $bank = (new FakeBank())->on('GET', '#/transfers\?#', ['transfers' => []])->on('POST', '#/transfers$#', $answer);
            try {
                self::payments($bank)->sendPayment(FakeBank::context(), self::payment());
                $this->fail('expected unknown');
            } catch (OutboundPaymentException $e) {
                $this->assertSame(OutboundPaymentException::PAYMENT_UNKNOWN, $e->getMessage());
            }
        }
    }

    public function testFailedLookupBeforeSendingIsNotSent(): void {
        $bank = (new FakeBank())->on('GET', '#/transfers\?#', new HttpResponse(503));
        try {
            self::payments($bank)->sendPayment(FakeBank::context(), self::payment());
            $this->fail('expected not sent');
        } catch (OutboundPaymentException $e) {
            $this->assertSame(OutboundPaymentException::PAYMENT_NOT_SENT, $e->getMessage());
        }
        $this->assertCount(1, $bank->calls());
    }

    public function testTwoTransfersWithOneKeyAreNeverSettled(): void {
        $bank = (new FakeBank())->on('GET', '#/transfers\?#', ['transfers' => [self::transfer('SUCCESS'), self::transfer('SUCCESS')]]);
        $this->expectExceptionMessage(OutboundPaymentException::PAYMENT_UNKNOWN);
        self::payments($bank)->paymentStatus(FakeBank::context(), self::KEY, null);
    }

    public function testStatusByBankReference(): void {
        $bank = (new FakeBank())->on('GET', '#/transfers/' . self::TRAN . '$#', self::transfer('FAILED',
            ['error_messages' => [['description' => 'conta destino inválida']]]));
        $result = self::payments($bank)->paymentStatus(FakeBank::context(), self::KEY, 'TRAN8630BB431136431EA187D2EA616526BE');
        $this->assertSame(OutboundPaymentResult::FAILED, $result->status);
        $this->assertSame('conta destino inválida', $result->bankMessage);
    }

    public function testUnknownReferenceIsNotSent(): void {
        $bank = (new FakeBank())->on('GET', '#/transfers\?#', ['transfers' => []]);
        $this->expectExceptionMessage(OutboundPaymentException::PAYMENT_NOT_SENT);
        self::payments($bank)->paymentStatus(FakeBank::context(), self::KEY, null);
    }

    public function testBankDataDestination(): void {
        $to = new PaymentDestination(PaymentDestination::PIX_ACCOUNT, null, null, '12345678', null, '0001', '123456', '7',
            'savings', 'Fulana de Tal', '12345678909');
        $body = TransfersMapper::body(self::payment($to), 'https://x.example/h');
        $this->assertSame(['tax_id' => '12345678909', 'bank_ispb' => '12345678', 'bank_branch' => '0001',
            'account_number' => '1234567', 'account_type' => 'PP', 'name' => 'Fulana de Tal'], $body['instrument']['pix']);
    }

    public function testKeyWithoutPayeeTaxIdIsRejectedBeforeSending(): void {
        $to = new PaymentDestination(PaymentDestination::PIX_KEY, 'email', 'fulana@example.org');
        $this->expectExceptionMessage(OutboundPaymentException::PAYMENT_REJECTED);
        TransfersMapper::body(self::payment($to), 'https://x.example/h');
    }

    public function testReferenceRoundTrip(): void {
        $this->assertSame(self::TRAN, TransfersMapper::transferId(TransfersMapper::bankReference(self::TRAN)));
        $this->assertNull(TransfersMapper::transferId('E12345678202612031200abcdefghijk'));
    }

    public function testPagedAnswerWithoutOursIsUnknownSoNothingIsSent(): void {
        $bank = (new FakeBank())->on('GET', '#/transfers\?#', ['transfers' => [['id' => self::TRAN, 'reference_id' => 'other',
            'status' => 'SUCCESS']], '_links' => ['next' => ['href' => 'https://secure.sandbox.api.pagseguro.com/transfers?hash=x']]]);
        try {
            self::payments($bank)->sendPayment(FakeBank::context(), self::payment());
            $this->fail('expected unknown');
        } catch (OutboundPaymentException $e) {
            $this->assertSame(OutboundPaymentException::PAYMENT_UNKNOWN, $e->getMessage());
        }
        $this->assertCount(1, $bank->calls(), 'no POST');
        $this->expectExceptionMessage(OutboundPaymentException::PAYMENT_UNKNOWN);
        self::payments($bank)->paymentStatus(FakeBank::context(), self::KEY, null);
    }

    public function testNotFoundByBankIdAsksByOurKey(): void {
        $bank = (new FakeBank())->on('GET', '#/transfers/' . self::TRAN . '$#', new HttpResponse(404))
            ->on('GET', '#/transfers\?#', ['transfers' => [self::transfer('PROCESSING')]]);
        $result = self::payments($bank)->paymentStatus(FakeBank::context(), self::KEY, 'TRAN8630BB431136431EA187D2EA616526BE');
        $this->assertSame(OutboundPaymentResult::PROCESSING, $result->status);
    }

    public function testMissingCredentialsOrWebhookIsNotSentNeverFinal(): void {
        foreach ([[FakeBank::ALL, null], [['orders-token'], 'https://x.example/h']] as [$files, $url]) {
            $bank = new FakeBank();
            $p = new PagBankPayments($bank->resolver($files), static fn (): ?string => $url);
            try {
                $p->sendPayment(FakeBank::context(), self::payment());
                $this->fail('expected not sent');
            } catch (OutboundPaymentException $e) {
                $this->assertSame(OutboundPaymentException::PAYMENT_NOT_SENT, $e->getMessage());
            }
            $this->assertSame([], $bank->requests);
        }
    }

    public function testNoLookupNoReceipt(): void {
        $this->expectExceptionMessage(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
        self::payments(new FakeBank())->lookupPixKey(FakeBank::context(), 'cpf', '12345678909');
    }
}
