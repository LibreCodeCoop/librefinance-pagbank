<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinancePagBank\Command;

use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinancePagBank\AppInfo\Application;
use OCA\LibreFinancePagBank\Provider\PagBankProvider;
use OCA\LibreFinancePagBank\Webhook\WebhookUrls;
use OCP\IURLGenerator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ librefinance-pagbank:webhook <space> <connection> [--revoke] [--register-pix] [--status]
 *
 * Issues (or rotates) the connection's secret webhook URL. Boleto orders and
 * transfers carry it on every request; --register-pix also sets it as the
 * webhook of the connection's Pix key at PagBank. The URL is never printed:
 * it is a secret, and the bank is the only one that needs it.
 */
final class Webhook extends Command {
    public function __construct(private WebhookUrls $urls,
        private BankConnectionService $connections,
        private IURLGenerator $generator) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance-pagbank:webhook')
            ->setDescription('Issue, rotate or revoke the webhook URL of a PagBank bank connection')
            ->addArgument('space', InputArgument::REQUIRED, 'LibreFinance space id')
            ->addArgument('connection', InputArgument::REQUIRED, 'Bank connection id')
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Revoke the current URL')
            ->addOption('register-pix', null, InputOption::VALUE_NONE, 'Also register the URL as the Pix webhook at PagBank')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Say whether a URL is issued and whether PagBank has it for Pix');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $space = (int)$input->getArgument('space');
        $connection = (int)$input->getArgument('connection');
        if ($input->getOption('revoke')) {
            $output->writeln($this->urls->revoke($space, $connection) ? 'revoked' : 'not_found');
            return 0;
        }
        $context = $this->connections->requireExecutionContext($space, $connection);
        if ($context->providerId !== PagBankProvider::ID) {
            $output->writeln('<error>connection_not_pagbank</error>');
            return 1;
        }
        if ($input->getOption('status')) {
            $url = $this->urls->urlFor($context->spaceId, $context->bankAccountId);
            $output->writeln($url === null ? 'not_issued' : 'issued');
            if ($url !== null) {
                $client = PagBankProvider::resolver()($context);
                $key = $client->credentials()->pixChargesEnabled() ? $client->credentials()->value('pix-key') : null;
                $output->writeln('pix: ' . ($key === null ? 'not_configured'
                    : ($client->pixWebhook($key) === $url ? 'registered' : 'not_registered')));
            }
            return 0;
        }
        $token = $this->urls->newToken();
        $url = $this->generator->linkToRouteAbsolute(Application::APP_ID . '.webhook.receive', ['token' => $token]);
        $this->urls->save($space, $connection, $context->bankAccountId, $token, $url);
        $output->writeln('issued');
        if (!$input->getOption('register-pix')) {
            // A rotated URL revokes the old one: a Pix webhook registered before keeps calling it until re-registered.
            $output->writeln('note: run again with --register-pix if a Pix webhook was registered before');
        }
        if ($input->getOption('register-pix')) {
            $client = PagBankProvider::resolver()($context);
            if (!$client->credentials()->pixChargesEnabled()) {
                $output->writeln('<error>pix_key_not_configured</error>');
                return 1;
            }
            $client->registerPixWebhook($client->credentials()->value('pix-key'), $url);
            $output->writeln('pix_registered');
        }
        return 0;
    }
}
