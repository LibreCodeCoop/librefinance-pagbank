<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance PagBank connector

Optional Nextcloud app that connects a PagBank account to LibreFinance. It
registers one provider, `pagbank`, with the same capabilities as the Sicoob
connector, each mapped to the PagBank API that offers it:

| LibreFinance capability | PagBank API | Notes |
| --- | --- | --- |
| Statement lines | EDI, `financial` extract | D+1; sign from the event type table; unknown events go to review |
| Balance | EDI, `balances` extract | closing balance of yesterday (or the day before); `asOf` says which |
| Received Pix and refunds | BACEN Pix API (`/instant-payments`), mTLS | shared BACEN rules from the core kit |
| Pix charge | BACEN Pix API, `PUT /cob/{txid}` | no due-date cob (cobv): a due date becomes an expiration up to due date + 30 days |
| Boleto charge | Orders API | our charge id is the order `reference_id`; recovered after a lost answer |
| Outgoing Pix (key or bank data) | Transfers API, mTLS | idempotent by request key; no key lookup, bank scheduling or receipt |
| Webhook | one URL per connection | Pix, orders and transfers notify the same URL; bodies are hints only |

Real time: the core already polls Pix every minute and statements every few
minutes; the webhook only makes LibreFinance read again sooner.

## Credentials

PagBank issues a separate credential per API. The operator writes them as files
(mode 0600, owner only, no symlinks) under
`$LIBREFINANCE_PAGBANK_SECRETS_DIR/pagbank/space-<S>/account-<A>/`; each
capability turns on when its files are present:

| Capability | Files |
| --- | --- |
| Pix, refunds | `pix-client-id`, `pix-client-secret`, `client.pem`, `client.key` (`client-key-password` optional) |
| Pix charges | the files above plus `pix-key` |
| Boleto | `orders-token` |
| Outgoing Pix | `transfer-client-id`, `transfer-client-secret`, `client.pem`, `client.key` |
| Statements, balance | `edi-user` (establishment code), `edi-token` |
| Environment | `environment`: `production` (default) or `sandbox` |

The connection's provider account reference is the EDI establishment code, so
lines of another establishment are refused. An outbound proxy can be set with
`LIBREFINANCE_PAGBANK_PROXY` (`http://host:port`).

## Webhook

```
occ librefinance-pagbank:webhook <space> <connection>                 # issue or rotate
occ librefinance-pagbank:webhook <space> <connection> --register-pix  # also set it for the Pix key at PagBank
occ librefinance-pagbank:webhook <space> <connection> --status
occ librefinance-pagbank:webhook <space> <connection> --revoke
```

Outgoing Pix requires an issued webhook URL, because PagBank requires a
notification URL on every transfer.

## Development

```
composer install
LIBREFINANCE_CORE_DIR=/path/to/librefinance composer run test:unit
```

Built from PagBank's public documentation; what still needs confirmation with
real credentials is listed in [docs/HOMOLOGATION.md](docs/HOMOLOGATION.md).
