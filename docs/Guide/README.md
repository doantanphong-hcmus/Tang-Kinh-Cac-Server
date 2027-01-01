# Tang Kinh Cac API Integration Guide

This guide explains the services exposed by the Tang Kinh Cac API and how a client application can integrate with them.

The API currently provides:

- Reader account registration, token-based authentication, and sign-in with Google or Facebook.
- Avatar and profile cover upload, with stable public image links.
- Book discovery, search, filtering, sorting, and pagination.
- Author, genre, and detailed book metadata.
- Authorized EPUB discovery and download.
- Audiobook discovery in up to six regional narration voices (north, central, south; female and male), ordered track listings, and seekable audio streaming.
- An in-app balance: fixed-amount top-ups by bank transfer (VietQR), instant book and VIP purchases from the balance, a balance history, a library of owned books, and VIP history.
- A reader community: posts with images, threaded comments, reactions, follows, search, topics, and in-app notifications.
- Long-form articles: publishing with a cover and inline images, featured and following feeds, accent-insensitive search, writer suggestions, ranked comments with likes, dislikes, and reports, and reading progress.
- ISBN lookup: a cited Vietnamese profile of any book (metadata, introduction, reviews, praise, criticism) from public web sources.
- Stable JSON response envelopes and machine-readable errors.

## Guide contents

1. [Getting started](getting-started.md)
2. [Authentication](authentication.md)
3. [Avatar and profile cover](profile-images.md)
4. [Book catalog](catalog.md)
5. [EPUB delivery](epub.md)
6. [Audiobook delivery](audiobooks.md)
7. [Community](community.md)
8. [Articles](articles.md)
9. [Payments](payments.md)
10. [ISBN lookup](isbn-lookup.md)
11. [API conventions and errors](conventions-and-errors.md)

The machine-readable contract is also available as [OpenAPI 3.0](../../openapi/openapi.yaml).

## Endpoint summary

| Method | Path | Authentication | Purpose |
| --- | --- | --- | --- |
| `GET` | `/health` | Public | Check service availability |
| `POST` | `/auth/register` | Public | Register a reader account |
| `POST` | `/auth/login` | Public | Issue a bearer token |
| `POST` | `/auth/social/{provider}` | Public | Sign in with Google or Facebook and issue a bearer token |
| `GET` | `/auth/me` | Bearer token | Get the current user |
| `POST` | `/auth/logout` | Bearer token | Revoke the current token |
| `GET` | `/books` | Bearer token | Search and list published books |
| `GET` | `/books/{book}` | Bearer token | Get book details |
| `GET` | `/genres` | Bearer token | List active genres |
| `GET` | `/genres/{genre}/books` | Bearer token | List published books in a genre |
| `POST` | `/books/isbn-lookup` | Bearer token | Look up any book by ISBN; see [ISBN lookup](isbn-lookup.md) |
| `GET` | `/books/{book}/epub` | Bearer token | Get an EPUB descriptor and signed URL |
| `GET` | `/books/{book}/audiobook` | Bearer token | Get an audiobook summary and its available voices |
| `GET` | `/books/{book}/audio-tracks` | Bearer token | Get one voice's ordered tracks and signed URLs (`?voice=`) |
| `GET` | `/media/{file}/download` | Signed URL | Download EPUB content |
| `GET` | `/audio-tracks/{track}/stream` | Signed URL | Stream audio with byte-range support |
| Various | `/payments/...` | Bearer token | Quotes, top-ups, purchases from the balance, order polling, and cancellation; see [Payments](payments.md) |
| `GET` | `/me/wallet`, `/me/wallet/entries` | Bearer token | Get the balance and its history |
| `GET` | `/me/library` | Bearer token | List books the reader owns |
| `GET` | `/me/membership` | Bearer token | Get VIP status and history |
| `POST`, `DELETE` | `/me/avatar`, `/me/cover` | Bearer token | Upload, replace, or remove the avatar and profile cover; see [Avatar and profile cover](profile-images.md) |
| `GET` | `/users/{user}/avatar`, `/users/{user}/cover` | Signed URL | Load an avatar or profile cover |
| Various | `/community/...` | Bearer token | Community posts, comments, reactions, follows, search, and notifications; see [Community](community.md) |
| Various | `/articles/...`, `/article-comments/...`, `/article-images`, `/me/article-progress/{article}` | Bearer token | Articles, writers, comments, votes, reports, image upload, and reading progress; see [Articles](articles.md) |
| `GET` | `/article-images/{image}` | Signed URL | Load an article image |

## API base URL

Your service provider will supply the API host. All application endpoints use the following versioned base path:

```text
https://<api-host>/api/v1
```

Examples in this guide use:

```text
https://api.example.com/api/v1
```

Replace that value with the host assigned to your environment.

## Integration model

Most operations follow this sequence:

1. Register a reader account, if required.
2. Log in to obtain a bearer token.
3. Use the token to call catalog and content-descriptor endpoints.
4. Use signed media URLs exactly as returned by the API.
5. Refresh expired media URLs by requesting a new descriptor or track list.

The bearer token and signed media URLs are credentials. Store and transmit them securely, and never include them in logs or analytics events.
