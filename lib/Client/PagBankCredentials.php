<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Client;

use OCA\LibreFinance\Domain\Banking\Connector\Http\MtlsCredentials;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * Credentials of one connection, provisioned by the operator as files in
 * <secrets dir>/pagbank/space-<S>/account-<A>/ (owner-only, never in app settings).
 * PagBank hands out a separate credential per API, so each capability is enabled
 * by its own files:
 *
 *  pix        pix-client-id, pix-client-secret, client.pem, client.key  (BACEN Pix API, mTLS)
 *  pix charge the files above plus pix-key (the receiving Pix key)
 *  boleto     orders-token  (account token of the Orders API)
 *  payments   transfer-client-id, transfer-client-secret, client.pem, client.key  (Transfers API, mTLS)
 *  statements edi-user, edi-token  (EDI API; edi-user is the establishment code)
 *  optional   client-key-password, environment ("production" or "sandbox")
 *
 * The connection's providerAccountRef is the EDI establishment code when EDI is
 * provisioned, so lines of another establishment are refused.
 */
final class PagBankCredentials {
    public const SECRETS_ENV = 'LIBREFINANCE_PAGBANK_SECRETS_DIR';
    public const FILES = ['pix-client-id', 'pix-client-secret', 'pix-key', 'orders-token', 'transfer-client-id',
        'transfer-client-secret', 'edi-user', 'edi-token', 'environment'];
    private const MAX = 8192;

    /** @param array<string,string> $values */
    private function __construct(
        public readonly PagBankEnvironment $environment,
        private readonly string $dir,
        private readonly array $values,
    ) {
    }

    /** Reads the connection's directory; a missing or unsafe directory is pagbank_credentials_unavailable. */
    public static function forContext(BankConnectionContext $context, ?string $root = null): self {
        $root ??= (string)getenv(self::SECRETS_ENV);
        $dir = rtrim($root, '/') . '/pagbank/space-' . $context->spaceId . '/account-' . $context->bankAccountId;
        if ($root === '' || $context->providerId !== 'pagbank' || !is_dir($dir) || is_link($dir)) {
            throw new \DomainException('pagbank_credentials_unavailable');
        }
        $values = [];
        foreach (self::FILES as $name) {
            $value = self::read($dir . '/' . $name);
            if ($value !== null) {
                $values[$name] = $value;
            }
        }
        return new self(PagBankEnvironment::named($values['environment'] ?? 'production'), $dir, $values);
    }

    /** Changes whenever a credential value changes; never reveals one. */
    public function fingerprint(): string {
        return hash('sha256', $this->dir . "\0" . json_encode($this->values));
    }

    public function has(string ...$names): bool {
        foreach ($names as $name) {
            if (!isset($this->values[$name])) {
                return false;
            }
        }
        return true;
    }

    public function value(string $name): string {
        return $this->values[$name] ?? throw new \DomainException('pagbank_credentials_unavailable');
    }

    public function pixEnabled(): bool {
        return $this->has('pix-client-id', 'pix-client-secret') && $this->tls() !== null;
    }

    public function pixChargesEnabled(): bool {
        return $this->pixEnabled() && $this->has('pix-key') && self::isPixKey($this->values['pix-key']);
    }

    public function boletoEnabled(): bool {
        return $this->has('orders-token');
    }

    public function paymentsEnabled(): bool {
        return $this->has('transfer-client-id', 'transfer-client-secret') && $this->tls() !== null;
    }

    public function statementsEnabled(): bool {
        return $this->has('edi-user', 'edi-token') && preg_match('/^[0-9]{1,20}$/D', $this->values['edi-user']) === 1;
    }

    public function tls(): ?MtlsCredentials {
        $password = $this->dir . '/client-key-password';
        $tls = new MtlsCredentials($this->dir . '/client.pem', $this->dir . '/client.key', is_file($password) ? $password : null);
        return $tls->usable() ? $tls : null;
    }

    /** EVP, e-mail, phone (+55...), CPF or CNPJ. */
    public static function isPixKey(string $value): bool {
        return preg_match('/^(?:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[^@\s]{1,64}@[^@\s]{1,190}|\+55[0-9]{10,11}|[0-9]{11}|[0-9]{14})$/D', $value) === 1;
    }

    /** One short secret file: owner-only, no symlink, single line. */
    private static function read(string $path): ?string {
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $perms = @fileperms($path);
        if ($perms === false || ($perms & 0o077) !== 0) {
            // Group- or world-readable secrets are refused, not silently used.
            return null;
        }
        $raw = @file_get_contents($path, false, null, 0, self::MAX + 1);
        if (!is_string($raw) || strlen($raw) > self::MAX) {
            return null;
        }
        $value = trim($raw);
        return $value === '' || preg_match('/[\x00-\x1F\x7F]/', $value) ? null : $value;
    }
}
