# Payments

Readers pay through an in-app balance. They top up the balance by bank transfer, then buy single books or VIP packages from it instantly. Books and VIP packages can no longer be paid by bank transfer directly.

All payment endpoints require a bearer token and use the base path `/api/v1`. All money values are whole VND integers computed by the server: the app only says what to buy or which top-up amount to use, never what something costs.

Money in the balance is never paid back to a bank. A refunded purchase goes back to the balance.

## Top-up journey

1. **Show the balance.** `GET /me/wallet` returns `balance_vnd`, the fixed amounts in `top_up_amounts_vnd`, and `top_up_enabled`. Hide the top-up button while `top_up_enabled` is `false`.
2. **Create the top-up.** `POST /payments/top-ups` with `{"amount_vnd": 100000}`. Only the listed amounts are accepted. Repeating the same amount while an unpaid top-up exists returns that order (`200`) instead of creating a new one.
3. **Show the payment screen.** Render `instructions.qr_payload` as a QR image exactly as returned: it carries the amount and the transfer content, so the reader does not type either. Show `account_number`, `account_name`, `amount_vnd`, and `transfer_content` with copy buttons, plus a countdown to `instructions.expires_at`.
4. **Wait for confirmation.** Poll `GET /payments/orders/{reference}` every 3–5 seconds while `status` is `pending`, and again whenever the app returns to the foreground. Stop polling at any other status.
5. **Done.** When `status` becomes `paid`, `fulfilment.type` is `wallet_credit` and the balance has gone up by `amount_vnd`. Refresh `GET /me/wallet`.

Never mark a top-up paid in the app, even if the reader says the transfer succeeded. Only the server's order status is proof of payment.

## Purchase journey

1. **Show the price.** Every book in the catalog carries `price_vnd`, `vip_price_vnd`, `is_purchasable`, `is_owned`, `can_access`, and `access_reason`. Call `GET /payments/vip-packages` for VIP packages, or `GET /payments/quote` for the exact price of one product.
2. **Buy.** `POST /payments/purchases` with `{"product_type": "book", "book_id": 12, "request_id": "<uuid>"}` or `{"product_type": "vip_package", "package_code": "vip_1m", "request_id": "<uuid>"}`.
   - Generate `request_id` once per tap of the buy button. If the request times out, retry with the **same** `request_id`: the server returns the first purchase (`200`) and charges nothing more.
   - Use a new `request_id` for every new purchase. Reusing one for a different product or promo code returns `409 PURCHASE_REQUEST_REUSED`.
3. **Open the content.** The response is already `paid` and `fulfilment` shows what was granted. Refresh the book, `GET /me/membership`, and `GET /me/wallet`.
4. **Too little balance.** `402 INSUFFICIENT_BALANCE` means nothing was charged. Send the reader to the top-up screen.

## Promo codes

A reader can enter one promo code when buying a book. Codes do not apply to VIP packages or top-ups, and each reader can use a code once.

1. **Check the code.** Call `GET /payments/quote?product_type=book&book_id=12&promo_code=DOCGIAMOI` when the reader taps "Apply". Case and surrounding spaces do not matter. Checking a code does not use it.
2. **Buy.** Send the same `promo_code` in `POST /payments/purchases`. The server checks the code and computes the price again. If the code no longer works, the purchase fails with one of the `PROMO_CODE_*` errors and nothing is charged; it is never sold at full price instead. Ask the reader before buying again without the code, with a new `request_id`.

Retrying with the same `request_id`, product, and code returns the first purchase (`200`), even if the code has since expired or run out.

The VIP discount comes off first, then the code applies to what is left. Each step is rounded down to a whole VND:

```json
{
  "list_price_vnd": 49000,
  "discount_vnd": 11515,
  "discount_reason": "vip_member",
  "discounts": [
    { "type": "vip_member", "code": null, "percent": 10, "amount_vnd": 4900 },
    { "type": "promo_code", "code": "DOCGIAMOI", "percent": 15, "amount_vnd": 6615 }
  ],
  "amount_vnd": 37485
}
```

- `discounts` lists every discount in the order applied, or `[]`. `discount_vnd` is their total. Quotes and orders both have these two fields.
- `discount_reason` covers only the VIP discount and appears only in quotes. Use `discounts` for display.
- An order keeps the discounts it was bought with, even if the code is changed or switched off later.
- A refund returns at most what was paid, and does not give the use of the code back.
- A "new buyers only" code is for readers with no paid book order. A refunded book still counts as bought.

## Order statuses

Purchases are `paid` as soon as they are created. The other statuses apply only to top-ups.

| `status` | Meaning | What the app shows |
| --- | --- | --- |
| `pending` | Waiting for the top-up transfer. | Payment screen with QR and countdown. |
| `paid` | Confirmed: the balance was credited, or the purchase granted access. | Success. |
| `expired` | The payment window ended without a matching transfer. | "Top-up expired", with a button to try again. |
| `cancelled` | The reader cancelled it. | "Top-up cancelled". |
| `under_review` | Money arrived but needs a support decision. | `support.message` and `support.contact`. No new payment. |

`instructions` is present only while a top-up is `pending` and its window is still open. Hide the payment details whenever it is `null`.

A transfer made inside the window is honoured even if the bank notifies the server a little later, so an `expired` top-up can still become `paid`. Keep polling a few more minutes after expiry if the reader says they just paid.

### Review reasons

When `status` is `under_review`, `review_reason` says why:

| `review_reason` | Cause |
| --- | --- |
| `amount_mismatch` | The amount transferred differs from `amount_vnd`. |
| `late` | The bank time of the transfer is after `expires_at`. |
| `order_closed` | The top-up was cancelled before the money arrived. |

Support then credits the balance (the order becomes `paid`) or settles the money outside the app.

### Refunds

`refund_status` is independent of `status`. Only purchases can be refunded, and the money goes back to the balance at once:

| `refund_status` | Meaning |
| --- | --- |
| `none` | No refund. |
| `completed` | Support returned the purchase (or part of it) to the balance. |

A refund removes access only when support chooses to. Revoked access shows as `fulfilment.revoked_at`, and the book disappears from `GET /me/library`.

## "Do not pay again"

While a top-up is `pending` or `under_review`, `support.message` tells the reader not to transfer again and to contact support with the order reference. Always show it on those screens: a second transfer for the same top-up is not added to the balance automatically.

## Endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/me/wallet` | Balance, top-up amounts, and whether top-ups are on |
| `GET` | `/me/wallet/entries` | Every balance change, newest first |
| `POST` | `/payments/top-ups` | Create (or reuse) an unpaid top-up with its QR |
| `POST` | `/payments/purchases` | Buy a book or VIP package from the balance |
| `GET` | `/payments/vip-packages` | List VIP packages with the reader's price |
| `GET` | `/payments/quote` | Price one book or package for this reader |
| `GET` | `/payments/orders` | The reader's top-ups and purchases, newest first |
| `GET` | `/payments/orders/{reference}` | One order; use it for polling a top-up |
| `POST` | `/payments/orders/{reference}/cancel` | Cancel an unpaid top-up |
| `GET` | `/me/library` | Books the reader owns |
| `GET` | `/me/membership` | VIP status and every purchased period |

Lists accept `page` and `per_page` (1–50, default 20) and return the standard `meta` block. Another reader's order returns `404`, the same as a missing one. `POST /payments/top-ups`, `POST /payments/purchases`, and cancel share a limit of 10 requests per minute. `GET /payments/quote` is limited to 10 requests per minute only when it carries a `promo_code`.

### Wallet entries

```json
{
  "id": 2,
  "type": "purchase",
  "amount_vnd": -44100,
  "balance_after_vnd": 455900,
  "order": { "reference": "TKC3M8V1RZD", "product_type": "book", "product_name": "Đại Việt Sử Ký Toàn Thư" },
  "created_at": "2026-12-10T07:05:14Z"
}
```

`type` is `top_up`, `purchase`, or `refund`. `amount_vnd` is signed: positive adds to the balance, negative spends it.

### Fulfilment

```json
"fulfilment": {
  "type": "vip_period",
  "book_id": null,
  "acquired_at": "2026-12-10T07:05:14Z",
  "starts_at": "2026-12-20T03:00:00Z",
  "ends_at": "2027-01-19T03:00:00Z",
  "revoked_at": null
}
```

`type` is `book_ownership`, `vip_period`, or `wallet_credit` (a top-up). A bought book never expires and does not depend on VIP. A VIP package bought while VIP is still active starts when the current membership ends.

## Error codes

| Status | `code` | When |
| --- | --- | --- |
| `401` | `UNAUTHENTICATED` | Missing or invalid token. |
| `402` | `INSUFFICIENT_BALANCE` | The balance is lower than the price. Nothing was charged; top up first. |
| `404` | `NOT_FOUND` | The order does not exist or belongs to another reader. |
| `404` | `BOOK_NOT_FOUND` | The book does not exist or is not published. |
| `404` | `VIP_PACKAGE_NOT_FOUND` | Unknown package code. |
| `409` | `BOOK_ALREADY_OWNED` | The reader already owns the book. Nothing was charged. |
| `409` | `PURCHASE_REQUEST_REUSED` | This `request_id` was already used for a different product or promo code. |
| `409` | `ORDER_NOT_CANCELLABLE` | Only a `pending` top-up can be cancelled. |
| `422` | `VALIDATION_ERROR` | Invalid input (including a top-up amount not on the list); see `error.fields`. |
| `422` | `BOOK_NOT_PURCHASABLE` | The book is not for sale. |
| `422` | `PROMO_CODE_INVALID` | The code does not exist, is switched off, or has not started. |
| `422` | `PROMO_CODE_EXPIRED` | The code has ended. |
| `422` | `PROMO_CODE_NOT_APPLICABLE` | The code does not cover this book, or the product is a VIP package. |
| `422` | `PROMO_CODE_ALREADY_USED` | The reader has already used this code. Takes priority over `PROMO_CODE_NOT_ELIGIBLE`. |
| `422` | `PROMO_CODE_NOT_ELIGIBLE` | The code is only for readers who have never bought a book. |
| `422` | `PROMO_CODE_USED_UP` | The code has no uses left. |
| `429` | `TOO_MANY_PENDING_ORDERS` | Too many unpaid top-ups; pay or cancel one first. |
| `429` | `TOO_MANY_REQUESTS` | Rate limit reached; retry later. |
| `503` | `CHECKOUT_DISABLED` | Top-ups are switched off. Buying from an existing balance still works. |

See [API conventions and errors](conventions-and-errors.md) for the shared error envelope.

## Testing a top-up locally

SePay cannot reach `localhost`, so send its webhook yourself. Set `PAYMENTS_CHECKOUT_ENABLED=true`, `PAYMENTS_ACCOUNT_NUMBER`, and `SEPAY_WEBHOOK_API_KEY` in your own `.env`, create a top-up, then post a transfer with the order's `reference` and `amount_vnd`:

```bash
curl -X POST http://localhost:8000/api/v1/payments/sepay/webhook \
  -H "Authorization: Apikey $SEPAY_WEBHOOK_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"id": 900001, "gateway": "BIDV", "transactionDate": "2026-12-17 10:00:00",
       "accountNumber": "<PAYMENTS_ACCOUNT_NUMBER>", "subAccount": null,
       "content": "TKC7H2K9QXM chuyen tien", "transferType": "in",
       "transferAmount": 100000, "referenceCode": "FT-LOCAL-1"}'
```

`transactionDate` is Vietnam time and must fall inside the top-up's window. Use a new `id` for each test transfer: a repeated `id` is ignored. The demo seed already gives `vip@example.test` and `normal@example.test` a 500,000 VND balance each.

## Managing promo codes

Run these on the server. Times are Vietnam time.

```bash
php artisan promo:create TET2027 --percent=20 --starts="2027-02-01 00:00" --ends="2027-02-15 23:59" --books=1,2 --new-buyers --max-uses=100
php artisan promo:disable TET2027
php artisan promo:disable TET2027 --undo
```

Leave out `--books` to cover every book, `--new-buyers` to allow everyone, and `--max-uses` for no limit. A code is 3–32 letters without accents, digits, `-`, or `_`.

The demo seed (`php artisan db:seed --class=PromoCodeSeeder`) adds three codes:

| Code | Result |
| --- | --- |
| `DOCGIAMOI` | 15% off any book, only for readers who have never bought one |
| `HETHAN` | `PROMO_CODE_EXPIRED` |
| `HETLUOT` | `PROMO_CODE_USED_UP` |
