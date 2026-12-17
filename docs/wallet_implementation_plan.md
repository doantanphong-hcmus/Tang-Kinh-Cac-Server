# Project Plan: Wallet Balance (Top-up, then Buy from Balance)

- Plan status: Approved by the project owner on 2026-12-17
- Plan date: 2026-12-17
- Supersedes: the "pay each order by bank transfer" checkout in `docs/payment_implementation_plan.md` §6.3–6.5 (books and VIP only)
- After approval, WAL00 saves this plan as `docs/wallet_implementation_plan.md`

## Context

Today each book or VIP package is paid for with its own bank transfer, which readers find strange. The owner wants an in-app balance instead:

- A reader tops up with a fixed amount. The app shows a ready-made VietQR code with that amount, and the balance goes up by itself when SePay reports the transfer.
- Books and VIP packages are bought **only** from that balance, instantly, inside one database transaction.
- Money that reaches the balance never goes back to a bank. Refunds of a purchase go back to the balance.

Owner decisions (2026-12-17):

- **Fixed top-up amounts only.**
- **The QR code carries the amount**, so the reader cannot change it.
- **No bank refunds of top-ups.**

The dev database has no payment orders, so no old data has to be moved.

## 1. Design in one picture

```text
TOP-UP (bank → balance)                         PURCHASE (balance → book/VIP)
POST /payments/top-ups {amount_vnd}             POST /payments/purchases {product_type, book_id|package_code, request_id}
 → payment_orders row, product_type=top_up       → one DB transaction, user row locked:
   status=pending, reference TKCxxxxxxxx            quote (QuotePurchase, VIP 10% book discount as today)
 → VietQR with amount + reference                   balance >= amount, else 402 INSUFFICIENT_BALANCE
SePay webhook → ProcessIncomingTransfer             payment_orders row, status=paid at once
 (unchanged rules) → FulfilPaymentOrder             FulfilPaymentOrder (ownership / VIP period, unchanged)
   new top_up branch: lock user,                    wallet_entries −amount, users.balance_vnd −amount
   wallet_entries +amount, balance_vnd +amount    all commit together or nothing does
```

One order table stays the single history of everything a reader did with money. Every balance change is one row in an append-only ledger, written in the same transaction as `users.balance_vnd`.

## 2. Schema (one new migration)

**`users.balance_vnd`**

- `bigint NOT NULL DEFAULT 0`.
- `CHECK (balance_vnd >= 0)`. This is the last line of defence: even a bug cannot overspend.

**`payment_orders`**

- `product_type` adds `top_up`. The enum CHECK is dropped and recreated.
- `payment_orders_terms_check` gains a branch: `top_up` ⇒ `book_id`, `vip_package_code` and `vip_duration_days` are NULL, and `discount_vnd = 0`.
- New `purchase_request_id uuid NULL` with `UNIQUE (user_id, purchase_request_id)`. This is the idempotency key for purchases (§4).

**New `wallet_entries`** (append-only, `restrictOnDelete` like every money table)

| Column | Notes |
| --- | --- |
| `user_id` | FK users |
| `type` | `top_up` \| `purchase` \| `refund` |
| `amount_vnd` | bigint, signed: + credit, − debit |
| `balance_after_vnd` | bigint, `CHECK >= 0` |
| `order_id` | FK payment_orders, NOT NULL |
| `refund_id` | FK payment_refunds, NULL |
| `created_at` | timestampTz |

CHECKs:

- `top_up` ⇒ amount > 0 and refund_id NULL
- `purchase` ⇒ amount < 0 and refund_id NULL
- `refund` ⇒ amount > 0 and refund_id NOT NULL

Unique indexes:

- `(order_id) WHERE type IN ('top_up','purchase')`: one credit per top-up and one debit per purchase, even if a webhook or a resolve runs twice.
- `UNIQUE (refund_id)`.

The invariant `users.balance_vnd = SUM(wallet_entries.amount_vnd) = latest balance_after_vnd` is asserted in tests.

## 3. Top-up (reuses the existing bank flow)

- **Config:** `config/payments.php` gains `top_up_amounts`: `[50000, 100000, 200000, 500000, 1000000]`.
  - `shortcut: amounts live in config, move to a table if marketing needs to change them without a deploy.`
- **Request:** `TopUpRequest` accepts `amount_vnd` with `Rule::in(config('payments.top_up_amounts'))`.
- **`CreatePaymentOrder`** gains a `top_up` path. Everything else is reused as it is:
  - user row lock;
  - reuse of an identical live pending top-up (same amount) on a double tap;
  - the `max_pending_orders` cap;
  - the reference generator;
  - the `window_minutes` expiry;
  - the `checkout_enabled` flag, which now gates top-ups only, so a reader can always spend a balance they already have.
- **Webhook and `ProcessIncomingTransfer` are not changed.** The matching rules stay as they are:
  - exact amount and a transfer inside the window → `paid`, and the balance is credited;
  - wrong amount, late, ambiguous or a second transfer → `under_review`, same as today. The QR locks the amount in most bank apps, so these should be rare.
- **`FulfilPaymentOrder`** gains a `top_up` branch: lock the user, add the amount to `balance_vnd`, insert a `top_up` entry. Locks are still taken transaction → order → user.
- **`payments:resolve --fulfil`** therefore credits a reviewed top-up with no extra code. It credits the order amount; support handles any difference outside the app.

## 4. Purchase from balance

- **New action `PurchaseWithBalance`**, in one `DB::transaction`:
  1. Lock the user row. This serialises a reader's purchases, top-up credits and refunds.
  2. If `purchase_request_id` already exists for this user, return that order (200). If the stored order is for a different product, return `409 PURCHASE_REQUEST_REUSED`. This protects a mobile retry after a timeout from charging twice.
  3. `QuotePurchase::forBook` or `forVipPackage`, reused unchanged: price, VIP discount, already-owned check and VIP stacking preview.
  4. `balance_vnd < amount` → `PurchaseRejected::insufficientBalance()` → `402 INSUFFICIENT_BALANCE`.
  5. Insert the order with `status=paid`, `paid_at=now`, `expires_at=now` and a reference from the existing generator, which support can quote.
  6. `FulfilPaymentOrder::handle()` grants the book or the VIP period, unchanged. If it returns false (already owned, a race the index caught), throw `bookAlreadyOwned`, and the whole transaction rolls back, debit included.
  7. Debit: `balance_vnd -= amount` and a `purchase` entry.
- **Removed:** `POST /payments/orders` (`PaymentOrderController::store`). Book and VIP can no longer be paid by direct bank transfer.

## 5. Refunds (purchase → balance only)

`payments:refund {reference}` is reworked:

- **Allowed** only on a paid `book` or `vip_package` order. `--amount` can be at most the amount paid minus earlier refunds. It writes `payment_refunds` with `status=completed` at once, then a `refund` wallet entry and a balance credit under the user lock. `--revoke-access` works as today.
- **Refused** on a `top_up` order: "Top-ups are not refundable."
- `payments:refund-complete` is deleted (no bank refunds remain), along with its tests.

## 6. API (all Sanctum, under `/api/v1`)

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/me/wallet` | `{balance_vnd, top_up_amounts_vnd: [...], top_up_enabled}` |
| GET | `/me/wallet/entries` | paginated ledger, newest first: type, signed amount, balance_after, order reference, product name, created_at |
| POST | `/payments/top-ups` | `{amount_vnd}` → `PaymentOrderResource` with QR `instructions`. 201 new, 200 reused. `throttle:10,1,payment-orders` |
| POST | `/payments/purchases` | `{product_type, book_id \| package_code, request_id (uuid)}` → `PaymentOrderResource` (status paid, fulfilment set). 201 new, 200 replay. Same throttle |
| GET | `/payments/orders`, `/payments/orders/{reference}`, POST `/cancel` | unchanged. Cancel only ever applies to pending top-ups |
| GET | `/payments/quote`, `/payments/vip-packages` | unchanged |

**`PaymentOrderResource`:**

- `product.type` may be `top_up`.
- `fulfilment` gains `type: wallet_credit` for a paid top-up, with `acquired_at` = the entry time.

**New error codes:** `INSUFFICIENT_BALANCE` (402) and `PURCHASE_REQUEST_REUSED` (409).

## 7. Tasks

| ID | Task | Files (representative) |
| --- | --- | --- |
| WAL00 | Save this plan | `docs/wallet_implementation_plan.md` |
| WAL01 | Migration, `WalletEntry` model and factory, `User::balance_vnd` cast, migration tests for every CHECK and unique index | `database/migrations/…_add_wallet.php`, `app/Models/WalletEntry.php`, `tests/Feature/Database/PaymentMigrationTest.php` |
| WAL02 | Top-up: config amounts, `TopUpRequest`, `CreatePaymentOrder` top_up path, `FulfilPaymentOrder` top_up branch, route | `app/Actions/Payments/*`, `PaymentOrderController` |
| WAL03 | `PurchaseWithBalance`, `PurchaseRequest`, new `PurchaseRejected` constructors, remove `store` and its route | `app/Actions/Payments/PurchaseWithBalance.php`, `app/Exceptions/PurchaseRejected.php`, `routes/api.php` |
| WAL04 | `/me/wallet`, `/me/wallet/entries`, `WalletEntryResource` and collection | `ReaderEntitlementController` or a new `WalletController` |
| WAL05 | Refund command rework, delete `refund-complete` | `routes/console.php` |
| WAL06 | Tests (§8). Rewrite the `POST /payments/orders` tests into top-up and purchase tests | `tests/Feature/Payments/*` |
| WAL07 | Demo seed: vipmember gets one paid 500,000 top-up through `FulfilPaymentOrder`, so the app shows a balance on localhost, where SePay cannot reach. Same local/testing + hash guard as the other demo seeders | `database/seeders/WalletSeeder.php`, `DatabaseSeeder` |
| WAL08 | Docs: OpenAPI paths and schemas, `docs/Guide/payments.md` (journey, endpoints, errors, how to simulate a top-up webhook locally with curl) | `openapi/openapi.yaml`, `docs/Guide/payments.md` |

**Note on `openapi/openapi.yaml`:** it has one uncommitted line of the owner's. `OpenApiTest` requires every route to be documented, so WAL08 must edit this file. The owner's line stays untouched, and nothing is committed unless asked.

## 8. Tests that must pass

1. Top-up with an allowed amount gives 201, pending, a QR with that amount. A second identical request gives 200 with the same order. An amount not in the list gives 422.
2. Webhook with the exact amount on a top-up: the order is paid, the balance goes up once, and one `top_up` entry is written. Replaying the same webhook changes nothing.
3. Webhook with a wrong amount, late, or a second transfer on a top-up: `under_review`, and the balance is unchanged. `payments:resolve --fulfil` then credits it exactly once.
4. Buying a book with enough balance: 201, ownership, a debit entry, and the balance drops by the discounted price for a VIP reader.
5. Buying with too little balance: 402. No order, entry or ownership is written, and the balance is unchanged.
6. Buying a book already owned: 409, nothing debited.
7. VIP purchase stacks on the current expiry (existing rule) and debits once.
8. The same `request_id` twice gives one order, one debit, and 200 the second time. The same `request_id` for another product gives 409.
9. `POST /payments/orders` no longer exists (405/404).
10. Refunding a purchase credits the balance and writes a `refund` entry. A refund over the paid amount is refused. A refund on a top-up is refused. `--revoke-access` still revokes.
11. The DB CHECKs reject a negative `balance_vnd`, a positive `purchase` entry, a `refund` with no refund_id, and a second `top_up` entry for the same order.
12. After every scenario above: `balance_vnd == SUM(entries) == latest balance_after_vnd`.
13. `/me/wallet` shows only the caller's balance. `/me/wallet/entries` never shows another reader's rows.

## 9. Risks

| Risk | Mitigation |
| --- | --- |
| Two purchases at once overspend | User row lock plus `CHECK balance_vnd >= 0`. The second purchase sees the new balance or the DB refuses |
| Mobile retry charges twice | `request_id` idempotency key with a unique index |
| A webhook or resolve credits twice | Existing transaction lock and `match_status` guard, plus the unique `(order_id)` entry index |
| Reader edits the amount in the bank app anyway | Order goes to `under_review` (rule unchanged); support resolves |
| Breaking client change | `POST /payments/orders` is removed. The Android app must switch to top-ups and purchases (guide and OpenAPI updated) |
| Ledger and column drift | Both are written only in the same transaction. Test 12 checks the invariant |

## 10. Not in this plan

- User withdrawals or bank refunds of top-ups (owner: never).
- Admin balance adjustments.
- Promo bonuses on top-up.
- Changing VIP/book prices.
- Push notification when a top-up lands; the client polls the order or `/me/wallet`.

## Verification

1. `php artisan test --compact tests/Feature/Payments tests/Feature/Database tests/Feature/Contract`, then the full suite, `vendor/bin/pint --dirty --format agent`, `composer analyse` and `vendor/bin/yaml-lint openapi/openapi.yaml`.
2. Local end to end:
   - Run `php artisan migrate`, then seed WAL07 and log in as vipmember. `GET /me/wallet` shows 500,000.
   - Buy `dai-viet-su-ky-toan-thu` and check that the balance drops by 44,100.
   - `POST /payments/top-ups {amount_vnd: 100000}`, then curl the local SePay webhook with that reference. The balance rises by 100,000.
