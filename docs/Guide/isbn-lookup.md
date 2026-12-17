# ISBN Lookup

A reader scans or types a book's ISBN, and the server returns a short Vietnamese profile of the book: its metadata, an introduction, reviews, praise, criticism, and edition notes. Every item cites a public web page.

The server does the research. It searches the web, asks an AI model to write the profile from the search results only, and then checks the answer against strict rules. The client sends only the ISBN. It never sends a prompt, a model name, a source list, or an API key.

## Endpoint

| Method | Path | Authentication |
| --- | --- | --- |
| `POST` | `/books/isbn-lookup` | Bearer token |

```http
POST /api/v1/books/isbn-lookup
Authorization: Bearer <token>
Content-Type: application/json
Accept: application/json

{"isbn": "978-604-536-467-3"}
```

`isbn` is a string holding an ISBN-10 or ISBN-13. Before checking it, the server removes spaces and hyphens and turns a final lowercase `x` into `X`. The ISBN must then:

- have 10 or 13 characters with a correct check digit;
- start with `978` or `979` if it has 13 digits.

Scanners usually return the 13-digit EAN printed under the barcode. Send it unchanged.

## How long it takes

A lookup runs two web searches and one AI call, so it is slow:

- Typical time: 20–45 seconds.
- An ISBN with no public page at all (for example a misread scan) comes back as `not_found` in about a second.
- A book that one of the last 10 found lookups returned comes back with the same answer as before, after the same kind of wait (17–23 seconds), so the loading screen behaves the same either way.
- The server gives up after 55 seconds and answers `504`.
- Set the client's HTTP timeout to **65 seconds** for this call only, so the server's answer always arrives first.

Show a loading state that says the lookup can take up to a minute. Do not send the same lookup again while one is still running.

## Rate limit

Each reader can make **5 lookups per minute**. Only lookups with a valid ISBN count; an `ISBN_INVALID` response does not use up the limit. Above the limit, the server answers `429 TOO_MANY_REQUESTS` with a `Retry-After` header in seconds.

## Response

A successful lookup returns `200` with the standard single-resource envelope:

```json
{
  "data": {
    "status": "found",
    "input_isbn": "9786045364673",
    "language": "vi",
    "book": { ... },
    "introduction": { ... },
    "reviews": [ ... ],
    "praise": [ ... ],
    "criticism": [ ... ],
    "edition_notes": [ ... ],
    "review_coverage": "available",
    "limitations": [ ... ],
    "sources": [ ... ],
    "grounding": { "search_suggestions_html": null }
  }
}
```

Every key is always present. Arrays may be empty, and some values may be `null`.

### Top-level fields

| Field | Type | Meaning |
| --- | --- | --- |
| `status` | `found` \| `not_found` | Whether the book could be identified from public sources. |
| `input_isbn` | string | The normalized ISBN, without spaces or hyphens, for example `9786045364673` or `080442957X`. |
| `language` | `vi` | The language of every text field. Always `vi`. |
| `book` | object \| `null` | Book metadata. `null` only when `not_found`. |
| `introduction` | statement \| `null` | A short introduction to the book. |
| `reviews` | review[] (0–4) | Review excerpts, each from one review page. |
| `praise` | statement[] (0–3) | What reviewers liked. |
| `criticism` | statement[] (0–3) | What reviewers disliked. |
| `edition_notes` | statement[] (0–3) | Notes about this edition only (translation, print, cover). |
| `review_coverage` | string | How many public reviews were found; see below. |
| `limitations` | string[] | Plain-language notes about missing or uncertain information. Show them. |
| `sources` | source[] | Every page cited anywhere in the result. |
| `grounding.search_suggestions_html` | `null` | Always `null`. See [Search provider](#search-provider). |

### `book`

| Field | Type | Meaning |
| --- | --- | --- |
| `title` | string | Title of the edition with this ISBN. |
| `authors` | string[] | Authors, possibly empty. |
| `publisher` | string \| `null` | Publisher, when a source shows it. |
| `publication_year` | integer \| `null` | Year of publication, when a source shows it. |
| `edition` | string \| `null` | Edition label, for example "Tái bản lần 3". |
| `source_ids` | string[] | Sources for this metadata (at least one). |

### Statement (`introduction`, `praise`, `criticism`, `edition_notes`)

| Field | Type | Meaning |
| --- | --- | --- |
| `text` | string | The statement, in Vietnamese. |
| `basis` | `source_summary` \| `ai_inference` | `source_summary`: summarized from the cited sources. `ai_inference`: the AI's own conclusion from those sources. |
| `scope` | `work` \| `edition` | `work`: about the book in general, in any edition or language. `edition`: about this ISBN only. |
| `source_ids` | string[] | Sources behind the statement (at least one). |
| `original_language` | string \| `null` | Language of the sources it was written from, for example `en`. |
| `translated` | boolean | `true` when the statement was translated from a non-Vietnamese source. |

`praise` and `criticism` always cite review sources (`editorial_review` or `reader_review`). Edition notes always have `scope = edition`.

### Review

| Field | Type | Meaning |
| --- | --- | --- |
| `text` | string | The review excerpt, in Vietnamese. |
| `content_type` | string | How the text relates to the original; see the labels below. |
| `scope` | `work` \| `edition` | As for statements. |
| `source_id` | string | The one review page it comes from. |
| `original_language` | string | Language of that page, for example `vi` or `en`. |

| `content_type` | Meaning | Label to show |
| --- | --- | --- |
| `verbatim` | Quoted word for word from a Vietnamese page. | Trích nguyên văn |
| `abridged` | Shortened from a Vietnamese page. | Đã rút gọn |
| `translated` | Translated from a page in another language. | Bản dịch |
| `translated_abridged` | Translated and shortened. | Đã dịch và rút gọn |

Put quotation marks around `verbatim` text only. The other types are not the author's exact words.

### Source

| Field | Type | Meaning |
| --- | --- | --- |
| `id` | string | Identifier used by `source_ids` and `source_id`. Unique within the result. |
| `site_name` | string | Website name, for example "Goodreads". |
| `kind` | string | What the page is; see below. |
| `title` | string | Page title. |
| `url` | string | `https://` link to the page. |
| `author` | string \| `null` | Reviewer or author of the page, when known. |
| `language` | string \| `null` | Language of the page. |

| `kind` | Meaning | Suggested label |
| --- | --- | --- |
| `editorial_review` | A review by a newspaper, magazine, or book blog. | Bài đánh giá |
| `reader_review` | A review by a reader (Goodreads, a personal blog, a shop review). | Độc giả |
| `publisher_description` | The publisher's or shop's description of the book. Not a review. | Mô tả sách |
| `book_metadata` | A catalog or library record. | Thư mục |

Every id in `source_ids` and `source_id` matches one entry in `sources`. Every `url` is a page the server's search actually returned.

### `review_coverage`

| Value | Meaning | What to show |
| --- | --- | --- |
| `available` | Enough public reviews were found. | Reviews, praise, and criticism. |
| `limited` | Only a few reviews were found. | The reviews, plus the `limitations`. |
| `none` | The book was found, but no public review was. `reviews`, `praise`, and `criticism` are empty. | "Chưa có review", plus the `limitations`. |
| `not_applicable` | Only with `status = not_found`. | The not-found screen. |

A book with metadata but no reviews is a normal `found` result with coverage `none`. It is not an error.

### `not_found`

```json
{
  "data": {
    "status": "not_found",
    "input_isbn": "9780306406157",
    "language": "vi",
    "book": null,
    "introduction": null,
    "reviews": [],
    "praise": [],
    "criticism": [],
    "edition_notes": [],
    "review_coverage": "not_applicable",
    "limitations": ["Chưa đủ bằng chứng công khai để xác định sách theo ISBN này."],
    "sources": [],
    "grounding": { "search_suggestions_html": null }
  }
}
```

`not_found` means the search found no public page for this ISBN. It never means the service failed: failures always use an error status (see [Error codes](#error-codes)). Show the `limitations` and let the reader check the ISBN or type it by hand.

## Displaying the result

- **Book header:** `book.title`, `book.authors`, then `publisher`, `publication_year`, and `edition` when they are not `null`.
- **Introduction:** show `introduction.text`. When `basis` is `ai_inference`, add the label "Suy luận của AI". Otherwise, you may add "Tóm tắt từ nguồn".
- **Review cards:** the text first, then the content label and the attribution on one line, for example:

  ```text
  Đã dịch và rút gọn · Bài đánh giá trên Carpe Librum
  Trích nguyên văn · Độc giả MSG_23 trên Fahasa
  ```

- **Attribution:** build it from the source's `kind`, `site_name`, and `author`, for example "{kind label} {author} trên {site_name}", leaving out `author` when it is `null`. Make the label a link to `url`. Do not print long URLs.
- **Praise and criticism:** short bullet lists. Each item can link to its sources by `source_ids`.
- **Limitations:** always show them, in a small note at the end. They explain missing years, translated reviews, and similar gaps.
- Do not present `publisher_description` text as a review. It is the seller's own description.

## Example `found` result

A real lookup, shortened to one review, one praise item, and one criticism item. Sources not cited by the kept items are removed.

```json
{
  "data": {
    "status": "found",
    "input_isbn": "9786045364673",
    "language": "vi",
    "book": {
      "title": "Điều kỳ diệu của tiệm tạp hóa Namiya",
      "authors": ["Higashino Keigo"],
      "publisher": "Hội Nhà Văn",
      "publication_year": null,
      "edition": null,
      "source_ids": ["src_fpt_opac", "src_adlibris"]
    },
    "introduction": {
      "text": "Tác phẩm là một câu chuyện giàu cảm xúc kết hợp yếu tố kỳ ảo nhẹ nhàng và du hành thời gian. Thông qua những bức thư bí ẩn kết nối quá khứ và hiện tại tại tiệm tạp hóa Namiya, tác giả dần hé lộ mạng lưới mối quan hệ đan xen và bài học cuộc sống sâu sắc giữa các nhân vật.",
      "basis": "source_summary",
      "scope": "work",
      "source_ids": ["src_adlibris", "src_carpelibrum"],
      "original_language": null,
      "translated": false
    },
    "reviews": [
      {
        "text": "Cốt truyện kết hợp giữa hiện thực huyền ảo, kỳ ảo đô thị và khoa học viễn tưởng. Tác phẩm mang lại cảm giác ấm áp, nâng đỡ tinh thần và tràn đầy tích cực.",
        "content_type": "translated_abridged",
        "scope": "work",
        "source_id": "src_carpelibrum",
        "original_language": "en"
      }
    ],
    "praise": [
      {
        "text": "Cốt truyện được đan cài khéo léo, các câu chuyện riêng lẻ kết nối chặt chẽ và trọn vẹn ở phần kết.",
        "basis": "source_summary",
        "scope": "work",
        "source_ids": ["src_carpelibrum"],
        "original_language": "en",
        "translated": true
      }
    ],
    "criticism": [
      {
        "text": "Cơ chế kỳ ảo kết nối thời gian giữa quá khứ và hiện tại bên trong tiệm tạp hóa chưa được lý giải đầy đủ về mặt logic nguyên nhân.",
        "basis": "source_summary",
        "scope": "work",
        "source_ids": ["src_carpelibrum"],
        "original_language": "en",
        "translated": true
      }
    ],
    "edition_notes": [],
    "review_coverage": "available",
    "limitations": [
      "Dữ liệu tìm kiếm không có bài đánh giá chi tiết cụ thể bằng tiếng Việt, các review về tác phẩm được dịch và tổng hợp từ nguồn độc giả quốc tế.",
      "Bằng chứng tìm kiếm chưa cung cấp năm xuất bản và lần tái bản chính xác cho riêng mã ISBN 9786045364673."
    ],
    "sources": [
      {
        "id": "src_fpt_opac",
        "site_name": "Thư viện Đại học FPT",
        "kind": "book_metadata",
        "title": "Điều kỳ diệu của tiệm tạp hóa Namiya; Higashino Keigo/Phương Nam dịch - Thông tin chi tiết sách - OPAC",
        "url": "https://library.fpt.edu.vn/SearchBook/Detail?detail_id=16517",
        "author": null,
        "language": "vi"
      },
      {
        "id": "src_adlibris",
        "site_name": "Adlibris",
        "kind": "publisher_description",
        "title": "The Miracles of the Namiya General Store (Vietnamesiska) - Keigo Higashino - Nidottu (9786045364673)",
        "url": "https://www.adlibris.com/fi/kirja/the-miracles-of-the-namiya-general-store-vietnamesiska-9786045364673",
        "author": null,
        "language": "sv"
      },
      {
        "id": "src_carpelibrum",
        "site_name": "Carpe Librum",
        "kind": "editorial_review",
        "title": "Review: The Miracles of the Namiya General Store by Keigo Higashino | Carpe Librum",
        "url": "https://www.carpelibrum.net/2024/04/review-miracles-namiya-general-store-higashino.html",
        "author": null,
        "language": "en"
      }
    ],
    "grounding": { "search_suggestions_html": null }
  }
}
```

The full live result had 4 reviews, 3 praise items, 2 criticism items, and 7 sources (a library record, a shop page, two review sites, a reader blog, Goodreads, and Douban). It took about 19 seconds.

## Error codes

All errors use the shared envelope from [API conventions and errors](conventions-and-errors.md) and carry the `X-Request-ID` header.

| Status | `code` | When | What the app does |
| --- | --- | --- | --- |
| `401` | `UNAUTHENTICATED` | Missing or invalid token. | Start login. |
| `422` | `ISBN_INVALID` | The ISBN has a wrong length, a wrong check digit, or is a 13-digit code not starting with 978/979. No search was made. | Ask the reader to scan again or correct the typed ISBN. Do not retry automatically. |
| `429` | `TOO_MANY_REQUESTS` | More than 5 lookups in a minute. | Wait for `Retry-After` seconds, then let the reader try again. |
| `502` | `ISBN_LOOKUP_INVALID_RESPONSE` | The AI's answer broke a rule (for example, it cited a page the search did not return). The whole result is dropped. | "Không tra cứu được, thử lại sau." A manual retry may succeed. |
| `503` | `ISBN_LOOKUP_UNAVAILABLE` | The search or AI provider is busy, out of quota, or unreachable. Common on the free tier. | "Dịch vụ tra cứu đang bận, thử lại sau." Offer a retry button. |
| `504` | `ISBN_LOOKUP_TIMEOUT` | The lookup took longer than 55 seconds. | "Tra cứu quá lâu, thử lại sau." Offer a retry button. |

```json
{
  "error": {
    "code": "ISBN_LOOKUP_UNAVAILABLE",
    "message": "Book lookup is temporarily unavailable.",
    "request_id": "01JD0EXAMPLE00000000000000"
  }
}
```

Rules for the client:

- Never treat `502`, `503`, or `504` as "book not found". Only `status = not_found` in a `200` response means that.
- Do not retry `502`, `503`, or `504` automatically: each lookup is slow and uses the reader's limit. Let the reader press retry.
- A retry counts as a new lookup toward the 5-per-minute limit.

## Search provider

The server searches the web with Tavily, not Google Search, because Google Search inside the AI model is not available on the free tier. Because of this:

- `grounding.search_suggestions_html` is always `null`. Do not show a Search Suggestions block.
- The AI sees only short snippets of each page, not whole pages, so some results have few reviews and more `limitations`.
- Any public website can be a source, but only pages the search returned are accepted.

## Privacy

The server keeps the profiles of the last 10 books it found, for up to 30 days, keyed by ISBN only, so a repeat scan gives the same answer. It stores no reader, no time and no `not_found` ISBNs, logs nothing, and keeps no scan history. If the app keeps a history, it is stored on the device only.

## Demo limitations

- The demo server (`php artisan serve` on Windows) handles one request at a time. While a lookup runs (up to 55 seconds), every other call waits, including payment status polling and the bank webhook. Do not demo a lookup and a payment at the same moment.
- The public tunnel cuts any request at 100 seconds. The 55-second server limit stays below it.
- Free quotas: about 500 lookups per month for the search provider, and an unpublished daily cap for the AI model. When a quota runs out, lookups return `503` until it resets.
