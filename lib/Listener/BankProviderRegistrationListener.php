<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Listener;

use OCA\LibreFinance\Domain\Banking\Connector\BankConnector;
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent;
use OCA\LibreFinancePagBank\Provider\PagBankProvider;
use OCA\LibreFinancePagBank\Webhook\WebhookUrls;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<RegisterBankProvidersEvent> */
final class BankProviderRegistrationListener implements IEventListener {
    public function __construct(private WebhookUrls $webhooks, private LoggerInterface $logger) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof RegisterBankProvidersEvent) {
            return;
        }
        // The kit with bank calendars (core 0.18.74+): an older core gets no provider, and says so.
        if (!class_exists(BankConnector::class) || !is_subclass_of(BankConnector::class, BankTimeZoneInterface::class)) {
            // A core without the bank connector kit: register nothing rather than break the event for every bank.
            $this->logger->error('PagBank connector needs a LibreFinance core with the bank connector kit (0.18.74 or later)',
                ['app' => PagBankProvider::APP_ID]);
            return;
        }
        $webhooks = $this->webhooks;
        $event->register(PagBankProvider::connector(PagBankProvider::resolver(),
            static fn (BankConnectionContext $c): ?string => $webhooks->urlFor($c->spaceId, $c->bankAccountId)));
    }
}
