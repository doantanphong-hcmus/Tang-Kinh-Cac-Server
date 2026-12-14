# Community API Contract — C01

- **Status:** C01 contract agreed with Android feedback incorporated; endpoints remain planned
- **Date:** 2026-11-30
- **Android review:** Confirmed the server-owned model and the five design choices on 2026-11-30
- **Source:** Android team's community UI report, [community implementation plan](update_community_services.md), and [existing API conventions](Guide/conventions-and-errors.md)

This document maps the community actions reported by Android to the smallest server contract needed to replace the app's mock catalog and local interaction store. Android confirmed the direction and supplied the screen details incorporated below. These routes are **planned, not live**. C01 defines the contract; C02–C15 implement and verify it.

## 1. Rules shared by every community screen

- Base path: `/api/v1/community`. Every request requires the existing bearer token. The server derives the acting user from that token.
- JSON uses `snake_case`, `{ "data": ... }` for one resource, `{ "data": [...], "meta": ... }` for paginated lists, and the existing error envelope and `X-Request-ID` header. Mutations return the updated resource where the screen needs counts/flags; delete operations return `204`.
- IDs are numeric server IDs. Dates are UTC ISO 8601 strings. List `page` defaults to `1`; `per_page` defaults to `20` and is capped at `50`. Lists order newest first, breaking ties by descending ID, except replies, which order oldest first.
- Only published public posts appear in public, following, discovery, topic, and search lists. A private published post and any draft are visible only to their author. A follow does not grant private access. Inaccessible items and their comments/images return `404`.
- Counts and viewer flags come from the server. Android must not send or persist authoritative counts, `author_id`, or `user_id`. A refreshed GET after login on another device restores the state.
- A post can optionally reference a published catalog book through `book_id`; book metadata remains subject to the existing catalog visibility rules. Community access is the same for standard and VIP accounts.
- Public, following, and discovery feeds sort by `published_at` descending, then post ID descending. Discovery has no personalized ranking in this release; it is a second entry point to the public feed. Search uses the same order after filtering. Unpublished drafts never enter these feeds.

## 2. Android action-to-API map

| Android action or screen | Server call | State Android receives |
| --- | --- | --- |
| Identify the signed-in actor | Existing `GET /api/v1/auth/me` | Existing `data` user; no community-specific login |
| Choose a book for a post | Existing `GET /api/v1/books` | Published catalog IDs/titles |
| Open public community feed | `GET /community/posts` | Paginated post summaries |
| Open following feed | `GET /community/following-feed` | Public posts by followed authors |
| Open discovery | `GET /community/discover` | Public posts ordered by the documented discovery rule |
| Open author profile posts | `GET /community/users/{user}/posts` | Public posts; author also sees own private/drafts only through own endpoints |
| Open author profile and restore follow state | `GET /community/users/{user}` | Author summary, follower/following counts, and `is_following` for current viewer |
| Open my published posts | `GET /community/me/posts` | Own published public and private posts, excluding drafts |
| Open post detail | `GET /community/posts/{post}` | Full post, counts, viewer flags, book and images |
| Save a draft or publish | `POST /community/posts` | Created post with `status` `draft` or `published` |
| List own drafts | `GET /community/me/drafts` | Paginated own draft posts |
| Edit or delete own post | `PATCH` or `DELETE /community/posts/{post}` | Updated post or `204` |
| Select/upload or remove an image before saving | `POST /community/post-images` with multipart `image`; `DELETE /community/post-images/{image}` for an unattached upload | Owned image ID and authorized display URL; attach IDs in chosen order |
| Display post image | `GET /community/post-images/{image}/download` | Image bytes, only if actor can see the owning post or owns an unattached upload |
| Read/add comments and replies | `GET` or `POST /community/posts/{post}/comments`; `GET /community/comments/{comment}/replies` | Paginated top-level comments and direct replies; `parent_id` may point to any comment in the same post |
| Edit/delete own comment | `PATCH` or `DELETE /community/comments/{comment}` | Updated comment or `204` |
| Like/unlike a post | `PUT` or `DELETE /community/posts/{post}/like` | Updated post count and `is_liked` |
| Like/unlike a comment | `PUT` or `DELETE /community/comments/{comment}/like` | Updated comment count and `is_liked` |
| Save/unsave and view saved posts | `PUT` or `DELETE /community/posts/{post}/save`; `GET /community/me/saved-posts` | Updated `is_saved`; paginated saved posts |
| Repost/cancel repost | `PUT` or `DELETE /community/posts/{post}/repost` | Updated `repost_count` and `is_reposted` |
| Follow/unfollow and view followed feed | `PUT` or `DELETE /community/users/{user}/follow`; `GET /community/following-feed` | Updated profile resource with `is_following`; server-owned feed |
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
    "author": { "id": 7, "username": "reader.one", "full_name": "Nguyen Van An", "avatar_url": null },
    "status": "published",
    "visibility": "public",
    "body": "A passage worth discussing.",
    "book": { "id": 12, "slug": "truyen-kieu", "title": "Truyen Kieu" },
    "topics": [{ "slug": "poetry", "name": "Poetry" }],
    "images": [
      { "id": 9, "url": "https://api.example.com/api/v1/community/post-images/9/download" },
      { "id": 10, "url": "https://api.example.com/api/v1/community/post-images/10/download" }
    ],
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

`book` is `null` when no book is attached. `images` and `topics` are empty arrays when absent. The order of `images` **must match** the submitted `image_ids` order, including after an edit. Drafts and private posts use the same shape for their author. `is_following` belongs to the profile response rather than the post. Image `url` requires the bearer token and must not contain a storage path. Android's image loader must send the bearer token to the trusted API host and use an image-compatible `Accept` header; the server returns the image's actual MIME type.

Every author/actor summary (post, comment, notification, profile) includes nullable `avatar_url`. Android displays its default avatar when `null`. Users upload avatars through `POST /me/avatar`; the returned `avatar_url` is a non-expiring signed URL that needs no bearer token and changes on every upload. Profiles also include a nullable `cover_url`, uploaded through `POST /me/cover`.

### Profile and topic

`GET /community/users/{user}` and follow/unfollow return the same profile shape:

```json
{
  "data": {
    "id": 7,
    "username": "reader.one",
    "full_name": "Nguyen Van An",
    "avatar_url": null,
    "cover_url": null,
    "follower_count": 12,
    "following_count": 4,
    "is_following": false
  }
}
```

`GET /community/topics` returns `{ "data": [{ "slug": "poetry", "name": "Poetry" }] }`. Topic URLs use `slug`; display uses `name`. The same `{ slug, name }` shape appears in `Post.topics`. Topics are server-managed: clients choose existing slugs returned by this endpoint and cannot create arbitrary tags through a post.

### Comment

```json
{
  "data": {
    "id": 81,
    "post_id": 42,
    "parent_id": null,
    "reply_to_author": null,
    "author": { "id": 8, "username": "second.reader", "full_name": "Second Reader", "avatar_url": null },
    "body": "I agree with this reading.",
    "is_deleted": false,
    "like_count": 1,
    "reply_count": 1,
    "replies": [],
    "is_liked": false,
    "created_at": "2026-11-30T08:05:00Z",
    "updated_at": "2026-11-30T08:05:00Z"
  }
}
```

`parent_id` is the ID of the comment or reply being answered directly, so replies may nest. The parent must belong to the same post and be visible to the actor. A comment's `parent_id` cannot change after creation. `reply_to_author` is the parent comment's author summary, or `null` for a root comment. `GET /community/posts/{post}/comments` paginates root comments, each with up to three direct replies in `replies`; page metadata counts root rows, including visible tombstones. `GET /community/comments/{comment}/replies` paginates **direct** replies to that comment, even when it is itself a reply, oldest first. Each reply has its own `reply_count` and bounded `replies` preview; no endpoint returns the entire tree at once.

Deleting a comment with replies keeps a tombstone in the thread: `is_deleted: true`, `body: null`, `author: null`, `reply_to_author: null`, and the existing `parent_id`/`reply_count`. Android displays “Bình luận đã bị xóa” and can still load its descendants. Deleted comments cannot be edited, liked, or replied to. A deleted comment without replies may be omitted from lists. `comment_count` and `reply_count` count live comments only.

### Collection and notification

All post/comment lists use the existing pagination envelope:

```json
{
  "data": [],
  "meta": { "current_page": 1, "per_page": 20, "total": 0, "last_page": 1 }
}
```

`GET /community/notifications` returns paginated records in this shape:

```json
{
  "data": [{
    "id": 501,
    "type": "reply",
    "actor": { "id": 8, "username": "second.reader", "full_name": "Second Reader", "avatar_url": null },
    "post_id": 42,
    "comment_id": 81,
    "is_available": true,
    "created_at": "2026-11-30T08:05:00Z",
    "read_at": null
  }],
  "meta": { "current_page": 1, "per_page": 20, "total": 1, "last_page": 1 }
}
```

`type` is one of `comment`, `reply`, `post_like`, `comment_like`, `repost`, or `follow`. The server never sends a notification to the actor for their own action. When a target is deleted or no longer visible, retain the notification with `is_available: false`, `post_id: null`, and `comment_id: null`; omit its text and disable navigation. `PATCH /community/notifications/{notification}/read` returns `200` with the updated notification; `POST /community/notifications/read-all` returns `200` with `{ "data": { "updated_count": 3 } }`. Only the recipient can read or mark notifications.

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
  "image_ids": [9, 10]
}
```

`POST` returns `201` with the post resource. `PATCH` returns `200` with the updated post. The server accepts only images uploaded by the actor. `image_ids` is an ordered array; editing it removes omitted images from the post. `DELETE /community/post-images/{image}` returns `204` for an actor's unattached upload; an attached image must first be removed through the post update. A published post requires non-empty body text or at least one image; a draft may be empty. `visibility` is `public` or `private`; `status` is `draft` or `published`. Editing a published post back to a draft is not part of this release.

Content limits for this release: post body at most 5,000 Unicode characters; comment body 1–2,000 Unicode characters; at most 5 images per post, each at most 5 MiB and only JPEG, PNG, or WebP. `topic_slugs` contains at most 3 distinct existing topic slugs. Search `q` is 2–100 characters. C02 must encode these in validation; C03 must publish them in OpenAPI.

`POST /community/post-images` accepts one multipart `image` and returns `201`:

```json
{
  "data": {
    "id": 9,
    "url": "https://api.example.com/api/v1/community/post-images/9/download",
    "mime_type": "image/jpeg"
  }
}
```

Uploads are private and owned by the actor. An unattached upload is available only to its owner; attached images follow the post's visibility. The server periodically removes abandoned unattached uploads. The binary download response uses the stored `Content-Type` (for example `image/jpeg`), not JSON.

Add a comment or reply:

```http
POST /api/v1/community/posts/42/comments
Authorization: Bearer <access-token>
Content-Type: application/json

{ "body": "I agree with this reading.", "parent_id": null }
```

`POST` returns `201` with the comment resource. `parent_id` is omitted or `null` for a root comment, or the ID of any visible, live comment in the same post for a nested reply. Reposting is permitted only for a published public post; a repost does not widen the source post's audience. There is no separate repost feed item or comment repost endpoint in this release; Android hides its comment repost icon at integration.

`PUT` like/save/repost/follow is idempotent and returns `200` with the updated target resource/state; `DELETE` reverses it and returns `200` with updated state, including when the relationship was already absent. Editing/deleting a post, comment, or unattached image itself returns `200`/`204` respectively.

## 5. Validation, authorization, and error baseline

| Case | Result |
| --- | --- |
| Missing/invalid bearer token | `401 UNAUTHENTICATED` |
| Malformed fields, invalid status/visibility, parent from another post, bad image, exceeded limits, or self-follow | `422 VALIDATION_ERROR` with field details |
| Existing post/comment/image belongs to another author and mutation is attempted | `403 FORBIDDEN` |
| Missing or invisible post, comment, image, user, or book | `404 NOT_FOUND` (or the existing `BOOK_NOT_FOUND` for catalog resolution) |
| Repeated like/save/repost/follow | Same final state; no duplicate row or inflated count |
| Excessive writes/uploads | `429 TOO_MANY_REQUESTS`; use existing retry guidance |

The limits above belong in C02's validation work and C03's OpenAPI. No server implementation or production availability is implied by this document.

## 6. Android confirmation outcome

Android accepted server ownership of posts, comments, counts, and interaction flags. Its requested additions are now part of the C01 baseline: nullable avatar, readable profile follow state, own published-post list, topic objects, multiple ordered images, nested replies with parent attribution and tombstones, public-post-only reposts, and bearer-protected image downloads. Android will replace `CommunityFeedCatalog` and `CommunityPostUiStateStore` during integration and hide the comment repost icon. C02 may use this contract for schema design; C03 must translate the concrete shapes and limits into OpenAPI before client integration. Any later change to these choices requires an explicit contract update.
