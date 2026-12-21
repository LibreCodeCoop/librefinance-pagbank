<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Client;

/**
 * PagBank base URLs (developer.pagbank.com.br, "Ambientes disponíveis"): the
 * Orders API on api.pagseguro.com without mTLS; the BACEN Pix API and the
 * Transfers API on secure.api.pagseguro.com with mTLS; EDI on its own host
 * (no sandbox: EDI always reads real data).
 */
final class PagBankEnvironment {
    /** EDI manual 2025 layout; the API page still shows v3.00 (check in homologation). */
    public const EDI_VERSION = 'v3.01';
    /** PagBank dates (EDI days, transfer filters) are Brasília dates. */
    public const TIMEZONE = 'America/Sao_Paulo';

    private function __construct(
        public readonly string $name,
        public readonly string $ordersBase,
        public readonly string $secureBase,
        public readonly string $ediBase,
    ) {
    }

    public static function named(string $name): self {
        return match ($name) {
            'production' => new self('production', 'https://api.pagseguro.com', 'https://secure.api.pagseguro.com',
                'https://edi.api.pagbank.com.br'),
            'sandbox' => new self('sandbox', 'https://sandbox.api.pagseguro.com', 'https://secure.sandbox.api.pagseguro.com',
                'https://edi.api.pagbank.com.br'),
            default => throw new \DomainException('pagbank_environment_invalid'),
        };
    }

    /** @return list<string> */
    public function hosts(): array {
        return array_values(array_unique(array_map(static fn (string $u): string => (string)parse_url($u, PHP_URL_HOST),
            [$this->ordersBase, $this->secureBase, $this->ediBase])));
    }
}
