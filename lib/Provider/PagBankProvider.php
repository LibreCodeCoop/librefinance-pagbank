<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Provider;

use Closure;
use OCA\LibreFinance\Domain\Banking\Connector\BankConnector;
use OCA\LibreFinance\Domain\Banking\Connector\Http\CurlTransport;
use OCA\LibreFinance\Domain\Banking\Connector\Pix\BacenPixProvider;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinancePagBank\Client\PagBankClient;
use OCA\LibreFinancePagBank\Client\PagBankEnvironment;
use OCA\LibreFinancePagBank\Client\PagBankCredentials;

/**
 * The PagBank connector: one object with every capability, as the core registry
 * expects. Each capability is a small class; this is the only place that knows
 * how they are put together.
 */
final class PagBankProvider {
    public const APP_ID = 'librefinance_pagbank';
    public const ID = 'pagbank';
    public const NAME = 'PagBank';
    public const PROXY_ENV = 'LIBREFINANCE_PAGBANK_PROXY';

    /** @var array<string,PagBankClient> clients of this process, so OAuth tokens are reused across registrations */
    private static array $clients = [];

    private function __construct() {
    }

    /**
     * @param Closure(BankConnectionContext):PagBankClient $resolver
     * @param Closure(BankConnectionContext):?string $notificationUrl
     * @param ?Closure():int $clock
     */
    public static function connector(Closure $resolver, Closure $notificationUrl, ?Closure $clock = null): BankConnector {
        return new BankConnector(self::APP_ID, self::ID, self::NAME,
            statements: new PagBankStatements($resolver, $clock),
            pix: new BacenPixProvider(self::ID, $resolver),
            balance: new PagBankBalance($resolver, $clock),
            charges: new PagBankCharges($resolver, $notificationUrl, $clock),
            payments: new PagBankPayments($resolver, $notificationUrl),
            timeZone: PagBankEnvironment::TIMEZONE);
    }

    /**
     * Production resolver: credentials from the secrets directory, curl transport.
     * Clients are kept per connection for the life of the process, so OAuth
     * tokens are reused across the calls of one job run.
     *
     * @return Closure(BankConnectionContext):PagBankClient
     */
    public static function resolver(?string $secretsRoot = null): Closure {
        $transport = new CurlTransport(self::PROXY_ENV);
        return static function (BankConnectionContext $context) use ($transport, $secretsRoot): PagBankClient {
            $key = implode('|', [$secretsRoot ?? '', $context->spaceId, $context->bankAccountId, $context->credentialReference,
                (string)$context->providerAccountRef]);
            // Rotated credential files give a new fingerprint, hence a new client and new tokens.
            $credentials = PagBankCredentials::forContext($context, $secretsRoot);
            $key .= '|' . $credentials->fingerprint();
            return self::$clients[$key] ??= new PagBankClient($context, $credentials, Closure::fromCallable($transport));
        };
    }
}
