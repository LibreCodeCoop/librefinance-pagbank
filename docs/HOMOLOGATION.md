<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Homologation checklist

This connector was written from PagBank's public documentation
(developer.pagbank.com.br, the official Postman collection and the EDI manual
v3.01) without access to the bank. Free projects that integrate PagBank were
read as references only (no code copied). Before production, confirm each item
with real credentials, in the sandbox where one exists.

## Credentials to request from PagBank

- BACEN Pix API: client id, client secret and mTLS certificate (requested through PagBank support).
- Orders API: account token (PagBank account panel).
- Transfers API: client id and secret with scopes `transfer.create transfer.read`, same mTLS certificate; Pix transfers to other banks must be enabled by PagBank's commercial team.
- EDI: API token and establishment code (separate request).

## EDI covers the seller account only (confirmed)

PagBank support confirmed, and a real read showed, that EDI reports only the
sales and settlements of the seller account (card machine, payment link,
checkout). Pix received on the account key, outgoing Pix, boleto payments of
bills and fees of the digital account are not in EDI, and PagBank has no API
for the digital account statement. For an account used as a bank account,
import its statement file (OFX) instead; received Pix, charges, refunds and
transfers come from their own APIs.

## Behaviour to confirm

| Area | Assumption in the code | How to check |
| --- | --- | --- |
| EDI auth | HTTP Basic `edi-user:edi-token` | confirmed on a real read |
| EDI version | `v3.01` | confirmed on a real read |
| EDI empty day | 200 with `totalPages: 0` and header `validado: true` | confirmed; 404/204 still treated as empty |
| EDI completeness | a past day not `VALIDADO TRUE` fails the read and is retried; today is never read | read yesterday early in the morning |
| EDI scope | seller account only, not the digital account | confirmed (see above) |
| EDI amounts | unsigned (sign from event type); signed values are tolerated | compare a debit line |
| Received Pix | `GET /pix` returns BACEN end-to-end ids (`E...`, 32 chars); the sandbox example shows other ids | list received Pix |
| Pix charge | no cobv; an immediate cob with a long expiration is accepted | create a R$ 0,01 charge with a due date in the sandbox |
| Pix webhook | PagBank posts to the registered URL (and/or `.../pix`) | `--register-pix`, then pay a sandbox charge (`POST /pix/pay/{txid}`) |
| Boleto | order with `reference_id` = our charge id and `x-idempotency-key` = our charge id; `S/N` accepted as number | confirmed in the sandbox. Orders can be searched only by `charge_id` (`reference_id` is a 400), so a lost create answer reads as not found and the core resends: the same idempotency key returns the same order (confirmed) |
| Boleto cancel | `POST /charges/{id}/cancel` refuses an open boleto (400 `unable_refund`): an unpaid boleto cannot be cancelled through the API and lapses after its due date | confirmed in the sandbox; the cancel reads as rejected |
| Boleto paid | charge `status=PAID`, `paid_at`, `amount.summary.paid` | confirmed in the sandbox (it pays boletos by itself after a few minutes) |
| Transfers | `GET /transfers?reference_id=` (no dates) lists by our key; a paged answer without ours stops as unknown, never resent; `x-idempotency-key` honoured; `amount.value` in cents | sandbox transfer of R$ 0,01 |
| Transfer ids | `TRAN_<uuid>` (stored as `TRAN` + 32 hex) | any transfer |
| HTTP | `GET /charges` answers 406 to a bare `Accept: application/json` (it serves `application/vnd.pagseguro.api.v1+json`); the client accepts both | confirmed in the sandbox |
| Tokens | Pix and transfer tokens last a year; issuing a new one does not revoke the old | issue twice |

Real money (production charges, refunds or transfers) only with the explicit
approval of the account owner, one symbolic amount at a time.
