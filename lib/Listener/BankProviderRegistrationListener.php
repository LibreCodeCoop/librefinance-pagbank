<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Listener;

use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent;
use OCA\LibreFinancePagBank\Provider\PagBankProvider;
use OCA\LibreFinancePagBank\Webhook\WebhookUrls;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/** @template-implements IEventListener<RegisterBankProvidersEvent> */
final class BankProviderRegistrationListener implements IEventListener {
    public function __construct(private WebhookUrls $webhooks) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof RegisterBankProvidersEvent) {
            return;
        }
        $webhooks = $this->webhooks;
        $event->register(PagBankProvider::connector(PagBankProvider::resolver(),
            static fn (BankConnectionContext $c): ?string => $webhooks->urlFor($c->spaceId, $c->bankAccountId)));
    }
}
