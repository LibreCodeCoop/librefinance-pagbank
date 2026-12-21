<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Webhook;

use OCA\LibreFinancePagBank\AppInfo\Application;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;

/**
 * One secret webhook URL per connection. PagBank uses a single URL for every
 * event (Pix, boleto orders, transfers), and the Orders and Transfers APIs need
 * it on each request, so the URL itself is kept, as a sensitive (encrypted)
 * app value; incoming tokens are matched by their SHA-256 in constant time.
 */
final class WebhookUrls {
    public const KEY = 'webhooks';
    public const LENGTH = 48;

    public function __construct(private IAppConfig $config, private ISecureRandom $random) {
    }

    /** @return ?array{space:int, connection:int} */
    public function resolve(string $token): ?array {
        $found = self::find($this->entries(), $token);
        return $found === null ? null : ['space' => $found['space'], 'connection' => $found['connection']];
    }

    /** URL of the connection bound to this space and bank account, if one was issued. */
    public function urlFor(int $spaceId, int $bankAccountId): ?string {
        foreach ($this->entries() as $entry) {
            if ($entry['space'] === $spaceId && $entry['account'] === $bankAccountId) {
                return $entry['url'];
            }
        }
        return null;
    }

    public function newToken(): string {
        return $this->random->generate(self::LENGTH, ISecureRandom::CHAR_ALPHANUMERIC);
    }

    public function save(int $spaceId, int $connectionId, int $bankAccountId, string $token, string $url): void {
        $this->store(self::withEntry($this->entries(), $spaceId, $connectionId, $bankAccountId, $token, $url));
    }

    public function revoke(int $spaceId, int $connectionId): bool {
        $entries = $this->entries();
        $kept = self::without($entries, $spaceId, $connectionId);
        $this->store($kept);
        return count($kept) !== count($entries);
    }

    /** @return list<array{hash:string, space:int, connection:int, account:int, url:string}> */
    private function entries(): array {
        return self::decode($this->config->getValueString(Application::APP_ID, self::KEY, '[]', lazy: true));
    }

    private function store(array $entries): void {
        $this->config->setValueString(Application::APP_ID, self::KEY, json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            lazy: true, sensitive: true);
    }

    public static function wellFormed(string $token): bool {
        return preg_match('/\A[A-Za-z0-9]{' . self::LENGTH . '}\z/D', $token) === 1;
    }

    public static function find(array $entries, string $token): ?array {
        if (!self::wellFormed($token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $found = null;
        foreach ($entries as $entry) {
            // Every entry is compared in constant time; no early exit on a match.
            if (hash_equals($entry['hash'], $hash)) {
                $found = $entry;
            }
        }
        return $found;
    }

    public static function withEntry(array $entries, int $spaceId, int $connectionId, int $bankAccountId, string $token,
        string $url): array {
        if ($spaceId < 1 || $connectionId < 1 || $bankAccountId < 1 || !self::wellFormed($token)
            || !str_starts_with($url, 'https://') || !str_contains($url, $token)) {
            throw new \InvalidArgumentException('pagbank_webhook_invalid');
        }
        $entries = array_values(array_filter(self::without($entries, $spaceId, $connectionId),
            static fn (array $e): bool => !($e['space'] === $spaceId && $e['account'] === $bankAccountId)));
        $entries[] = ['hash' => hash('sha256', $token), 'space' => $spaceId, 'connection' => $connectionId,
            'account' => $bankAccountId, 'url' => $url];
        return $entries;
    }

    public static function without(array $entries, int $spaceId, int $connectionId): array {
        return array_values(array_filter($entries,
            static fn (array $e): bool => !($e['space'] === $spaceId && $e['connection'] === $connectionId)));
    }

    public static function decode(string $json): array {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $e) {
            if (is_array($e) && is_string($e['hash'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/D', $e['hash']) === 1
                && is_int($e['space'] ?? null) && is_int($e['connection'] ?? null) && is_int($e['account'] ?? null)
                && is_string($e['url'] ?? null) && str_starts_with($e['url'], 'https://')) {
                $out[] = ['hash' => $e['hash'], 'space' => $e['space'], 'connection' => $e['connection'],
                    'account' => $e['account'], 'url' => $e['url']];
            }
        }
        return $out;
    }
}
