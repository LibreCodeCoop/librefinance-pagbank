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
use OCA\LibreFinance\Domain\Banking\Connector\Pix\BacenPix;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinancePagBank\Client\PagBankClient;
use OCA\LibreFinancePagBank\Client\PagBankEnvironment;
use Throwable;

/**
 * Charges: Pix through the BACEN Pix API (cob with our txid), boleto through the
 * Orders API. PagBank publishes no due-date Pix (cobv), so a Pix charge with a due
 * date is an immediate cob valid until the due date plus BacenPix::DAYS_AFTER_DUE.
 */
final class PagBankCharges implements ChargeProviderInterface {
    /**
     * @param Closure(BankConnectionContext):PagBankClient $resolver
     * @param Closure(BankConnectionContext):?string $notificationUrl webhook URL of the connection, if issued
     * @param ?Closure():int $clock
     */
    public function __construct(
        private readonly Closure $resolver,
        private readonly Closure $notificationUrl,
        private readonly ?Closure $clock = null,
    ) {
    }

    public function chargeMethods(BankConnectionContext $context): array {
        try {
            $credentials = $this->client($context)->credentials();
        } catch (Throwable $e) {
            throw new DomainException(FailureCodes::read('charge', $e));
        }
        $methods = [];
        if ($credentials->pixChargesEnabled()) {
            $methods[] = ChargeRequest::PIX;
        }
        if ($credentials->boletoEnabled()) {
            $methods[] = ChargeRequest::BOLETO;
        }
        return $methods;
    }

    public function createCharge(BankConnectionContext $context, ChargeRequest $request): ProviderCharge {
        if (!in_array($request->method, $this->chargeMethods($context), true)) {
            throw new DomainException('charge_method_unavailable');
        }
        $client = $this->client($context);
        if ($request->method === ChargeRequest::PIX) {
            $body = BacenPix::chargeBody($this->asImmediate($request), $client->credentials()->value('pix-key'));
            try {
                return BacenPix::chargeFrom($client->pixChargeCreate('cob', $request->chargeId, $body), $request, $this->now());
            } catch (Throwable $e) {
                throw new DomainException(FailureCodes::write('charge', $e, 'charge_unconfirmed', 'charge_not_sent'));
            }
        }
        $url = ($this->notificationUrl)($context);
        $body = OrdersMapper::boletoOrder($request, $url);
        try {
            $order = $client->orderCreate($body, $request->chargeId);
        } catch (Throwable $e) {
            throw new DomainException(FailureCodes::write('charge', $e, 'charge_unconfirmed', 'charge_not_sent'));
        }
        try {
            $charge = OrdersMapper::chargeOfOrder($order, $request) ?? throw new \RuntimeException('bank_api_response_invalid');
            $result = OrdersMapper::chargeFrom($charge, $request);
        } catch (Throwable) {
            // Sent but not understood: the core asks again later through charge().
            throw new DomainException('charge_unconfirmed');
        }
        if (($charge['status'] ?? null) === 'DECLINED') {
            // Risk analysis refused the boleto at creation: nothing payable exists.
            throw new DomainException('charge_rejected');
        }
        return $result;
    }

    public function charge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ?ProviderCharge {
        try {
            $client = $this->client($context);
            if ($request->method === ChargeRequest::PIX) {
                return BacenPix::chargeFrom($client->pixCharge('cob', $request->chargeId), $request, $this->now());
            }
            if ($providerRef !== null) {
                return OrdersMapper::chargeFrom($client->charge($providerRef), $request);
            }
            return $this->recoverBoleto($client, $request);
        } catch (Throwable $e) {
            $code = FailureCodes::read('charge', $e);
            if ($code === 'charge_not_found') {
                return null;
            }
            throw new DomainException($code);
        }
    }

    public function cancelCharge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ProviderCharge {
        $client = $this->client($context);
        if ($request->method === ChargeRequest::PIX) {
            try {
                return BacenPix::chargeFrom($client->pixChargeCancel('cob', $request->chargeId), $request, $this->now());
            } catch (Throwable $e) {
                throw new DomainException(FailureCodes::cancel('charge', $e, 'charge_unconfirmed'));
            }
        }
        if ($providerRef === null) {
            $found = $this->charge($context, $request, null) ?? throw new DomainException('charge_not_found');
            if ($found->status !== ProviderCharge::OPEN) {
                return $found;
            }
            $providerRef = (string)$found->providerRef;
        }
        try {
            return OrdersMapper::chargeFrom($client->chargeCancel($providerRef, $request->amountCents), $request);
        } catch (Throwable $e) {
            throw new DomainException(FailureCodes::cancel('charge', $e, 'charge_unconfirmed'));
        }
    }

    /**
     * The same request as an immediate cob: a due date becomes an expiration that
     * ends with the last payable day (due date + DAYS_AFTER_DUE, Brasília).
     */
    public function asImmediate(ChargeRequest $request): ChargeRequest {
        if ($request->dueOn === null) {
            return $request;
        }
        $last = (new DateTimeImmutable($request->dueOn . ' 23:59:59', new DateTimeZone(PagBankEnvironment::TIMEZONE)))
            ->modify('+' . BacenPix::DAYS_AFTER_DUE . ' days')->getTimestamp();
        $seconds = max(60, min(31536000, $last - $this->now()));
        return new ChargeRequest($request->method, $request->chargeId, $request->reference, $request->amountCents, null,
            $seconds, $request->description, $request->payer, $request->issuedOn);
    }

    /**
     * The Orders API searches orders only by charge_id (a reference_id query is a 400),
     * so a boleto whose create answer was lost cannot be looked up. Answering "not found"
     * makes the core send the create again, and the same x-idempotency-key (the charge id)
     * makes PagBank answer with the order it already created instead of a second one.
     */
    private function recoverBoleto(PagBankClient $client, ChargeRequest $request): ?ProviderCharge {
        return null;
    }

    private function client(BankConnectionContext $context): PagBankClient {
        return ConnectionBinding::client($context, PagBankProvider::ID, 'charge', $this->resolver, PagBankClient::class,
            static fn (PagBankClient $c): BankConnectionContext => $c->boundContext());
    }

    private function now(): int {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }
}
