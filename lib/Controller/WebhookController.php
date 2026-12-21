<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Controller;

use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinance\Domain\Banking\BankSynchronizationService;
use OCA\LibreFinance\Domain\Banking\ChargeService;
use OCA\LibreFinancePagBank\AppInfo\Application;
use OCA\LibreFinancePagBank\Webhook\WebhookUrls;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * The one PagBank webhook endpoint of a connection: Pix (BACEN callback, also
 * at .../pix), boleto order updates and transfer updates all arrive here. The
 * body is never trusted: a call is only a hint to read the bank again (charges
 * now, recent statement days when auto sync is on). Outbound payments are read
 * back by the core's own payment job.
 */
final class WebhookController extends Controller {
    public const DEBOUNCE_SECONDS = 15;

    public function __construct(IRequest $request,
        private WebhookUrls $urls,
        private BankConnectionService $connections,
        private BankSynchronizationService $sync,
        private IAppConfig $config,
        private ITimeFactory $time,
        private LoggerInterface $logger) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'librefinance_pagbank_webhook')]
    #[AnonRateLimit(limit: 60, period: 60)]
    #[FrontpageRoute(verb: 'POST', url: '/webhook/{token}')]
    public function receive(string $token): JSONResponse {
        $target = $this->urls->resolve($token);
        if ($target === null) {
            $response = new JSONResponse([], Http::STATUS_NOT_FOUND);
            $response->throttle();
            return $response;
        }
        return new JSONResponse(['status' => $this->hint($target['space'], $target['connection'])]);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'librefinance_pagbank_webhook')]
    #[AnonRateLimit(limit: 60, period: 60)]
    #[FrontpageRoute(verb: 'POST', url: '/webhook/{token}/pix')]
    public function receivePix(string $token): JSONResponse {
        return $this->receive($token);
    }

    private function hint(int $spaceId, int $connectionId): string {
        $key = 'hint_' . $connectionId;
        $now = $this->time->getTime();
        if ($now - $this->config->getValueInt(Application::APP_ID, $key, 0, lazy: true) < self::DEBOUNCE_SECONDS) {
            return 'debounced';
        }
        $this->config->setValueInt(Application::APP_ID, $key, $now, lazy: true);
        $status = 'refreshed';
        try {
            Server::get(ChargeService::class)->refreshConnection($spaceId, $connectionId);
        } catch (\Throwable $e) {
            // Acknowledged anyway: the scheduled charge job reads the same charges again.
            $this->logger->warning('PagBank charge refresh failed', ['app' => Application::APP_ID,
                'connection' => $connectionId, 'code' => self::code($e, 'charge_refresh_failed')]);
            $status = 'deferred';
        }
        if (!$this->connections->isAutoSyncEnabled($spaceId, $connectionId)) {
            return $status;
        }
        try {
            $this->connections->requireScheduledExecutionContext($spaceId, $connectionId);
            $this->sync->refreshRecent($spaceId, $connectionId);
        } catch (\Throwable $e) {
            // Acknowledged anyway: the scheduled sync reads the same days again.
            $this->logger->warning('PagBank webhook sync failed', ['app' => Application::APP_ID,
                'connection' => $connectionId, 'code' => self::code($e, 'sync_failed')]);
            return 'deferred';
        }
        return $status;
    }

    private static function code(\Throwable $e, string $otherwise): string {
        return $e instanceof \DomainException && preg_match('/\A[a-z][a-z0-9_]{1,80}\z/D', $e->getMessage()) === 1
            ? $e->getMessage() : $otherwise;
    }
}
