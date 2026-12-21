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

## Known open question: which balance EDI shows

The EDI manual describes its balance as the seller's PagBank *acquiring*
balance and says it "is not the PagBank digital account". If that holds for
this account, EDI statements and balance cover sales and settlements but not
necessarily outgoing Pix (Transfers API) or Pix refunds. Compare one week of
EDI `financial` lines with the PagBank app statement first; if they differ,
statements need another source before this connection is used for
reconciliation. Charges, received Pix, refunds and transfers do not depend on
EDI.

## Behaviour to confirm

| Area | Assumption in the code | How to check |
| --- | --- | --- |
| EDI auth | HTTP Basic `edi-user:edi-token` | one read of a past day |
| EDI version | `v3.01` (manual); the API page still shows `v3.00` | same read; switch `PagBankEnvironment::EDI_VERSION` if refused |
| EDI empty day | 404 or 204 with `VALIDADO: TRUE` means no movement; without it the day is retried | read a day without sales |
| EDI completeness | a past day not `VALIDADO TRUE` fails the read and is retried; today is never read | read yesterday early in the morning |
| EDI scope | the financial extract covers the PagBank account balance used for Pix, boleto and transfers | compare a week with the PagBank app |
| EDI amounts | unsigned (sign from event type); signed values are tolerated | compare a debit line |
| Received Pix | `GET /pix` returns BACEN end-to-end ids (`E...`, 32 chars); the sandbox example shows other ids | list received Pix |
| Pix charge | no cobv; an immediate cob with a long expiration is accepted | create a R$ 0,01 charge with a due date in the sandbox |
| Pix webhook | PagBank posts to the registered URL (and/or `.../pix`) | `--register-pix`, then pay a sandbox charge (`POST /pix/pay/{txid}`) |
| Boleto | order with `reference_id` = our charge id; `GET /orders?reference_id=` finds it; `S/N` accepted as number | sandbox boleto |
| Boleto cancel | `POST /charges/{id}/cancel` also cancels a boleto | sandbox boleto, then cancel |
| Boleto paid | charge `status=PAID`, `paid_at`, `amount.summary.paid` | sandbox payment |
| Transfers | `GET /transfers?reference_id=` (no dates) lists by our key; a paged answer without ours stops as unknown, never resent; `x-idempotency-key` honoured; `amount.value` in cents | sandbox transfer of R$ 0,01 |
| Transfer ids | `TRAN_<uuid>` (stored as `TRAN` + 32 hex) | any transfer |
| Tokens | Pix and transfer tokens last a year; issuing a new one does not revoke the old | issue twice |

Real money (production charges, refunds or transfers) only with the explicit
approval of the account owner, one symbolic amount at a time.
