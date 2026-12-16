# API Conventions and Errors

## Versioning

All endpoints in this guide use `/api/v1`. Clients should keep the version segment in configuration and must not remove it when resolving paths.

A future breaking contract change will use a new API version. Clients should tolerate new optional response fields within the current version.

## JSON field names

Request and response fields use `snake_case`.

Unknown response fields should be ignored unless the client has a strict business reason to reject them. Missing required fields should be treated as a contract or transport error.

## Success envelopes

Single resource:

```json
{
  "data": {
    "id": 1
  }
}
```

Collection:

```json
{
  "data": [],
  "meta": {
    "current_page": 1,
    "per_page": 20,
    "total": 0,
    "last_page": 1
  }
}
```

Successful operations returning `204 No Content` have no response body.

## Error envelope

```json
{
  "error": {
    "code": "VALIDATION_ERROR",
    "message": "The request contains invalid fields.",
    "fields": {
      "email": [
        "The email field must be a valid email address."
      ]
    },
    "request_id": "01JD0EXAMPLE00000000000000"
  }
}
```

| Field | Meaning |
| --- | --- |
| `code` | Stable machine-readable value for client branching |
| `message` | Safe English description; clients may replace it with localized copy |
| `fields` | Optional map of invalid fields to one or more messages |
| `request_id` | Identifier used to correlate the response with support and service logs |

Branch on `error.code`, not on the English message.

## Common status codes

| HTTP status | Typical meaning |
| --- | --- |
| `200` | Successful request |
| `201` | Resource created |
| `204` | Successful request with no response body |
| `400` | Malformed request, including malformed JSON |
| `401` | Missing, invalid, or revoked bearer token; or invalid login credentials |
| `403` | Access denied or signed media URL invalid/expired |
| `404` | Resource missing or not visible |
| `409` | Registration identity conflict, or a request that conflicts with the resource's current state |
| `416` | Invalid or unsatisfiable audio byte range |
| `422` | Request fields or query parameters failed validation |
| `429` | Rate limit exceeded |
| `500` | Unexpected service failure |
| `502` | An upstream provider returned an unusable answer |
| `503` | Service temporarily unavailable |
| `504` | An upstream provider took too long |

## Error codes clients should handle

| Code | Recommended client behavior |
| --- | --- |
| `BAD_REQUEST` | Correct request serialization before retrying |
| `VALIDATION_ERROR` | Display or map `fields`; let the user correct input |
| `INVALID_CREDENTIALS` | Ask the user to check credentials without revealing which field was wrong |
| `UNAUTHENTICATED` | Clear invalid local authentication state and start login when appropriate |
| `EMAIL_ALREADY_USED` | Ask the user to use another email or sign in |
| `USERNAME_ALREADY_USED` | Ask the user to choose another username |
| `BOOK_NOT_FOUND` | Remove or hide stale book details |
| `NOT_FOUND` | Treat the requested resource as unavailable |
| `FORBIDDEN` | Hide the action; the current user cannot change this resource |
| `CONFLICT` | Refresh the resource state before offering the action again |
| `CONTENT_ACCESS_DENIED` | Do not retry until the user's access state or service offering changes |
| `EPUB_NOT_FOUND` | Hide or disable EPUB download for the book |
| `AUDIOBOOK_NOT_FOUND` | Hide or disable audiobook playback for the book |
| `INVALID_MEDIA_SIGNATURE` | Request a fresh descriptor, track list, or user data, then retry with the new URL |
| `RANGE_NOT_SATISFIABLE` | Correct the requested range; treat start-at-file-size as end of input |
| `ISBN_INVALID` | Ask the reader to rescan or correct the ISBN; see [ISBN lookup](isbn-lookup.md) |
| `ISBN_LOOKUP_INVALID_RESPONSE` | Show "try again later"; offer a manual retry, never an automatic one |
| `ISBN_LOOKUP_UNAVAILABLE` | Show "try again later"; offer a manual retry, never an automatic one |
| `ISBN_LOOKUP_TIMEOUT` | Show "try again later"; offer a manual retry, never an automatic one |
| `TOO_MANY_REQUESTS` | Stop immediate retries and honor `Retry-After` when present |
| `INTERNAL_SERVER_ERROR` | Retry only with backoff and retain `request_id` for support |
| `SERVICE_UNAVAILABLE` | Retry later with exponential backoff |

## Request identifiers

Every response includes:

```http
X-Request-ID: <request-id>
```

For errors, this value matches `error.request_id`. Include the request ID, request time, endpoint, and HTTP status when reporting an issue. Never send credentials or full sensitive payloads.

## Retry guidance

Safe automatic retries are limited to transient failures such as `429`, `500`, and `503`, and only when the operation can be repeated safely. Use exponential backoff with jitter and a finite retry limit.

Do not automatically retry:

- Validation errors.
- Invalid credentials.
- Access-denied responses.
- Missing resources.
- A media request using the same expired or invalid signed URL.
- An ISBN lookup, even after `503`: each attempt is slow and counts toward the reader's 5-per-minute limit.

## Security rules for client applications

- Use HTTPS outside approved local development environments.
- Store bearer tokens in secure platform storage.
- Treat signed media URLs as temporary credentials.
- Never log passwords, tokens, signatures, or media content.
- Do not construct storage paths or media URLs.
- Do not expose downloaded content through shared/public storage unless your agreement explicitly permits it.
- Verify EPUB and offline audio byte counts and checksums before accepting downloaded files.
