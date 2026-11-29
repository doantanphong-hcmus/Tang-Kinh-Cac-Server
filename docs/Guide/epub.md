# EPUB Delivery

EPUB delivery uses a two-step flow:

1. Request an authorized EPUB descriptor with a bearer token.
2. Download the file from the short-lived signed URL in the descriptor.

## Request an EPUB descriptor

```http
GET /api/v1/books/{book}/epub
Authorization: Bearer <access-token>
```

`{book}` may be a numeric ID or a unique slug.

```bash
curl --request GET \
  --url "https://api.example.com/api/v1/books/truyen-kieu/epub" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer <access-token>"
```

Successful response:

```json
{
  "data": {
    "file_id": 10,
    "book_id": 1,
    "version": 2,
    "mime_type": "application/epub+zip",
    "size": 2457600,
    "checksum_sha256": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
    "download_url": "https://api.example.com/api/v1/media/10/download?expires=1794744300&signature=example",
    "expires_at": "2026-11-15T12:05:00Z"
  }
}
```

## Download the EPUB

Call `download_url` exactly as returned. Do not rebuild the URL, change its query parameters, or replace its host.

```bash
curl --request GET \
  --url "<download_url>" \
  --output "book.epub"
```

The signed download URL authorizes the media request, so a bearer token is not required for this second request.
For VIP books, the URL is issued only to VIP members and includes a signed member identifier. Use the entire URL unchanged. If that account loses VIP membership, the download returns `403 CONTENT_ACCESS_DENIED`.

Successful downloads include:

```http
Content-Type: application/epub+zip
Content-Length: <byte-count>
Content-Disposition: attachment; filename=<safe-server-generated-name>
ETag: "<sha256-checksum>"
```

## Verify the downloaded file

A client should not mark an EPUB as available until all checks pass:

1. Stream the response to a temporary file in private application storage.
2. Count the received bytes and compare them with `size`.
3. Calculate the lowercase SHA-256 digest while downloading.
4. Compare the digest with `checksum_sha256`.
5. Move the temporary file into its final location only after verification.

Use `file_id`, `version`, and `checksum_sha256` together to identify a cached edition. A later descriptor may point to a newer version.

## Expiration and retries

The signed URL expires at `expires_at`. If the download returns `403 INVALID_MEDIA_SIGNATURE`:

- Discard any partial file.
- Request a fresh descriptor.
- Retry with the new `download_url`.

Never extend the expiry time or edit the signature locally.

## Access outcomes

| Situation | Response |
| --- | --- |
| Book and active EPUB are available | `200` descriptor |
| Bearer token is missing or invalid | `401 UNAUTHENTICATED` |
| Book is VIP and the account is standard | `403 CONTENT_ACCESS_DENIED` |
| Book is VIP and the account is VIP, with an active EPUB | `200` descriptor |
| Book is missing or not published | `404 BOOK_NOT_FOUND` |
| No active EPUB is available | `404 EPUB_NOT_FOUND` |
| Signed URL is missing, changed, or expired | `403 INVALID_MEDIA_SIGNATURE` |

Signed URLs are credentials. Do not share them, persist them beyond their intended use, or include them in logs.
