<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Contributor guidance

This app is a LibreFinance bank connector built on the core kit
(`lib/Domain/Banking/Connector`, guide in the core's `docs/BANK-CONNECTORS.md`).
The core owns connections, staging, deduplication, checkpoints, charges,
payments and reconciliation; this app only talks to PagBank.

- One capability per class in `lib/Provider`; `PagBankProvider::connector()` is the only place that assembles them into the single registered `BankConnector`.
- HTTP lives in `lib/Client/PagBankClient.php`; mapping rules are pure static classes (`EdiMapper`, `OrdersMapper`, `TransfersMapper`) with unit tests.
- Fail with the core's closed codes only (`FailureCodes`, `OutboundPaymentException`); never pass bank text, paths or payloads in exception messages.
- Credentials are files per connection (see README); never in app settings, logs, fixtures or CI.
- No customer data or real financial operations in tests: every bank answer is scripted (`tests/php/Unit/Support/FakeBank.php`); tests never send, schedule or cancel a real payment or charge.
- Webhook bodies are hints only; the bank is always read back.
- Signed incremental DCO commits; preserve SPDX notices. PagBank behaviour not confirmed against the bank is listed in `docs/HOMOLOGATION.md`.
