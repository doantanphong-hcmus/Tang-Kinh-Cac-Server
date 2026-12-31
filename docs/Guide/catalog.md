# Book Catalog

All catalog endpoints require a bearer token.

## List books

```http
GET /api/v1/books
Authorization: Bearer <access-token>
```

Only published books are returned. VIP book metadata may appear in catalog results. A `vip` book's content is available to accounts whose `membership` is `vip`; other accounts receive `403 CONTENT_ACCESS_DENIED` from content endpoints.

### Query parameters

| Parameter | Description | Default |
| --- | --- | --- |
| `q` | Accent-insensitive and case-insensitive search across titles, author, genres, synopsis, and keywords | None |
| `genre` | Filter by genre slug | None |
| `country` | Case-insensitive exact country match | None |
| `access_level` | `free` or `vip` | None |
| `sort` | `title`, `newest`, or `rating` | `title` |
| `page` | Page number, starting at 1 | `1` |
| `per_page` | Page size from 1 through 50 | `20` |

Example:

```bash
curl --request GET \
  --url "https://api.example.com/api/v1/books?q=truyen%20kieu&genre=van-hoc-co-dien&sort=rating&page=1&per_page=20" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer <access-token>"
```

Response:

```json
{
  "data": [
    {
      "id": 1,
      "slug": "truyen-kieu",
      "title": "Truyện Kiều",
      "author": {
        "id": 1,
        "name": "Nguyễn Du"
      },
      "country": "Vietnam",
      "access_level": "free",
      "status": "published",
      "average_rating": "4.90",
      "review_count": 1200,
      "cover_url": null,
      "has_epub": true,
      "has_audiobook": true
    }
  ],
  "meta": {
    "current_page": 1,
    "per_page": 20,
    "total": 1,
    "last_page": 1
  }
}
```

The collection does not include navigation links. Build subsequent requests from the `meta` values and the original filters.

`average_rating` is a string and should be parsed as a decimal value only when required by the client. `cover_url` is nullable.

## Get book details

```http
GET /api/v1/books/{book}
Authorization: Bearer <access-token>
```

`{book}` may be a numeric ID or a unique slug.

```bash
curl --request GET \
  --url "https://api.example.com/api/v1/books/truyen-kieu" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer <access-token>"
```

The detail response contains the list fields plus:

- Original and alternative titles.
- Detailed author information.
- Original language and publication period.
- Genres, structure, historical setting, synopsis, and keywords.
- `available_content_types`, containing `epub`, `audiobook`, both, or neither.

Use `has_epub`, `has_audiobook`, or `available_content_types` to decide which content actions to present. Do not construct media URLs from a book ID.

Missing, draft, and archived books return `404 BOOK_NOT_FOUND`.

## List genres

```http
GET /api/v1/genres
Authorization: Bearer <access-token>
```

Response:

```json
{
  "data": [
    {
      "id": 1,
      "slug": "van-hoc-co-dien",
      "name": "Văn học cổ điển",
      "published_book_count": 8
    }
  ]
}
```

Only active genres are returned. They are ordered by name.

## List books in a genre

```http
GET /api/v1/genres/{genre}/books?page=1&per_page=20
Authorization: Bearer <access-token>
```

`{genre}` may be a numeric ID or a genre slug. The response uses the same book collection and pagination shapes as `GET /books`.

Missing or inactive genres return `404 NOT_FOUND`.

## Language

Send the app's language in the `Accept-Language` header on every request:

```http
GET /api/v1/books/truyen-kieu
Authorization: Bearer <access-token>
Accept-Language: zh
```

| Value | Language |
| --- | --- |
| `vi` | Vietnamese (default) |
| `zh` | Chinese |
| `ko` | Korean |
| `ja` | Japanese |

- Regional tags work too: `zh-CN`, `zh-TW` and `ja-JP` match their language. Weighted lists such as `ko,en;q=0.8` pick the first supported one.
- A missing header or any other language (for example `en`) returns Vietnamese.
- The response header `Content-Language` says which language the server used.

Translated fields:

- **Book detail:** `synopsis`, `structure`, `historical_setting`, `publication_period` and `original_language`.
- **Genres:** `name`, wherever a genre appears.

A field with no translation in the requested language comes back in Vietnamese, so always show what the server returns.

Never translated:

- titles, `original_title` and `alternative_titles`;
- author names and `keywords`;
- `country`, which is a filter value: map it to a label in the app;
- slugs, error messages and community posts.

Search (`q`) still matches the Vietnamese texts, and genres are still ordered by their Vietnamese name.
