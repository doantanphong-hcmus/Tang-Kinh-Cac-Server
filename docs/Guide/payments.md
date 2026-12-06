# Payments

Readers buy single books or VIP packages by bank transfer. The app shows a VietQR code and copyable bank details. The bank notifies the server through SePay, and the server alone decides whether an order is paid.

All payment endpoints require a bearer token and use the base path `/api/v1`. All money values are whole VND integers computed by the server: the app only says what to buy, never what it costs.

## Purchase journey

1. **Show the price.** Every book in the catalog carries `price_vnd`, `vip_price_vnd`, `is_purchasable`, `is_owned`, `can_access`, and `access_reason`. Call `GET /payments/vip-packages` for VIP packages, or `GET /payments/quote` for the exact price of one product.
2. **Create the order.** `POST /payments/orders` with `{"product_type": "book", "book_id": 12}` or `{"product_type": "vip_package", "package_code": "vip_1m"}`. Repeating the same request while an unpaid order exists returns that order instead of creating a new one.
3. **Show the payment screen.** Render `instructions.qr_payload` as a QR image exactly as returned. Show `account_number`, `account_name`, `amount_vnd`, and `transfer_content` with copy buttons, plus a countdown to `instructions.expires_at`.
4. **Wait for confirmation.** Poll `GET /payments/orders/{reference}` every 3–5 seconds while `status` is `pending`, and again whenever the app returns to the foreground. Stop polling at any other status.
5. **Open the content.** When `status` becomes `paid`, `fulfilment` shows what was granted. Refresh the book or `GET /me/membership`.

After a reinstall or a new login, `GET /payments/orders` lists the reader's orders, so an unfinished payment can be resumed.

Never mark an order paid in the app, even if the reader says the transfer succeeded. Only the server's order status is proof of payment.

## Order statuses

| `status` | Meaning | What the app shows |
| --- | --- | --- |
| `pending` | Waiting for the transfer. | Payment screen with QR and countdown. |
| `paid` | Money confirmed and access granted. | Success, then open the content. |
| `expired` | The payment window ended without a matching transfer. | "Order expired", with a button to buy again. |
| `cancelled` | The reader cancelled it. | "Order cancelled". |
| `under_review` | Money arrived but needs a support decision. | `support.message` and `support.contact`. No new payment. |

`instructions` is present only while the order is `pending` and its window is still open. Hide the payment details whenever it is `null`.

A transfer made inside the window is honoured even if the bank notifies the server a little later, so an `expired` order can still become `paid`. Keep polling a few more minutes after expiry if the reader says they just paid.

### Review reasons

When `status` is `under_review`, `review_reason` says why:

| `review_reason` | Cause |
| --- | --- |
| `amount_mismatch` | The amount transferred differs from `amount_vnd`. |
| `late` | The bank time of the transfer is after `expires_at`. |
| `already_owned` | The reader already owned the book when the money arrived. |
| `order_closed` | The order was cancelled before the money arrived. |

Support then either grants access (the order becomes `paid`) or refunds the money.

### Refunds

`refund_status` is independent of `status`:

| `refund_status` | Meaning |
| --- | --- |
| `none` | No refund. |
| `pending` | Support agreed to a refund and will send the money. |
| `completed` | The refund was sent. |

A refund removes access only when support chooses to. Revoked access shows as `fulfilment.revoked_at`, and the book disappears from `GET /me/library`.

## "Do not pay again"

While an order is `pending` or `under_review`, `support.message` tells the reader not to transfer again and to contact support with the order reference. Always show it on those screens: a second transfer for the same order is not added to the order and must be refunded by hand.

## Endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/payments/vip-packages` | List VIP packages with the reader's price |
| `GET` | `/payments/quote` | Price one book or package for this reader |
| `POST` | `/payments/orders` | Create (or reuse) an unpaid order |
| `GET` | `/payments/orders` | The reader's orders, newest first |
| `GET` | `/payments/orders/{reference}` | One order; use it for polling |
| `POST` | `/payments/orders/{reference}/cancel` | Cancel an unpaid order |
| `GET` | `/me/library` | Books the reader owns |
| `GET` | `/me/membership` | VIP status and every purchased period |

Lists accept `page` and `per_page` (1–50, default 20) and return the standard `meta` block. Another reader's order returns `404`, the same as a missing one.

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

A bought book never expires and does not depend on VIP. A VIP package bought while VIP is still active starts when the current membership ends.

## Error codes

| Status | `code` | When |
| --- | --- | --- |
| `401` | `UNAUTHENTICATED` | Missing or invalid token. |
| `404` | `NOT_FOUND` | The order does not exist or belongs to another reader. |
| `404` | `BOOK_NOT_FOUND` | The book does not exist or is not published. |
| `404` | `VIP_PACKAGE_NOT_FOUND` | Unknown package code. |
| `409` | `BOOK_ALREADY_OWNED` | The reader already owns the book. |
| `409` | `ORDER_NOT_CANCELLABLE` | Only a `pending` order can be cancelled. |
| `422` | `VALIDATION_ERROR` | Invalid input; see `error.fields`. |
| `422` | `BOOK_NOT_PURCHASABLE` | The book is not for sale. |
| `429` | `TOO_MANY_PENDING_ORDERS` | Too many unpaid orders; pay or cancel one first. |
| `429` | `TOO_MANY_REQUESTS` | Rate limit reached; retry later. |
| `503` | `CHECKOUT_DISABLED` | Purchasing is switched off; show a friendly message and keep the rest of the app usable. |

See [API conventions and errors](conventions-and-errors.md) for the shared error envelope.
