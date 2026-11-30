# Community API Contract — C01

- **Status:** Backend baseline for C02; Android confirmation pending
- **Date:** 2026-11-30
- **Source:** Android team's community UI report, [community implementation plan](update_community_services.md), and [existing API conventions](Guide/conventions-and-errors.md)

This document maps the community actions reported by Android to the smallest server contract needed to replace the app's mock catalog and local interaction store. These routes are **planned, not live**. C01 defines the contract; C02–C15 implement and verify it. The Android source/screens were not available in this repository, so the Android owner must confirm the field and screen mapping below before C02 is treated as approved.

## 1. Rules shared by every community screen

- Base path: `/api/v1/community`. Every request requires the existing bearer token. The server derives the acting user from that token.
- JSON uses `snake_case`, `{ "data": ... }` for one resource, `{ "data": [...], "meta": ... }` for paginated lists, and the existing error envelope and `X-Request-ID` header. Mutations return the updated resource where the screen needs counts/flags; delete operations return `204`.
- IDs are numeric server IDs. Dates are UTC ISO 8601 strings. List `page` defaults to `1`; `per_page` defaults to `20` and is capped at `50`. Lists order newest first, breaking ties by descending ID.
- Only published public posts appear in public, following, discovery, topic, and search lists. A private published post and any draft are visible only to their author. A follow does not grant private access. Inaccessible items and their comments/images return `404`.
- Counts and viewer flags come from the server. Android must not send or persist authoritative counts, `author_id`, or `user_id`. A refreshed GET after login on another device restores the state.
- A post can optionally reference a published catalog book through `book_id`; book metadata remains subject to the existing catalog visibility rules. Community access is the same for standard and VIP accounts.

## 2. Android action-to-API map

| Android action or screen | Server call | State Android receives |
| --- | --- | --- |
| Identify the signed-in actor | Existing `GET /api/v1/auth/me` | Existing `data` user; no community-specific login |
| Choose a book for a post | Existing `GET /api/v1/books` | Published catalog IDs/titles |
| Open public community feed | `GET /community/posts` | Paginated post summaries |
| Open following feed | `GET /community/following-feed` | Public posts by followed authors |
| Open discovery | `GET /community/discover` | Public posts ordered by the documented discovery rule |
| Open author profile posts | `GET /community/users/{user}/posts` | Public posts; author also sees own private/drafts only through own endpoints |
| Open post detail | `GET /community/posts/{post}` | Full post, counts, viewer flags, book and images |
| Save a draft or publish | `POST /community/posts` | Created post with `status` `draft` or `published` |
| List own drafts | `GET /community/me/drafts` | Paginated own draft posts |
| Edit or delete own post | `PATCH` or `DELETE /community/posts/{post}` | Updated post or `204` |
| Select/upload an image | `POST /community/post-images` with multipart `image` | Owned image ID and authorized display URL; attach its ID when saving a post |
| Display post image | `GET /community/post-images/{image}/download` | Image bytes, only if actor can see the owning post or owns an unattached upload |
| Read/add comments and replies | `GET` or `POST /community/posts/{post}/comments`; `GET /community/comments/{comment}/replies` | Paginated top-level comments and paginated replies; `parent_id` adds a one-level reply |
| Edit/delete own comment | `PATCH` or `DELETE /community/comments/{comment}` | Updated comment or `204` |
| Like/unlike a post | `PUT` or `DELETE /community/posts/{post}/like` | Updated post count and `is_liked` |
| Like/unlike a comment | `PUT` or `DELETE /community/comments/{comment}/like` | Updated comment count and `is_liked` |
| Save/unsave and view saved posts | `PUT` or `DELETE /community/posts/{post}/save`; `GET /community/me/saved-posts` | Updated `is_saved`; paginated saved posts |
| Repost/cancel repost | `PUT` or `DELETE /community/posts/{post}/repost` | Updated `repost_count` and `is_reposted` |
| Follow/unfollow and view followed feed | `PUT` or `DELETE /community/users/{user}/follow`; `GET /community/following-feed` | Updated follow state; server-owned feed |
| Search posts and browse topics | `GET /community/search?q=...`; `GET /community/topics`; `GET /community/topics/{topic}/posts` | Paginated public matches and topic list |
| View notifications and mark read | `GET /community/notifications`; `PATCH /community/notifications/{notification}/read`; `POST /community/notifications/read-all` | Persisted in-app events and `read_at` |

All paths above are relative to `/api/v1`. The feed and search screens must use server results instead of `CommunityFeedCatalog`. Likes, reposts, and saves must use server responses instead of `CommunityPostUiStateStore` as final state. Android may retain a temporary display cache.

## 3. Proposed resource shapes

### Post

The same post shape appears in feed and detail responses so Android can render either without joining client-side mock records. Detail may add future optional fields without removing these fields.

```json
{
  "data": {
    "id": 42,
    "author": { "id": 7, "username": "reader.one", "full_name": "Nguyen Van An" },
    "status": "published",
    "visibility": "public",
    "body": "A passage worth discussing.",
    "book": { "id": 12, "slug": "truyen-kieu", "title": "Truyen Kieu" },
    "topics": ["poetry"],
    "images": [{ "id": 9, "url": "https://api.example.com/api/v1/community/post-images/9/download" }],
    "like_count": 3,
    "comment_count": 2,
    "repost_count": 1,
    "is_liked": false,
    "is_saved": true,
    "is_reposted": false,
    "created_at": "2026-11-30T08:00:00Z",
    "updated_at": "2026-11-30T08:00:00Z"
  }
}
```

`book` is `null` when no book is attached. `images` and `topics` are empty arrays when absent. Drafts and private posts use the same shape for their author. `is_following` belongs to an author/profile response rather than the post itself. Image `url` requires the bearer token and must not contain a storage path.

### Comment

```json
{
  "data": {
    "id": 81,
    "post_id": 42,
    "parent_id": null,
    "author": { "id": 8, "username": "second.reader", "full_name": "Second Reader" },
    "body": "I agree with this reading.",
    "like_count": 1,
    "reply_count": 1,
    "replies": [],
    "is_liked": false,
    "created_at": "2026-11-30T08:05:00Z",
    "updated_at": "2026-11-30T08:05:00Z"
  }
}
```

Replies have the root comment's ID in `parent_id`. A reply to a reply is invalid. `GET /community/posts/{post}/comments` returns paginated top-level comments, each with up to three oldest replies in `replies`; page metadata counts top-level comments. `GET /community/comments/{comment}/replies` paginates all replies to that root comment, oldest first. A reply's own `replies` array is empty.

### Collection and notification

All post/comment lists use the existing pagination envelope:

```json
{
  "data": [],
  "meta": { "current_page": 1, "per_page": 20, "total": 0, "last_page": 1 }
}
```

Notifications are in-app records with `id`, `type` (`comment`, `reply`, `post_like`, `comment_like`, `repost`, `follow`), `actor` summary, `post_id` or `comment_id` when relevant, `created_at`, and nullable `read_at`. The server never sends a notification to the actor for their own action. A target that later becomes inaccessible must not expose its body through a notification.

## 4. Minimal write examples

Create a draft, then publish it with `PATCH /community/posts/42` using `status: "published"`:

```http
POST /api/v1/community/posts
Authorization: Bearer <access-token>
Content-Type: application/json

{
  "status": "draft",
  "visibility": "public",
  "body": "A passage worth discussing.",
  "book_id": 12,
  "topic_slugs": ["poetry"],
  "image_ids": [9]
}
```

`POST` returns `201` with the post resource. `PATCH` returns `200` with the updated post. The server accepts only images uploaded by the actor. A published post requires non-empty body text or at least one image; a draft may be empty. `visibility` is `public` or `private`; `status` is `draft` or `published`. Editing a published post back to a draft is not part of this release.

Add a comment or reply:

```http
POST /api/v1/community/posts/42/comments
Authorization: Bearer <access-token>
Content-Type: application/json

{ "body": "I agree with this reading.", "parent_id": null }
```

`POST` returns `201` with the comment resource. `parent_id` is omitted or `null` for a top-level comment. `PUT` like/save/repost/follow is idempotent and returns `200` with the updated target resource/state; `DELETE` reverses it and returns `200` with updated state, including when the relationship was already absent. Editing/deleting a post or comment itself returns `200`/`204` respectively.

## 5. Validation, authorization, and error baseline

| Case | Result |
| --- | --- |
| Missing/invalid bearer token | `401 UNAUTHENTICATED` |
| Malformed fields, invalid status/visibility, reply-to-reply, bad image, or self-follow | `422 VALIDATION_ERROR` with field details |
| Existing post/comment/image belongs to another author and mutation is attempted | `403 FORBIDDEN` |
| Missing or invisible post, comment, image, user, or book | `404 NOT_FOUND` (or the existing `BOOK_NOT_FOUND` for catalog resolution) |
| Repeated like/save/repost/follow | Same final state; no duplicate row or inflated count |
| Excessive writes/uploads | `429 TOO_MANY_REQUESTS`; use existing retry guidance |

The exact upload size/count limits, text lengths, and topic rules belong in C02's validation work and OpenAPI. No server implementation or production availability is implied by this document.

## 6. Android confirmation gate

Before C02 is considered approved, the Android owner should confirm these concrete choices against the actual screens:

1. Do the current screens need the post/comment fields above, and is any required display field missing (for example avatar or follow state)?
2. Does the compose screen publish immediately, or does it need the separate draft-to-published flow and multiple images?
3. Does the detail screen need pagination for replies beyond the first page, or is one bounded reply level sufficient?
4. Is the baseline repost count/action sufficient, or does the UI require a separate repost feed item with its own actor/time?
5. Is image display through an authenticated URL workable with the Android image loader, or does it need short-lived signed URLs?

Record the answer and any contract adjustments here before schema work. Until then, this is a reviewable backend baseline, **not an Android-approved contract**.
