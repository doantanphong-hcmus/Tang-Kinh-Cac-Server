# Getting Started

## 1. Check service availability

The health endpoint is public and confirms that the API is available.

```http
GET /api/v1/health
```

```bash
curl --request GET \
  --url "https://api.example.com/api/v1/health" \
  --header "Accept: application/json"
```

Successful response:

```json
{
  "data": {
    "status": "ok"
  }
}
```

This endpoint reports application availability only. It does not expose infrastructure details.

## 2. Use JSON for API requests

Send these headers when calling JSON endpoints:

```http
Accept: application/json
Content-Type: application/json
```

Requests with malformed JSON return `400 BAD_REQUEST`. Validation failures return `422 VALIDATION_ERROR` with field-specific details when available.

## 3. Authenticate protected operations

Catalog and content-descriptor endpoints require a bearer token:

```http
Authorization: Bearer <access-token>
```

Obtain the token through `POST /auth/login`. See [Authentication](authentication.md).

## 4. Follow returned media URLs

EPUB downloads and audio streams use short-lived signed URLs. These URLs:

- Are absolute URLs.
- Are already authorized for one media resource.
- Must be used without changing their path or query parameters.
- Expire at the accompanying `expires_at` time.
- Should be treated as sensitive credentials.

When a signed URL expires or returns `403 INVALID_MEDIA_SIGNATURE`, request a new EPUB descriptor or audio track list.

## 5. Correlate failures

Every API response includes an `X-Request-ID` header. Error responses also include the same value in `error.request_id`.

Record this identifier when contacting support. Do not send passwords, bearer tokens, signed URLs, or media bytes with a support request.

## Recommended first integration

Implement and verify this minimal sequence:

1. `GET /health`
2. `POST /auth/login`
3. `GET /auth/me`
4. `GET /books`
5. `GET /books/{book}`
6. `GET /books/{book}/epub` or `GET /books/{book}/audio-tracks`
7. Download or stream from the returned signed URL.
8. `POST /auth/logout`

## Data types clients should preserve

| Value | Client expectation |
| --- | --- |
| Resource IDs | Signed 64-bit integers |
| `average_rating` | Decimal string with two fractional digits, such as `"4.90"` |
| Timestamps | ISO 8601 UTC strings |
| SHA-256 checksums | 64 lowercase hexadecimal characters |
| Nullable URLs | May be `null`; clients must not assume a URL is always present |
