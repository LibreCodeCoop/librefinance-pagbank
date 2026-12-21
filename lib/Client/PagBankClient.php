<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Client;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use OCA\LibreFinance\Domain\Banking\Connector\Http\BearerTokens;
use OCA\LibreFinance\Domain\Banking\Connector\Money;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpFailure;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpRequest;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinance\Domain\Banking\Connector\Pix\BacenPixApi;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use RuntimeException;

/**
 * HTTP calls of one PagBank connection. PagBank exposes four separate APIs, each
 * with its own credential (see PagBankCredentials): this class only speaks HTTP
 * and returns decoded JSON; mapping to LibreFinance values lives in the providers.
 *
 * Errors: HttpFailure (bank status), RuntimeException('bank_api_response_invalid')
 * for answers that do not parse, DomainException('pagbank_credentials_unavailable')
 * when the capability's files are missing.
 */
class PagBankClient implements BacenPixApi {
    public const PIX_SCOPES = 'cob.read cob.write pix.read pix.write webhook.read webhook.write';
    public const TRANSFER_SCOPES = 'transfer.create transfer.read';
    public const PAGE_SIZE = 1000;
    public const MAX_PAGES = 50;
    public const EDI_KINDS = ['transactional', 'financial', 'cashouts', 'balances'];

    private readonly BearerTokens $pixTokens;
    private readonly BearerTokens $transferTokens;

    /**
     * @param Closure(HttpRequest):HttpResponse $transport
     */
    public function __construct(
        private readonly BankConnectionContext $context,
        private readonly PagBankCredentials $credentials,
        private readonly Closure $transport,
    ) {
        $this->pixTokens = new BearerTokens(fn (string $scope): array => $this->issueToken('/pix/oauth2',
            'pix-client-id', 'pix-client-secret', $scope));
        $this->transferTokens = new BearerTokens(fn (string $scope): array => $this->issueToken('/oauth2/token',
            'transfer-client-id', 'transfer-client-secret', $scope));
    }

    public function boundContext(): BankConnectionContext {
        return $this->context;
    }

    public function credentials(): PagBankCredentials {
        return $this->credentials;
    }

    // ---- BACEN Pix API (mTLS) -------------------------------------------------

    public function pixReceived(DateTimeImmutable $start, DateTimeImmutable $end): array {
        $items = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $answer = $this->pix('GET', '/pix?' . http_build_query([
                'inicio' => self::rfc3339($start),
                'fim' => self::rfc3339($end),
                'paginacao.paginaAtual' => $page,
                'paginacao.itensPorPagina' => self::PAGE_SIZE,
            ]));
            $list = $answer['pix'] ?? [];
            if (!is_array($list) || !array_is_list($list)) {
                throw new RuntimeException('bank_api_response_invalid');
            }
            array_push($items, ...$list);
            $pages = $answer['parametros']['paginacao']['quantidadeDePaginas'] ?? 1;
            $pages = is_string($pages) && ctype_digit($pages) ? (int)$pages : $pages;
            if (!is_int($pages)) {
                throw new RuntimeException('bank_api_response_invalid');
            }
            if ($page + 1 >= $pages) {
                return $items;
            }
        }
        // More pages than we are willing to read: the caller must not take a partial window as complete.
        throw new RuntimeException('bank_api_response_too_large');
    }

    public function pixByEndToEndId(string $endToEndId): array {
        return $this->pix('GET', '/pix/' . rawurlencode($endToEndId));
    }

    public function pixRefund(string $endToEndId, string $refundId, int $amountCents, string $description): array {
        $body = ['valor' => Money::decimal($amountCents)];
        if (trim($description) !== '') {
            $body['descricao'] = mb_substr(trim($description), 0, 140);
        }
        return $this->pix('PUT', '/pix/' . rawurlencode($endToEndId) . '/devolucao/' . rawurlencode($refundId), $body);
    }

    public function pixRefundStatus(string $endToEndId, string $refundId): array {
        return $this->pix('GET', '/pix/' . rawurlencode($endToEndId) . '/devolucao/' . rawurlencode($refundId));
    }

    /** PagBank has no POST /cob: the txid is always ours (PUT /cob/{txid}). */
    public function pixChargeCreate(string $kind, string $txid, array $body): array {
        return $this->pix('PUT', '/' . self::chargeKind($kind) . '/' . rawurlencode($txid), $body);
    }

    public function pixCharge(string $kind, string $txid): array {
        return $this->pix('GET', '/' . self::chargeKind($kind) . '/' . rawurlencode($txid));
    }

    public function pixChargeCancel(string $kind, string $txid): array {
        return $this->pix('PATCH', '/' . self::chargeKind($kind) . '/' . rawurlencode($txid),
            ['status' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR']);
    }

    public function pixWebhook(string $pixKey): ?string {
        try {
            $url = $this->pix('GET', '/webhook/' . rawurlencode($pixKey))['webhookUrl'] ?? null;
        } catch (HttpFailure $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }
        return is_string($url) ? $url : null;
    }

    public function registerPixWebhook(string $pixKey, string $url): void {
        $this->pix('PUT', '/webhook/' . rawurlencode($pixKey), ['webhookUrl' => $url]);
    }

    public function removePixWebhook(string $pixKey): void {
        $this->pix('DELETE', '/webhook/' . rawurlencode($pixKey));
    }

    // ---- Orders API (account token, no mTLS): boleto -------------------------

    public function orderCreate(array $body, string $idempotencyKey): array {
        return $this->orders('POST', '/orders', $body, ['x-idempotency-key: ' . $idempotencyKey]);
    }

    /** @return list<array> orders created with this reference_id (newest list the bank gives) */
    public function ordersByReference(string $referenceId): array {
        $answer = $this->orders('GET', '/orders?' . http_build_query(['reference_id' => $referenceId]));
        $orders = array_is_list($answer) ? $answer : ($answer['orders'] ?? [$answer]);
        if (!is_array($orders) || !array_is_list($orders)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        return array_values(array_filter($orders, static fn (mixed $o): bool => is_array($o) && $o !== []));
    }

    public function charge(string $chargeId): array {
        return $this->orders('GET', '/charges/' . rawurlencode($chargeId));
    }

    public function chargeCancel(string $chargeId, int $amountCents): array {
        return $this->orders('POST', '/charges/' . rawurlencode($chargeId) . '/cancel',
            ['amount' => ['value' => $amountCents]]);
    }

    // ---- Transfers API (mTLS) ------------------------------------------------

    public function transferCreate(array $body, string $idempotencyKey): array {
        return $this->transfers('POST', '/transfers', $body, ['x-idempotency-key: ' . $idempotencyKey]);
    }

    public function transfer(string $transferId): array {
        return $this->transfers('GET', '/transfers/' . rawurlencode($transferId));
    }

    /**
     * Transfers PagBank lists for our reference_id. "more" is true when the bank
     * says there is a next page: then absence cannot be proven from this answer.
     *
     * @return array{transfers:list<array>, more:bool}
     */
    public function transfersByReference(string $referenceId): array {
        $answer = $this->transfers('GET', '/transfers?' . http_build_query(['reference_id' => $referenceId]));
        $list = $answer['transfers'] ?? [];
        if (!is_array($list) || !array_is_list($list)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $next = $answer['_links']['next'] ?? ($answer['links']['next'] ?? null);
        return ['transfers' => $list, 'more' => $next !== null && $next !== []];
    }

    // ---- EDI API (establishment user + token) --------------------------------

    /**
     * All lines of one day of one EDI kind.
     *
     * @return array{validated:bool, lines:list<array>}
     */
    public function ediDay(string $kind, string $date): array {
        if (!in_array($kind, self::EDI_KINDS, true) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date)) {
            throw new \InvalidArgumentException('invalid_bank_http_request');
        }
        $env = $this->credentials->environment;
        $auth = 'Authorization: Basic ' . base64_encode($this->credentials->value('edi-user') . ':'
            . $this->credentials->value('edi-token'));
        $lines = [];
        $validated = true;
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $url = $env->ediBase . '/movement/' . PagBankEnvironment::EDI_VERSION . '/' . $kind . '/' . $date . '?'
                . http_build_query(['pageNumber' => $page, 'pageSize' => self::PAGE_SIZE]);
            $response = $this->send(new HttpRequest('GET', $url, [$auth, 'Accept: application/json'], null, null,
                $env->hosts()));
            if ($response->status === 204 || ($response->status === 404 && $page === 1)) {
                // No movement that day, but only a VALIDADO TRUE answer proves it (to confirm in homologation).
                return ['validated' => strtoupper((string)$response->header('validado')) === 'TRUE', 'lines' => $lines];
            }
            $answer = $response->json();
            // VALIDADO FALSE: the day is still being processed; the lines may grow later.
            $validated = $validated && strtoupper((string)$response->header('validado')) === 'TRUE';
            $detail = $answer['detalhes'] ?? [];
            if (!is_array($detail) || !array_is_list($detail)) {
                throw new RuntimeException('bank_api_response_invalid');
            }
            array_push($lines, ...$detail);
            $pages = $answer['pagination']['totalPages'] ?? 1;
            if (!is_int($pages) || $page >= $pages) {
                return ['validated' => $validated, 'lines' => $lines];
            }
        }
        throw new RuntimeException('bank_api_response_too_large');
    }

    // ---- plumbing ------------------------------------------------------------

    private function pix(string $method, string $path, ?array $body = null): array {
        $tls = $this->credentials->tls() ?? throw new \DomainException('pagbank_credentials_unavailable');
        return $this->authorized($this->pixTokens, self::PIX_SCOPES, fn (string $token): HttpRequest => new HttpRequest(
            $method, $this->credentials->environment->secureBase . '/instant-payments' . $path,
            self::headers($token, $body), $body === null ? null : HttpRequest::json($body), $tls,
            $this->credentials->environment->hosts()));
    }

    private function transfers(string $method, string $path, ?array $body = null, array $extra = []): array {
        $tls = $this->credentials->tls() ?? throw new \DomainException('pagbank_credentials_unavailable');
        return $this->authorized($this->transferTokens, self::TRANSFER_SCOPES, fn (string $token): HttpRequest => new HttpRequest(
            $method, $this->credentials->environment->secureBase . $path, [...self::headers($token, $body), ...$extra],
            $body === null ? null : HttpRequest::json($body), $tls, $this->credentials->environment->hosts()));
    }

    private function orders(string $method, string $path, ?array $body = null, array $extra = []): array {
        $token = $this->credentials->value('orders-token');
        return $this->send(new HttpRequest($method, $this->credentials->environment->ordersBase . $path,
            [...self::headers($token, $body), ...$extra], $body === null ? null : HttpRequest::json($body), null,
            $this->credentials->environment->hosts()))->json(true);
    }

    /** One retry with a fresh token after a 401: a token revoked at the bank is not kept. */
    private function authorized(BearerTokens $tokens, string $scope, Closure $request): array {
        $response = $this->send($request($tokens->token($scope)));
        if ($response->status === 401) {
            $tokens->forget($scope);
            $response = $this->send($request($tokens->token($scope)));
        }
        return $response->json(true);
    }

    private function issueToken(string $path, string $idFile, string $secretFile, string $scope): array {
        $tls = $this->credentials->tls() ?? throw new \DomainException('pagbank_credentials_unavailable');
        $basic = base64_encode($this->credentials->value($idFile) . ':' . $this->credentials->value($secretFile));
        $body = HttpRequest::json(['grant_type' => 'client_credentials', 'scope' => $scope]);
        return $this->send(new HttpRequest('POST', $this->credentials->environment->secureBase . $path,
            ['Authorization: Basic ' . $basic, 'Content-Type: application/json', 'Accept: application/json'], $body,
            $tls, $this->credentials->environment->hosts()))->json();
    }

    private function send(HttpRequest $request): HttpResponse {
        $response = ($this->transport)($request);
        if (!$response instanceof HttpResponse) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        return $response;
    }

    /** @return list<string> */
    private static function headers(string $token, ?array $body): array {
        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        return $headers;
    }

    private static function chargeKind(string $kind): string {
        return in_array($kind, ['cob', 'cobv'], true) ? $kind : throw new \InvalidArgumentException('invalid_bank_http_request');
    }

    public static function rfc3339(DateTimeImmutable $at): string {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
