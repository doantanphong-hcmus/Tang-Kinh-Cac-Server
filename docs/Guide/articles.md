# Articles

The article service lets readers publish, edit, and delete long-form articles with a cover and inline images, browse and search them, follow writers, comment, like or dislike comments, report comments, and save reading progress.

All article endpoints require a bearer token and use the base path `/api/v1`. Image links are the only exception: they are signed URLs loaded without a token.

## Lists

Paginated lists use the standard collection envelope with `meta` and accept `page` (from 1) and `per_page` (1–50, default 20). Articles are ordered newest first by `published_at`, then by descending ID.

| Method | Path | Returns |
| --- | --- | --- |
| `GET` | `/articles` | Every published article, including featured and your own |
| `GET` | `/articles/featured` | Up to 10 featured articles, newest first (not paginated) |
| `GET` | `/articles/following` | Articles by writers you follow; never your own |
| `GET` | `/articles/search?q=...` | Articles whose title, subtitle, author name, or body text matches `q` |
| `GET` | `/articles/{article}` | One article with `body` and `images` |
| `GET` | `/articles/writers?q=...` | Writers (users with at least one article) whose name or username matches `q` |
| `GET` | `/articles/writers/suggested` | Writers you do not follow yet, excluding yourself |

Search is case- and accent-insensitive, and `đ` matches `d`: `lam khe` finds Lâm Khê and `duong thinh` matches "đường thỉnh". `q` must be 2–100 characters. Writers are ordered by `article_count` descending, then by ID.

Follow and unfollow writers with the Community endpoints `PUT` and `DELETE /community/users/{user}/follow`; see [Community](community.md).

## Article resource

List items omit `body` and `images`; the detail includes them.

```json
{
  "data": {
    "id": 12,
    "title": "Tây Du Ký: tám mươi mốt kiếp nạn và một lòng kiên nhẫn",
    "subtitle": "Đọc lại Ngô Thừa Ân khi đã đi làm.",
    "excerpt": "Đọc lại Ngô Thừa Ân khi đã đi làm.",
    "reading_minutes": 1,
    "body": "Hồi nhỏ tôi xem Tây Du Ký...\n\n![Bốn thầy trò](tay-du-ky-minh-hoa.png)",
    "cover_image": { "name": "tay-du-ky-bia.png", "url": "https://api.example.com/api/v1/article-images/tay-du-ky-bia.png?signature=..." },
    "images": [{ "name": "tay-du-ky-minh-hoa.png", "url": "https://api.example.com/api/v1/article-images/tay-du-ky-minh-hoa.png?signature=..." }],
    "author": { "id": 31, "username": "minhtriet", "full_name": "Minh Triết", "avatar_url": null, "article_count": 3, "is_following": false },
    "is_featured": true,
    "is_mine": false,
    "comment_count": 5,
    "progress_percent": 0,
    "published_at": "2026-12-30T13:00:00Z"
  }
}
```

- `subtitle` is never `null`; it is an empty string when missing. `cover_image` may be `null`.
- `excerpt` is the subtitle, or else the first paragraph, cut to 300 characters on a word boundary.
- `reading_minutes` is `max(1, ceil(words / 200))`.
- `images` lists every picture the body references; match them to image lines by `name`.
- `comment_count` excludes comments hidden by moderation and comments you reported.
- `progress_percent` is your last saved value, or `0`.

## Article markup

`body` is plain text, one block per line:

| Line | Block |
| --- | --- |
| `## Heading`, `### Heading` | Heading |
| `> text` | Quote |
| `- text` | Bullet list item |
| `1. text` | Numbered list item |
| `---` | Divider |
| `![caption](name.png)` | Image, where `name` comes from an uploaded image |
| Anything else | Paragraph |

Inside text, `**bold**`, `*italic*`, and `[label](https://...)` are supported.

## Publish

1. Upload each image with `POST /article-images` (multipart field `image`: JPEG, PNG, or WebP, up to 5 MiB and 8000×8000 px). The response is `201` with `{ "name", "url", "mime_type" }`.
2. Publish with `POST /articles`:

```json
{
  "title": "Đọc chậm trong thời đại lướt nhanh",
  "subtitle": "Một trang sách đọc kỹ đáng giá hơn trăm bài đăng lướt qua.",
  "body": "## Đọc chậm là gì?\n\n...\n\n![Góc đọc sách](5f2c9a1be0d4c7a3.jpg)",
  "cover_image": "9b1e4c2a7d3f0e6b.jpg"
}
```

The response is `201` with the article detail. Send an `Idempotency-Key` header: retrying with the same key returns the first article instead of publishing twice.

| Field | Rule |
| --- | --- |
| `title` | Required, 10–200 characters after trimming |
| `subtitle` | Optional, up to 300 characters |
| `body` | Required, at least 50 words and at most 50,000 characters; every image line must name one of your unattached images; at most 20 images |
| `cover_image` | Optional; must name one of your unattached images |

Errors are `422 VALIDATION_ERROR` with the failing field in `error.fields`. You may hold at most 20 unattached images; unattached images are deleted after 24 hours.

## Edit and delete

Only the author may edit or delete an article; anyone else gets `403 FORBIDDEN`.

`PATCH /articles/{article}` takes the same fields and rules as publishing and returns `200` with the updated detail. Send the full content every time: a missing or `null` `subtitle` or `cover_image` is removed. You may reuse images already attached to this article as well as new uploads. `published_at`, `is_featured`, comments, and reading progress do not change.

Images you drop are detached and count as unattached again: the daily cleanup deletes those uploaded more than 24 hours ago, so an old image can disappear at the next run.

`DELETE /articles/{article}` returns `204` and permanently removes the article with its comments, reading progress, and images. Ask the user to confirm first.

## Image links

Image URLs do not expire and are served with `Cache-Control: private, max-age=86400`. Load them without the bearer token and do not edit their query string; an edited or missing signature returns `403 INVALID_MEDIA_SIGNATURE`.

## Comments

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/articles/{article}/comments` | Ranked comments (paginated) |
| `POST` | `/articles/{article}/comments` | `201` the new comment; body `{ "body": "..." }`, 1–1000 characters |
| `PUT` | `/article-comments/{comment}/vote` | `200` the comment; body `{ "value": 1 }` to like or `-1` to dislike |
| `DELETE` | `/article-comments/{comment}/vote` | `200` the comment with your vote removed |
| `POST` | `/article-comments/{comment}/reports` | `204`; body `{ "reason": "spam", "detail": null }` |

```json
{
  "data": {
    "id": 90,
    "article_id": 12,
    "author": { "id": 8, "username": "dongta", "full_name": "Đông Tà", "avatar_url": null },
    "body": "Đọc xong mới thấy Sa Tăng mới là người đáng nể nhất đoàn.",
    "like_count": 41,
    "dislike_count": 9,
    "my_vote": 0,
    "is_mine": false,
    "created_at": "2026-12-30T13:15:00Z"
  }
}
```

- Ranking: your own comments first (newest first), then by Wilson lower bound of likes versus dislikes (95%), then fewer dislikes, then newest. A comment with 12 likes and 1 dislike ranks above one with 41 likes and 20 dislikes.
- `my_vote` is `1`, `-1`, or `0`. Votes are idempotent; switching from like to dislike moves the counts. `author` is `null` for a deleted account.
- `reason` is one of `spam`, `harassment`, `hate`, `spoiler`, `misinformation`, or `other`; `detail` (up to 500 characters) is required for `other`. Reporting again replaces your earlier report.
- A comment you reported disappears for you at once. After 5 different readers report it, it is hidden for everyone until staff review it.
- Voting on or reporting your own comment returns `422`. A hidden or missing comment returns `404`.

## Reading progress

`PUT /me/article-progress/{article}` with `{ "percent": 42 }` (0–100) returns `204`. The latest value is kept, even if it is lower, and is returned as `progress_percent`.

## Rate limits

| Operation | Limit per user |
| --- | --- |
| Image upload | 10 per minute |
| Publish | 10 per hour |
| Edit, delete, comment, vote, and report | 30 per minute in total |
| Article and writer search | 60 per minute in total |
| Reading progress | 60 per minute |

Exceeding a limit returns `429 TOO_MANY_REQUESTS`.

## Staff commands

Run these on the server:

| Command | Effect |
| --- | --- |
| `php artisan articles:feature {article} [--off]` | Feature or unfeature an article |
| `php artisan articles:reports` | List reported comments with report counts and reasons |
| `php artisan articles:hide-comment {comment} [--undo]` | Hide or restore a comment |
