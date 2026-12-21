<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Tests\Unit\Support;

use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpRequest;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinancePagBank\Client\PagBankClient;
use OCA\LibreFinancePagBank\Client\PagBankCredentials;
use RuntimeException;

/**
 * Scripted PagBank for tests: answers by method + URL pattern, records every
 * request. Nothing leaves the process; all data here is synthetic.
 */
final class FakeBank {
    public const ESTABLISHMENT = '126984538';
    public const ALL = ['pix-client-id', 'pix-client-secret', 'pix-key', 'orders-token', 'transfer-client-id',
        'transfer-client-secret', 'edi-user', 'edi-token', 'client.pem', 'client.key', 'environment'];

    /** @var list<HttpRequest> */
    public array $requests = [];
    /** @var list<array{string,string,mixed}> */
    private array $routes = [];

    /** @param HttpResponse|list<HttpResponse>|array|callable $answer plain arrays are JSON 200 */
    public function on(string $method, string $pattern, mixed $answer): self {
        $this->routes[] = [$method, $pattern, $answer];
        return $this;
    }

    public function __invoke(HttpRequest $request): HttpResponse {
        $this->requests[] = $request;
        foreach ($this->routes as $i => [$method, $pattern, $answer]) {
            if ($method !== $request->method || !preg_match($pattern, $request->url)) {
                continue;
            }
            if (is_array($answer) && array_is_list($answer) && $answer !== [] && $answer[0] instanceof HttpResponse) {
                // A sequence: each call takes the next answer, the last one repeats.
                $next = count($answer) > 1 ? array_shift($answer) : $answer[0];
                $this->routes[$i][2] = $answer;
                return $next;
            }
            if ($answer instanceof HttpResponse) {
                return $answer;
            }
            if ($answer instanceof \Closure) {
                return $answer($request);
            }
            // EDI answers of finished days carry VALIDADO TRUE unless a test scripts otherwise.
            return new HttpResponse(200, json_encode($answer, JSON_UNESCAPED_SLASHES),
                str_contains($request->url, '/movement/') ? ['validado' => 'TRUE'] : []);
        }
        if (preg_match('#/(pix/oauth2|oauth2/token)$#', $request->url)) {
            return new HttpResponse(200, json_encode(['access_token' => 'test-token-' . count($this->requests),
                'token_type' => 'Bearer', 'expires_in' => 31536000]));
        }
        throw new RuntimeException('unexpected request ' . $request->method . ' ' . $request->url);
    }

    /** @return list<HttpRequest> requests other than token requests */
    public function calls(): array {
        return array_values(array_filter($this->requests,
            static fn (HttpRequest $r): bool => !preg_match('#/(pix/oauth2|oauth2/token)$#', $r->url)));
    }

    public static function context(int $account = 2): BankConnectionContext {
        return new BankConnectionContext(1, $account, 'pagbank', 'BRL', 'pagbank/space-1/account-' . $account, self::ESTABLISHMENT);
    }

    /**
     * Secrets root with the named files (synthetic values), mode 0600.
     *
     * @param list<string> $files
     */
    public static function secrets(array $files, string $environment = 'sandbox', int $account = 2): string {
        $root = sys_get_temp_dir() . '/pagbank-test-' . bin2hex(random_bytes(6));
        $dir = $root . '/pagbank/space-1/account-' . $account;
        mkdir($dir, 0700, true);
        $values = ['pix-client-id' => 'pix-id', 'pix-client-secret' => 'pix-secret',
            'pix-key' => '00000000-0000-4000-8000-000000000001', 'orders-token' => 'orders-token-value',
            'transfer-client-id' => 'tr-id', 'transfer-client-secret' => 'tr-secret', 'edi-user' => self::ESTABLISHMENT,
            'edi-token' => 'edi-token-value', 'client.pem' => 'CERT', 'client.key' => 'KEY', 'environment' => $environment];
        foreach ($files as $name) {
            file_put_contents($dir . '/' . $name, $values[$name] . "\n");
            chmod($dir . '/' . $name, 0600);
        }
        return $root;
    }

    /** @param list<string> $files */
    public function client(array $files = self::ALL, ?BankConnectionContext $context = null): PagBankClient {
        $context ??= self::context();
        return new PagBankClient($context, PagBankCredentials::forContext($context,
            self::secrets($files, 'sandbox', $context->bankAccountId)), \Closure::fromCallable($this));
    }

    /**
     * @param list<string> $files
     * @return \Closure(BankConnectionContext):PagBankClient
     */
    public function resolver(array $files = self::ALL): \Closure {
        $client = null;
        return function (BankConnectionContext $c) use (&$client, $files): PagBankClient {
            return $client ??= $this->client($files, $c);
        };
    }

    public static function header(HttpRequest $request, string $name): ?string {
        foreach ($request->headers as $line) {
            [$key, $value] = explode(': ', $line, 2);
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }
        return null;
    }
}
