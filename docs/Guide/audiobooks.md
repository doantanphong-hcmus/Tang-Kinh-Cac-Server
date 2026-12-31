# Audiobook Delivery

Audiobook integration has three operations:

1. Get the audiobook summary.
2. Get the ordered track list and signed stream URLs.
3. Stream a selected track, optionally using an HTTP byte range for seeking.

## Get an audiobook summary

```http
GET /api/v1/books/{book}/audiobook
Authorization: Bearer <access-token>
```

Successful response:

```json
{
  "data": {
    "book_id": 1,
    "title": "Truyện Kiều",
    "cover_url": null,
    "total_duration_seconds": 2000,
    "track_count": 2,
    "available": true,
    "default_voice": "north_female",
    "voices": [
      {"voice": "north_female", "region": "north", "gender": "female", "track_count": 2, "total_duration_seconds": 2000},
      {"voice": "south_male", "region": "south", "gender": "male", "track_count": 2, "total_duration_seconds": 2100}
    ]
  }
}
```

`cover_url` is nullable. Clients should provide an appropriate placeholder when it is `null`.

### Voices

An audiobook can be narrated in up to six generated voices, one per region and gender:

| `voice` | Region | Gender |
| --- | --- | --- |
| `north_female` | north | female |
| `north_male` | north | male |
| `central_female` | central | female |
| `central_male` | central | male |
| `south_female` | south | female |
| `south_male` | south | male |

`voices` lists only the voices the book has, in the order above. `default_voice` is the first of them, and `total_duration_seconds` and `track_count` describe that voice. A book with only a human recording returns `"default_voice": null` and `"voices": []`; its tracks are played as before. Display names such as "Giọng Bắc – Nữ" are chosen by the client from `region` and `gender`.

## Get audio tracks

```http
GET /api/v1/books/{book}/audio-tracks?voice=south_male
Authorization: Bearer <access-token>
```

`voice` is optional. Without it, the tracks of `default_voice` are returned. An unknown value returns `422 VALIDATION_ERROR`; a voice the book does not have returns `404 AUDIOBOOK_NOT_FOUND`.

Successful response:

```json
{
  "data": [
    {
      "id": 21,
      "title": "Chapter 1",
      "voice": "south_male",
      "sort_order": 1,
      "duration_seconds": 1240,
      "mime_type": "audio/mpeg",
      "size": 18200000,
      "checksum_sha256": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
      "stream_url": "https://api.example.com/api/v1/audio-tracks/21/stream?expires=1794744300&signature=example",
      "expires_at": "2026-11-15T12:05:00Z"
    }
  ]
}
```

Tracks are returned in playback order. Use the returned order rather than sorting titles or IDs. Do not assume a particular audio format; select the decoder or player behavior from `mime_type`.

## Stream a track

Use `stream_url` exactly as returned. The signed URL authorizes the stream request, so a bearer token is not required for this request.
For VIP books, stream URLs are issued only to VIP members and include a signed member identifier. Use the entire URL unchanged. If that account loses VIP membership, the stream returns `403 CONTENT_ACCESS_DENIED`.

Full stream request:

```http
GET <stream_url>
Accept-Encoding: identity
```

The response is `200 OK` and includes:

```http
Accept-Ranges: bytes
Content-Length: <complete-size>
Content-Type: <track-mime-type>
ETag: "<sha256-checksum>"
```

## Seek with a byte range

The service supports one byte range per request.

```http
GET <stream_url>
Range: bytes=65536-
Accept-Encoding: identity
```

A valid range returns `206 Partial Content`:

```http
Accept-Ranges: bytes
Content-Length: <returned-byte-count>
Content-Range: bytes 65536-<last-byte>/<complete-size>
Content-Type: <track-mime-type>
```

Supported forms:

| Form | Meaning |
| --- | --- |
| `bytes=100-499` | Bytes 100 through 499, inclusive |
| `bytes=100-` | Byte 100 through the end |
| `bytes=-500` | The final 500 bytes |

Multiple ranges are not supported. Malformed, unsupported, reversed, or out-of-bounds ranges return `416 RANGE_NOT_SATISFIABLE` with:

```http
Content-Range: bytes */<complete-size>
```

When the requested start equals the complete file size, the `416` response represents end of input. Media clients should handle it as the end of the stream rather than retrying the same range indefinitely.

## Refresh expired stream URLs

When `expires_at` has passed or a stream returns `403 INVALID_MEDIA_SIGNATURE`, request a fresh track list and replace the media item's URL. Never edit or reuse expired signature parameters.

## Access outcomes

| Situation | Response |
| --- | --- |
| Active audiobook is available | `200` descriptor or track list |
| Bearer token is missing or invalid | `401 UNAUTHENTICATED` |
| Book is VIP and the account is standard | `403 CONTENT_ACCESS_DENIED` |
| Book is VIP and the account is VIP, with active audio tracks | `200` descriptor or track list |
| Book is missing or not published | `404 BOOK_NOT_FOUND` |
| No active audio tracks are available | `404 AUDIOBOOK_NOT_FOUND` |
| The book has no active tracks in the requested `voice` | `404 AUDIOBOOK_NOT_FOUND` |
| `voice` is not one of the six values | `422 VALIDATION_ERROR` |
| Signed URL is missing, changed, or expired | `403 INVALID_MEDIA_SIGNATURE` |
| Byte range cannot be satisfied | `416 RANGE_NOT_SATISFIABLE` |

Signed stream URLs are credentials. Keep them out of logs, analytics, notifications, and externally shared playlists.
