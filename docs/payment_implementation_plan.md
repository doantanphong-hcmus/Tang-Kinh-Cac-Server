# Project Plan: Tang Kinh Cac Payments and Content Access (MVP)

- **Plan status:** Proposed
- **Plan date:** 2026-12-05
- **Target start:** 2026-12-07 (Monday)
- **Target release candidate:** 2026-12-12 (Saturday)
- **Source documents:** Payment and Content Access Requirements (2026-12-05), `specification.md`, `laravel_backend_architecture.md`, `coding_conventions.md`, `implementation_plan.md`
- **Supersedes:** the "Payments, subscriptions, ownership, or VIP entitlements" line in the Won't Have list of `implementation_plan.md` and `specification.md`. It also supersedes the earlier Ngan Luong top-up requirements, which never reached code.

## 1. Executive Summary

| Field | Value |
| --- | --- |
| Goal | Let a signed-in reader buy a single book or a VIP package in VND by VietQR bank transfer. SePay confirms the payment, and the server grants the book or VIP period exactly once. Ebook and audiobook delivery then honour that access. |
| Scope | Pricing and quotes, payment orders, VietQR instructions, the SePay webhook, matching and fulfilment, book ownership, VIP periods, history, support commands for reconciliation and refunds, OpenAPI, and the Android guide. |
| Delivery strategy | Contract first: Android gets a draft OpenAPI on Day 1. Each later day ships a vertical slice with schema, action, endpoint, tests, and contract. Money paths are atomic and idempotent from the first commit. |
| Timeline | 6 working days, 2026-12-07 to 2026-12-12. Saturday is the live-money rehearsal and sign-off day, not spare time. |
| Baseline capacity | One full-time backend developer (about 6.0 d of planned effort, no slack), Android part time from Day 1, and a reviewer/QA on Days 4–6. |
| Release condition | Every row of the requirement's §6 exception table has an automated test. One real transfer through the BIDV VA completes end to end. Decisions D1–D7 are signed off before any paid product is enabled. |

The week has no slack. If a day slips, apply the cut line in §11 instead of shortening security, idempotency, or tests. Paid sales stay disabled (`PAYMENTS_CHECKOUT_ENABLED=false`) until the business decisions in §3 are final. The code can ship before the prices are known.

## 2. Scope and Priorities

### Must Have — MVP release scope

- Book access tiers `free`, `vip` (VIP library), and `premium` (retail only), plus an optional per-book `price_vnd`.
- Time-limited VIP stored as an expiry timestamp instead of the current static `users.membership` flag.
- A single access rule that grants access when the book is **free**, **owned**, or **in the VIP library while the reader's VIP is active**. The rule applies to EPUB descriptors, EPUB downloads, audiobook descriptors, track lists, and audio streams.
- Per-reader catalog fields: `price_vnd`, `vip_price_vnd`, `is_purchasable`, `is_owned`, `can_access`, and `access_reason`.
- A server-side quote (list price, VIP discount, final whole-VND amount, benefits, duration, and a renewal statement) and a VIP package list.
- Payment orders that snapshot the quoted terms, a unique transfer reference, and a payment deadline.
- Payment instructions: bank, VA account number, account name, exact amount, reference, a VietQR (EMVCo) payload, and the deadline.
- Order status, order history, and user cancellation of unpaid orders.
- An authenticated SePay webhook that stores every incoming transfer as evidence and deduplicates by SePay transaction ID.
- Atomic matching and fulfilment, with one ownership grant per book and one VIP period per order.
- Under-review handling for wrong amount, late payment, missing or ambiguous reference, recipient mismatch, already-owned books, and money arriving on cancelled or expired orders.
- Endpoints for the personal library and for VIP status and history.
- Artisan support commands to review, resolve, refund, and complete refunds. None of them delete financial history.
- A checkout kill switch, scheduled order expiry, OpenAPI, and `docs/Guide/payments.md`.

### Should Have — implement if the week allows

- A `payments:sync-sepay` command that pulls recent transactions from the SePay transaction API to backfill missed webhooks.
- A dedicated `payments` log channel with request IDs.
- Query-count guards on the library and order-history lists, matching the C14 pattern.

### Could Have — after MVP acceptance

- An admin web dashboard for reconciliation.
- Push or in-app notifications on payment confirmation (Android polls in the MVP).
- Promotions, coupons, and discount stacking.

### Won't Have — explicitly outside the MVP

- A wallet, balance, virtual currency, or top-up.
- Automatic recurring debit or auto-renewal.
- An automated refund API toward the bank. Refunds are manual bank transfers recorded by support.
- The annual-package gift book (spec §3: no eligible selection or claim rules exist yet).
- Card, e-wallet API, or in-app-purchase integrations. MoMo is used only as a QR-scanning transfer app.
- Per-order virtual accounts (the SePay "VA by order" API targets BIDV business accounts, and the requirement uses a personal VA).

## 3. Decisions Required Before Sales (Day 0)

Development uses the proposed defaults. Every value is configuration or seed data, so changing one does not change code. Checkout stays disabled until the project owner signs off each row.

| ID | Decision | Proposed default for build | Owner | Needed by |
| --- | --- | --- | --- | --- |
| D1 | VIP package prices and durations | 1M = 69,000 VND / 30 d; 3M = 179,000 VND / 90 d; 1Y = 599,000 VND / 365 d | Project owner | Before sales |
| D2 | Payment window | 30 minutes. The window does not need to outlast SePay's roughly 33-minute retry span, because matching uses the bank transaction time, not the webhook arrival time. | Project owner | Day 3 |
| D3 | VIP discount rounding | `discount = floor(list_price × 10 / 100)` and `amount = list_price − discount`. Example: 49,000 → discount 4,900 → pay 44,100. | Project owner | Day 2 |
| D4 | Per-book retail prices and tiers (free / VIP library / premium) | Seed placeholder prices on demo books only; production titles stay unpriced (not purchasable) | Project owner | Before sales |
| D5 | Late payment (bank time after the deadline) | Do not auto-fulfil. Mark the order `under_review`, then support honours the quote or refunds. | Project owner | Day 4 |
| D6 | Refund terms, fees, partial refunds, consumed VIP time | Support records any full or partial refund. Revoking access is an explicit choice per refund and is never automatic. | Project owner | Before sales |
| D7 | Existing `membership = 'vip'` users in production | Convert to `vip_expires_at = NULL` (not VIP) and list them for manual handling. Demo seed accounts get a fresh 30-day period. | Project owner | Day 2 |
| D8 | Owned books later archived | Out of MVP: do not archive a book that has owners. Owner access to archived books comes in a later change. | Project owner | Day 6 |

### Day 0 prerequisites (project owner, before 2026-12-07)

| ID | Prerequisite | Evidence |
| --- | --- | --- |
| P01 | SePay account active, with the BIDV personal account and VA linked and transaction notifications confirmed | Screenshot of the SePay bank/VA page with the VA number and account name |
| P02 | SePay webhook created with **API Key** authentication and auto-retry on server error enabled | Webhook ID and API key delivered through a secret channel, never in chat or git |
| P03 | SePay payment-code structure set to prefix `TKC` and an 8-character alphanumeric suffix (only a hint, because the backend parses `content` itself) | Screenshot |
| P04 | A public HTTPS URL for the webhook during development (for example a Cloudflare tunnel to `php artisan serve`) and for production | URL recorded in `.env` |
| P05 | D1–D8 owner and sign-off date assigned | This table updated |

## 4. Team Allocation

| Role | Person | Primary responsibilities | Planned load |
| --- | --- | --- | --- |
| Backend owner | To assign | Schema, access rule, pricing, orders, webhook, fulfilment, support commands, tests, OpenAPI | 100% Days 1–6 |
| Android integrator | To assign | Checkout UI from the Day 1 draft contract, QR rendering, status polling, library and VIP screens, smoke test | 30–50% Days 1–6 |
| Reviewer / QA | To assign | Money-path review, exception matrix, live transfer rehearsal, security sign-off | 25% Days 4–6 |
| Project owner | To assign | Day 0 prerequisites, decisions D1–D8, live test transfers, sales go-live | Day 0 and Day 6 |

If one person holds several roles, the security review (PAY19) and the live rehearsal (PAY18) remain separate checklist items with recorded evidence.

## 5. Delivery Principles

1. **The server decides money.** The client sends only *what* to buy (book ID or package code). Price, discount, VIP state, amount, and duration come from the server and are frozen on the order.
2. **Evidence first, interpretation second.** Every incoming transfer is stored as-is before any matching. Nothing is ever deleted or overwritten. Support resolutions are new rows or fields.
3. **Exactly once by construction.** Uniqueness lives in the database (SePay transaction ID, order reference, one live ownership per user and book, one VIP period per order). Application checks only produce friendly errors.
4. **Confirm and fulfil in one transaction.** An order can be `paid` only if its ownership or VIP period exists in the same commit.
5. **When in doubt, review; never guess.** Any mismatch puts the case under review with a reason. It never grants a different product and never drops money.
6. **Reuse the existing patterns.** Follow the Actions in `app/Actions`, the exception mapping in `ApiErrorResponse`, the envelope conventions, `insertOrIgnore` with locks, and the Artisan closures in `routes/console.php`. Add no payment SDK or generic service layer.

## 6. Domain Design

### 6.1 Access rule (single source of truth)

`EnsureBookAccess::forUser(Book, ?User)` becomes:

| Book tier | Granted when | Otherwise |
| --- | --- | --- |
| `free` | Always | — |
| `vip` | The reader owns the book **or** `users.vip_expires_at > now()` | `CONTENT_ACCESS_DENIED` (403) |
| `premium` | The reader owns the book | `CONTENT_ACCESS_DENIED` (403) |

- `forSignedUrl` keeps re-checking at stream time. `CreateSignedMediaUrl` must add the `member` parameter for **every non-free book**, not only `vip`. As a result, VIP expiry or a refund revocation takes effect at the next signed URL, which lasts at most 5 minutes.
- Ownership never depends on VIP state or on the book's current tier (requirement §2).

### 6.2 Schema changes

| Table / column | Purpose | Key constraints |
| --- | --- | --- |
| `books.access_level` | Adds `premium` to `free`/`vip` | Raw `ALTER` of the enum check constraint |
| `books.price_vnd` (unsigned int, nullable) | Retail price; `NULL` means not for sale | `CHECK (price_vnd IS NULL OR price_vnd > 0)`, `CHECK (access_level <> 'free' OR price_vnd IS NULL)` |
| `users.vip_expires_at` (timestamptz, nullable) | Current VIP end | Replaces the `users.membership` column. API `membership` stays, derived as `vip` or `standard` from the timestamp. |
| `payment_orders` | One purchase attempt with frozen terms | `reference` unique; `product_type` in (`book`,`vip_package`) with the matching non-null column; `amount_vnd = list_price_vnd − discount_vnd > 0`; `status` in (`pending`,`paid`,`expired`,`cancelled`,`under_review`); `refund_status` in (`none`,`pending`,`completed`) |
| `payment_transactions` | Raw incoming-transfer evidence | `(provider, provider_transaction_id)` unique; `raw_payload` jsonb; `match_status` in (`matched`,`unmatched`,`amount_mismatch`,`late`,`already_owned`,`order_closed`,`recipient_mismatch`,`ambiguous_reference`,`resolved`); never deleted |
| `book_ownerships` | Permanent purchased access | Partial unique `(user_id, book_id) WHERE revoked_at IS NULL`; `order_id` FK; `revoked_at` and `revoked_by_refund_id` for explicit refunds only |
| `vip_periods` | Membership history | `order_id` unique; `ends_at > starts_at`; `revoked_at` nullable |
| `payment_refunds` | Refund record | FK to the order and optional transaction; `amount_vnd > 0`; `status` in (`pending`,`completed`); `revoke_access` boolean; `note`, `bank_reference`, `recorded_by` |
| `payment_resolutions` | Support decisions | FK to the transaction and/or order; `action`, `note`, `recorded_by`, `created_at`; append-only |

`payment_orders` columns: `id`, `user_id`, `reference`, `product_type`, `book_id`, `vip_package_code`, `product_name`, `list_price_vnd`, `discount_vnd`, `discount_reason`, `amount_vnd`, `vip_duration_days`, `status`, `review_reason`, `refund_status`, `expires_at`, `paid_at`, `cancelled_at`, and timestamps. Indexes: `(user_id, created_at, id)`, `(status, expires_at)`, and a partial index on pending orders for `(user_id, product_type, book_id, vip_package_code)`.

VIP packages live in `config/payments.php` (code, name, price, duration days, active). `shortcut: package terms are config, so changing a price needs a config deploy; move them to a table when marketing needs self-service pricing.` Orders snapshot the terms, so a config change never alters an existing order.

### 6.3 Order lifecycle

```text
                    ┌──────── user cancel ────────> cancelled ─┐
create ──> pending ─┼──────── window passes ──────> expired  ──┼─ money arrives ─> under_review
                    └── matching transfer (bank time ≤ expires_at, exact amount) ─> paid (+ entitlement)
pending ── wrong amount / already owned ─> under_review
under_review ── support resolve ─> paid (+ entitlement) or refund_status = pending → completed
paid ── refund ─> refund_status = pending → completed (access revoked only if revoke_access)
```

### 6.4 Matching rules (webhook → order)

Processing order inside one DB transaction:

1. Verify `Authorization: Apikey …` with `hash_equals` (401 otherwise). Validate the payload shape and ignore `transferType = out` (stored, not matched).
2. Run `insertOrIgnore` on the transaction by SePay `id`. If it already exists, return the stored outcome with 200 `{"success": true}`.
3. If the recipient (`accountNumber`/`subAccount`) is not the configured VA, mark `recipient_mismatch`.
4. Extract references with `/\bTKC[0-9A-Z]{8}\b/` from the upper-cased `content`. No match gives `unmatched`; more than one distinct reference gives `ambiguous_reference`.
5. Load the order with `lockForUpdate()`. Then:

| Condition | Order result | Transaction result |
| --- | --- | --- |
| `pending` or `expired`, `transactionDate ≤ expires_at`, exact amount, product fulfillable | `paid` plus entitlement | `matched` |
| Amount differs | `under_review` (`amount_mismatch`) | `amount_mismatch` |
| `transactionDate > expires_at` | `under_review` (`late`) | `late` |
| Book already owned through another order | `under_review` (`already_owned`) | `already_owned` |
| Order `cancelled` (reader cancelled, then paid anyway) | `under_review` (`order_closed`) | `order_closed` |
| Order already `paid` (second transfer for the same order) | Stays `paid`; the transaction is listed by `payments:review` for refund | `order_closed` |

Fulfilment:

- **Book:** insert into `book_ownerships`. A unique violation means the book is already owned, which follows the `already_owned` row.
- **VIP:** lock the user row, compute `starts_at = max(now(), vip_expires_at)` and `ends_at = starts_at + vip_duration_days`, insert a `vip_periods` row (unique per order), and set `users.vip_expires_at = ends_at`. Confirmation time, not order time, starts a new period, so delayed processing never consumes purchased time. Renewal of active VIP keeps the remaining days.

SePay sender bank does not matter. Only the received transfer is evaluated (requirement §6, last row).

### 6.5 API surface (all under `/api/v1`, Sanctum except the webhook)

| Method and path | Purpose | Notable errors |
| --- | --- | --- |
| `GET /payments/vip-packages` | Packages with price, duration, discount note, projected `starts_at`/`expires_at` for the reader, renewal statement | — |
| `GET /payments/quote?product_type=book&book_id={id}` / `?product_type=vip_package&package={code}` | Exact quote without creating an order | `BOOK_NOT_FOUND`, `BOOK_NOT_PURCHASABLE`, `BOOK_ALREADY_OWNED`, `VIP_PACKAGE_NOT_FOUND` |
| `POST /payments/orders` | Create an order, or return the reader's identical live pending order (200 instead of 201) | The above plus `CHECKOUT_DISABLED` (503) and `TOO_MANY_PENDING_ORDERS` (429) |
| `GET /payments/orders` | Paginated history covering both books and VIP | — |
| `GET /payments/orders/{reference}` | Status polling and instructions | `NOT_FOUND` for another reader's order |
| `POST /payments/orders/{reference}/cancel` | Cancel an unpaid order (moves no money) | `ORDER_NOT_CANCELLABLE` (409) |
| `GET /me/library` | Owned books with acquisition time and order reference | — |
| `GET /me/membership` | `is_active`, `expires_at`, and the periods history | — |
| `POST /payments/sepay/webhook` | SePay notifications (API-key auth, no Sanctum) | 401 on a bad key, 422 on a bad shape, 2xx with `{"success": true}` once stored |

Order resource fields: `reference`, `status`, `review_reason`, `refund_status`, `product` (type, book summary or package), `list_price_vnd`, `discount_vnd`, `amount_vnd`, `vip_duration_days`, `expires_at`, `paid_at`, `fulfilment` (ownership or VIP period), `instructions` (`bank_name`, `bank_bin`, `account_number`, `account_name`, `amount_vnd`, `transfer_content`, `qr_payload`, `expires_at`; omitted once the order is closed), and `support` (contact and a "do not pay again" message for unconfirmed transfers).

### 6.6 Configuration (`config/payments.php` + `.env.example`)

`PAYMENTS_CHECKOUT_ENABLED`, `PAYMENTS_WINDOW_MINUTES`, `PAYMENTS_VIP_DISCOUNT_PERCENT`, `PAYMENTS_REFERENCE_PREFIX`, `PAYMENTS_MAX_PENDING_ORDERS`, `PAYMENTS_BANK_NAME`, `PAYMENTS_BANK_BIN` (BIDV 970418), `PAYMENTS_ACCOUNT_NUMBER` (VA), `PAYMENTS_ACCOUNT_NAME`, `PAYMENTS_SUPPORT_CONTACT`, `SEPAY_WEBHOOK_API_KEY`, the package list, and a test-only `PAYMENTS_REHEARSAL_PACKAGE_PRICE` for the Day 6 live transfer (disabled in production).

## 7. Phase Breakdown

### Day 1 — Contract and Payment Schema (Mon 2026-12-07)

**Milestone M1: Android unblocked, schema migrates — 2026-12-07**

| ID | Task | Description | Owner | Effort | Depends on | Deadline |
| --- | --- | --- | --- | --- | --- | --- |
| PAY01 | Draft payments contract | Add `openapi/payments-planned.yaml` with every §6.5 operation, the order/quote/package/library/membership schemas, status and review enums, error codes, and examples. Share it with Android. | Backend | 0.25 d | D-table | Dec 7 AM |
| PAY02 | Payments configuration | Create `config/payments.php` and update `.env.example` (§6.6) with the kill switch defaulting to off. Never commit secrets. | Backend | 0.25 d | — | Dec 7 |
| PAY03 | Payment schema, models, factories | Add the migration for `payment_orders`, `payment_transactions`, `book_ownerships`, `vip_periods`, `payment_refunds`, and `payment_resolutions` with every §6.2 check, unique, and index. Add models, casts, and factories with `paid`/`underReview`/`expired` states, plus a migration test like `CommunityMigrationTest`. | Backend | 0.5 d | PAY02 | Dec 7 |
| PAY04 | Android checkout skeleton | Build screens against the draft: product review, instructions with QR, copy buttons, deadline, status polling. | Android | ongoing | PAY01 | Dec 9 |

**Exit criteria**

- `migrate:fresh --seed` succeeds, and the migration test proves the uniqueness rules (duplicate SePay ID, second live ownership, second VIP period per order) are rejected by PostgreSQL.
- Android has acknowledged the draft contract.

### Day 2 — Access Model and Pricing (Tue 2026-12-08)

**Milestone M2: Unified access rule and server quotes — 2026-12-08**

| ID | Task | Description | Owner | Effort | Depends on | Deadline |
| --- | --- | --- | --- | --- | --- | --- |
| PAY05 | Tier and VIP-expiry migration | Add `premium` and `price_vnd` to `books`. Add `users.vip_expires_at`, migrate the data per D7, drop `users.membership`, and derive `membership` in `UserResource`. Add `User::hasActiveVip()` and a factory `vip()` state. Update `UserSeeder`, `CatalogSeeder`, `ImportedCatalogSeeder`, and `DatabaseSeederTest`. | Backend | 0.25 d | PAY03 | Dec 8 |
| PAY06 | Unified access rule | Rewrite `EnsureBookAccess` per §6.1 and sign the `member` parameter for all non-free books in `CreateSignedMediaUrl` and the EPUB/track controllers. Extend `VipContentAccessTest` to cover owned premium, expired VIP, VIP plus not owned, and ownership surviving VIP expiry or a tier change, across all five media endpoints. | Backend | 0.25 d | PAY05 | Dec 8 |
| PAY07 | Quote action and endpoints | Add `app/Actions/Payments/QuotePurchase` (purchasable, owned, VIP discount per D3, package lookup) with unit tests for the rounding examples, plus `GET /payments/quote` and `GET /payments/vip-packages`. | Backend | 0.25 d | PAY05 | Dec 8 |
| PAY08 | Catalog purchase fields | Add `price_vnd`, `vip_price_vnd`, `is_purchasable`, `is_owned`, `can_access`, and `access_reason` to the book list and detail via `withExists` (no N+1). Update `BookResourceTest` and the list/detail tests. | Backend | 0.25 d | PAY06 | Dec 8 |

**Exit criteria**

- Every existing test passes with the new tier model, and the VIP denial tests still pass for non-VIP readers.
- One access rule decides catalog flags, descriptors, downloads, and streams, as the tests prove.

### Day 3 — Checkout (Wed 2026-12-09)

**Milestone M3: Reader can create an order and see payment instructions — 2026-12-09**

| ID | Task | Description | Owner | Effort | Depends on | Deadline |
| --- | --- | --- | --- | --- | --- | --- |
| PAY09 | Create order | Add `POST /payments/orders` with the kill switch, `throttle:10,1`, a pending cap, and `BOOK_ALREADY_OWNED` (409, includes the access info). It reuses an identical live pending order. It snapshots the quote in one transaction and generates a reference (`TKC` + 8 random Crockford base32 characters with a retry on unique collision). The deadline is `now + window`. Add the new exceptions and mappings to `ApiErrorResponse`. | Backend | 0.5 d | PAY07 | Dec 9 |
| PAY10 | Payment instructions and VietQR | Add an action that builds the EMVCo VietQR payload (BIN, VA, amount, `TKC…` purpose, CRC16-CCITT) with no new dependency. Unit-test it against a known-good payload. The resource omits instructions once the order is not `pending`. | Backend | 0.25 d | PAY09 | Dec 9 |
| PAY11 | Order read, list, cancel | Add `GET /payments/orders`, `GET /payments/orders/{reference}` (owner only, 404 otherwise), and `POST …/cancel` (pending only; idempotent for an already-cancelled order). | Backend | 0.25 d | PAY09 | Dec 9 |

**Exit criteria**

- A repeated create returns the same order. A reader can never see or cancel another reader's order. Client-supplied price fields are ignored.
- The QR payload scans in the BIDV app and in MoMo on the rehearsal VA (manual check, recorded).

### Day 4 — Confirmation and Fulfilment (Thu 2026-12-10)

**Milestone M4: Paid transfers grant access exactly once — 2026-12-10**

| ID | Task | Description | Owner | Effort | Depends on | Deadline |
| --- | --- | --- | --- | --- | --- | --- |
| PAY12 | SePay webhook ingest | Add a route outside the `auth:sanctum` group, API-key verification with `hash_equals`, payload validation, `insertOrIgnore` evidence storage with `raw_payload`, and a recipient check. Respond 2xx with `{"success": true}` for stored or duplicate notices and 5xx only when our database fails, so SePay retries. Never log the key. | Backend | 0.25 d | PAY03 | Dec 10 |
| PAY13 | Matching and fulfilment | Add `app/Actions/Payments/ProcessIncomingTransfer` per §6.4: reference extraction, order lock, the rule table, ownership insert, and the VIP extension with a user-row lock. Status, entitlement, and the transaction match all commit together. | Backend | 0.5 d | PAY12 | Dec 10 |
| PAY14 | Expiry job and exception matrix | Add the `payments:expire-orders` closure in `routes/console.php`, scheduled every minute. Correctness never depends on it, because matching uses bank time. Add `PaymentWebhookTest` with one test per requirement §6 row, plus a replayed webhook, two transfers for one order, two orders for one book, and VIP renewal while active, after expiry, and with two packages processed back to back. | Backend | 0.25 d | PAY13 | Dec 10 |
| PAY15 | Money-path review | Review locks, transaction boundaries, uniqueness, rounding, and authorization on PAY09–PAY14. | Reviewer | 0.25 d | PAY14 | Dec 10 |

**Exit criteria**

- Each requirement §6 row has a passing test.
- Replaying any webhook any number of times changes nothing after the first delivery.
- No test can produce a `paid` order without its entitlement, or an entitlement without a `paid` order or a support resolution.

### Day 5 — History, Support, and Documentation (Fri 2026-12-11)

**Milestone M5: Feature-complete MVP — 2026-12-11**

| ID | Task | Description | Owner | Effort | Depends on | Deadline |
| --- | --- | --- | --- | --- | --- | --- |
| PAY16 | Library and membership | Add `GET /me/library` (paginated owned books, live ownerships only) and `GET /me/membership` (current status plus period history), with query-count tests. | Backend | 0.25 d | PAY13 | Dec 11 |
| PAY17 | Support commands | Add `payments:review` (lists unresolved transactions and under-review orders), `payments:resolve {transaction} --order= --fulfil or --dismiss --note=`, `payments:refund {reference} --amount= --revoke-access --note=`, and `payments:refund-complete {refund} --bank-ref=`. Each writes `payment_resolutions` or `payment_refunds` with `recorded_by` and never deletes rows. Revocation touches only the entitlement funded by that order. Add feature tests. | Backend | 0.5 d | PAY13 | Dec 11 |
| PAY18a | Final contract and guide | Merge the planned YAML into `openapi/openapi.yaml`, extend `OpenApiTest`, and write `docs/Guide/payments.md` covering the journey, statuses, review reasons, polling cadence, the "do not pay again" message, and error codes. Update the README with the SePay and tunnel setup. | Backend | 0.25 d | PAY16 | Dec 11 |

**Exit criteria**

- OpenAPI matches the running endpoints, as `OpenApiTest` confirms.
- Support can take any under-review case to a recorded outcome using only the documented commands.

### Day 6 — Live Rehearsal and Release Candidate (Sat 2026-12-12)

**Milestone M6: Payments release candidate — 2026-12-12**

| ID | Task | Description | Owner | Effort | Depends on | Deadline |
| --- | --- | --- | --- | --- | --- | --- |
| PAY18 | Live transfer rehearsal | Through the tunnel, pay the rehearsal package (small VND amount) with the BIDV app and MoMo. Then try a wrong amount, a missing reference, and a late payment, and record each outcome and the real BIDV `content` format. | Project owner + Backend | 0.5 d | M5 | Dec 12 |
| PAY19 | Security and quality audit | Check webhook auth, the absence of secrets in git or logs, authorization on every order route, rate limits, and the absence of storage paths. Run `migrate:fresh --seed`, `pint`, `phpstan`, and the full test suite. | Reviewer + Backend | 0.25 d | M5 | Dec 12 |
| PAY20 | Android smoke test | Exercise book purchase, VIP purchase and renewal, library, history, cancel, and app restart mid-payment against the RC. | Android + Backend | 0.25 d | PAY18 | Dec 12 |
| PAY21 | Sign-off | Record known limitations, D1–D8 status, the go-live switch owner, and a rollback (checkout off; webhook keeps recording). | Project owner | 0.1 d | PAY19, PAY20 | Dec 12 |

**Exit criteria**

- At least one real transfer through the BIDV VA becomes `paid` with its entitlement, with no manual step.
- No open critical or high finding remains.
- Checkout stays off in production until D1, D4, and D6 are signed.

## 8. Dependency Graph

```text
Day 0 decisions + SePay/VA setup (P01–P05)
 │
PAY01 Contract draft ──────────────────────────────> PAY04 Android checkout UI ─┐
PAY02 Config ─> PAY03 Payment schema                                             │
                 ├─> PAY05 Tier + VIP expiry ─> PAY06 Access rule ─> PAY08 Catalog fields
                 │                         └──> PAY07 Quote ─> PAY09 Orders ─> PAY10 VietQR
                 │                                                   └──> PAY11 Read/cancel
                 └─> PAY12 Webhook ─> PAY13 Match + fulfil ─> PAY14 Expiry + matrix ─> PAY15 Review
                                              ├─> PAY16 Library/membership ─> PAY18a OpenAPI/guide
                                              └─> PAY17 Support commands
M5 ─> PAY18 Live rehearsal ─> PAY20 Android smoke ─┐
M5 ─> PAY19 Security/quality audit ────────────────┴─> PAY21 Sign-off (M6)
```

The critical path is PAY03 schema → PAY05 tier model → PAY07 quote → PAY09 orders → PAY13 fulfilment → PAY18 live rehearsal. PAY12 can start on Day 3 if Day 2 finishes early.

## 9. Milestone Timeline

| Day | Date | Focus | Deliverable |
| --- | --- | --- | --- |
| 0 | Dec 5–6 | Decisions and SePay setup | VA linked, webhook key issued, defaults accepted for build |
| 1 | Mon Dec 7 | Contract and schema | Draft OpenAPI to Android; payment tables migrate |
| 2 | Tue Dec 8 | Access and pricing | Unified access rule, VIP expiry, quotes, catalog price fields |
| 3 | Wed Dec 9 | Checkout | Orders, VietQR instructions, history, cancel |
| 4 | Thu Dec 10 | Confirmation | Webhook, matching, exactly-once fulfilment, exception matrix |
| 5 | Fri Dec 11 | Completion | Library, membership, support commands, final OpenAPI and guide |
| 6 | Sat Dec 12 | Release candidate | Live transfer rehearsal, audit, Android smoke test, sign-off |

## 10. Verification Strategy

### Automated checks on every change

- `vendor/bin/pint --dirty`, `phpstan`, and the narrowest relevant feature tests against PostgreSQL. Run the full suite at each milestone.
- Unit tests for the discount rounding, the reference generator and parser, and the VietQR payload with CRC.
- Migration tests proving that PostgreSQL itself rejects duplicate evidence, a duplicate live ownership, a duplicate VIP period per order, and inconsistent order amounts.

### Requirement traceability

| Requirement | Covered by |
| --- | --- |
| §2 Purchase unlocks Ebook and Audiobook, permanent, survives VIP expiry and tier change, no double charge | PAY06, PAY09 (`BOOK_ALREADY_OWNED`), PAY13, `VipContentAccessTest` |
| §2 Access applies to delivery, not only labels | PAY06 across all five media endpoints |
| §3 Server price, 10% VIP discount, whole VND, quote frozen on order | PAY07, PAY09, rounding unit tests, a price-change-after-order test |
| §4 Activation on confirmation, renewal extends, once per payment | PAY13, PAY14 VIP renewal tests |
| §5 Journey, QR, copyable details, recovery after relogin, client claim is not proof | PAY09–PAY11, PAY18, PAY20; no client endpoint can mark an order paid |
| §6 Exception table (every row) | PAY14 `PaymentWebhookTest`, PAY18 live checks |
| §6 Auditable support and refunds, no history deletion | PAY17 tests asserting row counts never decrease |
| §7 History, refund pending vs completed | PAY11, PAY16, PAY17 |

### Required endpoint test matrix

Each payment endpoint covers success, missing or revoked token, validation failure, another reader's resource (404), the kill switch where relevant, the stable error code and status, and the envelope. The webhook additionally covers a missing or wrong API key, a malformed payload, an outgoing transfer, a replay, and a recipient mismatch.

## 11. Cut Line If the Week Slips

Cut from the top. Items below the line are never cut.

1. `payments:sync-sepay` backfill (Should Have; the daily SePay dashboard check replaces it).
2. The `payments` log channel (use the default channel with `request_id` context).
3. Projected `starts_at`/`expires_at` in `GET /payments/vip-packages` (Android shows the duration; the quote still returns the dates).
4. `payments:refund-complete` (record a completion through `payments:resolve --note` until added).

**Never cut:** webhook authentication, evidence storage, database uniqueness, atomic confirm-and-fulfil, the exception-matrix tests, the unified access rule, owner-only order access, and the kill switch.

## 12. Risks and Mitigations

| Risk | Impact | Mitigation / trigger |
| --- | --- | --- |
| BIDV personal VA or webhook not ready on Day 0 | No live confirmation; RC slips | Build and test against recorded payloads. Escalate to SePay support on Day 1 if P01 is not done. Day 6 depends only on P01–P04. |
| Bank app alters the transfer content (strips, truncates, adds prefixes) | Payments land unmatched | Short alphanumeric reference with a fixed prefix, tolerant regex, SePay payment-code hint, a real BIDV/MoMo content sample captured on Day 6, and an unmatched transfer always goes to review instead of being lost. |
| Missed webhooks (downtime beyond SePay's 8 attempts over about 33 minutes) | Paid order stays pending | Matching uses bank time, so late processing still honours the quote. `payments:review` plus a daily dashboard check. The `sync-sepay` backfill if time allows. |
| Concurrent webhooks or double taps | Duplicate ownership or VIP extension | Database unique constraints, `lockForUpdate` on the order and user, and `insertOrIgnore`, tested with replay and duplicate-order cases. |
| Forged webhook | Free content granted | API key compared with `hash_equals` and stored only in `.env`, recipient check, and amount and reference must match a server-created order. |
| Dropping `users.membership` breaks existing clients or tests | Regression in auth and VIP paths | API `membership` stays derived. Seeders and tests are updated in the same change (PAY05). The full suite runs at M2. |
| Undecided prices and refund terms | Cannot sell | Kill switch off by default. All terms are config or seed data. The D-table has owners and deadlines. |
| A single developer for 6.0 d of planned work with no slack | Missed RC | Contract on Day 1 so Android works in parallel, the reviewer from Day 4, and the §11 cut line. |
| Webhook URL needs public HTTPS while the dev server is local | Cannot rehearse | Tunnel decided in P04 and documented in the README. |
| Personal-account usage limits or tax/compliance of a personal VA | Business or legal exposure | Owner decision outside this plan; recorded in PAY21 known limitations. |

## 13. Definition of Done

A task is done only when:

- It follows `coding_conventions.md`, the existing Action/Resource/Exception patterns, and introduces no payment SDK or unrelated abstraction.
- Money values are integers in VND, computed only on the server, and frozen on the order.
- Every money-changing write is in a transaction with the required locks, and its uniqueness is enforced by PostgreSQL.
- Happy-path and negative-path feature tests pass against PostgreSQL.
- OpenAPI and `docs/Guide/payments.md` are updated in the same change.
- No secret, API key, raw token, or private storage path appears in git, responses, or logs.
- `pint`, `phpstan`, and the relevant tests pass.

The MVP is done when every exit criterion through M6 has evidence, every requirement §6 row has a test, a real transfer has completed end to end, and the project owner has recorded the go-live decision for the kill switch.

## 14. Change Control

- The 2026-12-05 Payment and Content Access Requirements and this plan are the scope baseline for the week.
- New payment methods, wallets, promotions, auto-renewal, or the gift book need written impact analysis and a follow-up plan.
- Changes to prices, durations, the window, or the discount rate are configuration changes and do not alter existing orders.
- Breaking changes to existing catalog, auth, or media responses are not allowed. New fields are additive and documented.
- Schedule recovery uses §11 only. Security, idempotency, and test work are never silently removed.
