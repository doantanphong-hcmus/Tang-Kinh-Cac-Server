# Community

The community service lets readers publish short posts, attach images, discuss them in threaded comments, react, follow other readers, and receive in-app notifications.

All community endpoints require a bearer token and use the base path `/api/v1/community`. Community access is the same for standard and VIP accounts.

## Visibility rules

- A post is either a `draft` or `published`, and either `public` or `private`.
- Feeds, search, topic lists, author lists, and other readers only see **published public** posts.
- Drafts and private posts are visible only to their author. Following an author does not give access to their private posts.
- A post, comment, or image the current user cannot see returns `404 NOT_FOUND`, the same as a missing one.
- Counts (`like_count`, `comment_count`, `repost_count`, `reply_count`, `follower_count`, `following_count`) and viewer flags (`is_liked`, `is_saved`, `is_reposted`, `is_following`) are computed by the server. Display the values from the latest response; do not keep your own counters as the final state.

## Lists and ordering

Every community list uses the standard collection envelope with `meta` and accepts:

| Parameter | Description | Default |
| --- | --- | --- |
| `page` | Page number, starting at 1 | `1` |
| `per_page` | Page size from 1 through 50 | `20` |

Lists are ordered newest first by publish time, with ties broken by descending ID. Exceptions: drafts are ordered by creation time, saved posts by the time they were saved, and replies oldest first.

## Post resource

```json
{
  "data": {
    "id": 42,
    "author": { "id": 7, "username": "reader.one", "full_name": "Nguyen Van An", "avatar_url": null },
    "status": "published",
    "visibility": "public",
    "body": "A passage worth discussing.",
    "book": { "id": 12, "slug": "truyen-kieu", "title": "Truyện Kiều" },
    "topics": [{ "slug": "poetry", "name": "Poetry" }],
    "images": [{ "id": 9, "url": "https://api.example.com/api/v1/community/post-images/9/download" }],
    "like_count": 3,
    "comment_count": 2,
    "repost_count": 1,
    "is_liked": true,
    "is_saved": false,
    "is_reposted": false,
    "created_at": "2026-11-30T08:00:00Z",
    "updated_at": "2026-11-30T08:00:00Z"
  }
}
```

`avatar_url` is nullable; show a default avatar when it is `null`. It is a public signed URL, so load it without the bearer token. Profiles also include `cover_url`. Users upload both through `/me/avatar` and `/me/cover`; see [Avatar and profile cover](profile-images.md). `book` is `null` when the post does not reference a book.

## Feeds and discovery

| Method | Path | Returns |
| --- | --- | --- |
| `GET` | `/community/posts` | Public feed |
| `GET` | `/community/discover` | Discovery feed; currently the same order as the public feed |
| `GET` | `/community/following-feed` | Public posts by authors the current user follows |
| `GET` | `/community/search?q=...` | Public posts whose text matches `q` |
| `GET` | `/community/topics` | All topics, ordered by name (not paginated) |
| `GET` | `/community/topics/{topic}/posts` | Public posts tagged with a topic slug |
| `GET` | `/community/users/{user}/posts` | Public posts by one author |
| `GET` | `/community/me/posts` | The current user's published posts, public and private |
| `GET` | `/community/me/drafts` | The current user's drafts |
| `GET` | `/community/me/saved-posts` | Posts the current user saved and can still see |

Search is case-insensitive and accent-insensitive, so `truyen kieu` matches `Truyện Kiều`. `q` is required and must be 2–100 characters, otherwise the response is `422 VALIDATION_ERROR`. An unknown topic slug returns `404 NOT_FOUND`.

`GET /community/topics` returns:

```json
{ "data": [{ "slug": "poetry", "name": "Poetry" }] }
```

Topics are managed by the service. Use the `slug` values from this endpoint when writing posts.

## Write posts

```http
POST /api/v1/community/posts
Authorization: Bearer <access-token>
Content-Type: application/json
```

```json
{
  "status": "published",
  "visibility": "public",
  "body": "A passage worth discussing.",
  "book_id": 12,
  "topic_slugs": ["poetry"],
  "image_ids": [9, 10]
}
```

All fields are optional. A new post defaults to a public draft. The response is `201` with the post resource.

| Field | Rules |
| --- | --- |
| `status` | `draft` or `published`. A published post cannot return to `draft`. |
| `visibility` | `public` or `private` |
| `body` | Up to 5,000 characters; surrounding whitespace is trimmed. A published post needs a body or at least one image. |
| `book_id` | A published catalog book, or `null`. An unknown or unpublished book returns `404 BOOK_NOT_FOUND`. |
| `topic_slugs` | Up to 3 distinct existing topic slugs. Sending the field replaces the post's topics. |
| `image_ids` | Up to 5 of your own uploaded images, in display order. Sending the field replaces the post's images. |

Other operations:

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/community/posts/{post}` | `200` post visible to the current user |
| `PATCH` | `/community/posts/{post}` | `200` updated post; same fields as create; author only (`403 FORBIDDEN` otherwise) |
| `DELETE` | `/community/posts/{post}` | `204`; author only. Deletes its comments, reactions, and images |

## Images

Upload images first, then attach them to a post with `image_ids`.

```http
POST /api/v1/community/post-images
Authorization: Bearer <access-token>
Content-Type: multipart/form-data
```

Send one file in the `image` field: JPEG, PNG, or WebP, at most 5 MiB and 8000×8000 pixels. The response is `201`:

```json
{
  "data": {
    "id": 9,
    "url": "https://api.example.com/api/v1/community/post-images/9/download",
    "mime_type": "image/jpeg"
  }
}
```

- `GET /community/post-images/{image}/download` returns the image bytes. It requires the same bearer token; the URL is not public.
- `DELETE /community/post-images/{image}` removes one of your unattached images and returns `204`. An image already attached to a post returns `409 CONFLICT`; remove it from the post with `PATCH` first.
- Uploads that are not attached to a post within 24 hours are deleted automatically.
- You can hold at most 20 unattached images. Further uploads return `422 VALIDATION_ERROR` on `image` until you attach or delete some.

## Comments

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/community/posts/{post}/comments` | Top-level comments, newest first, each with up to 3 earliest replies |
| `GET` | `/community/comments/{comment}/replies` | All direct replies, oldest first |
| `POST` | `/community/posts/{post}/comments` | `201` new comment |
| `PATCH` | `/community/comments/{comment}` | `200` edited comment; author only |
| `DELETE` | `/community/comments/{comment}` | `204`; author only |

Write body:

```json
{ "body": "I agree with this reading.", "parent_id": 80 }
```

`body` is 1–2,000 characters. Omit `parent_id` or send `null` for a top-level comment; to reply, send the ID of a live comment on the same post. Comments can only be added to published posts.

Comment resource:

```json
{
  "data": {
    "id": 81,
    "post_id": 42,
    "parent_id": 80,
    "reply_to_author": { "id": 7, "username": "reader.one", "full_name": "Nguyen Van An", "avatar_url": null },
    "author": { "id": 8, "username": "second.reader", "full_name": "Second Reader", "avatar_url": null },
    "body": "I agree with this reading.",
    "is_deleted": false,
    "like_count": 0,
    "reply_count": 0,
    "replies": [],
    "is_liked": false,
    "created_at": "2026-11-30T08:05:00Z",
    "updated_at": "2026-11-30T08:05:00Z"
  }
}
```

When a comment that has replies is deleted, it stays in the thread as a placeholder with `is_deleted: true` and `body`, `author`, and `reply_to_author` set to `null`. Display it as a deleted comment and keep its replies reachable. A deleted comment cannot be edited, liked, or replied to.

## Reactions

All reaction endpoints are idempotent: repeating a request leaves the same state and returns `200` with the updated resource.

| Method | Path | Effect |
| --- | --- | --- |
| `PUT` / `DELETE` | `/community/posts/{post}/like` | Like / unlike a post |
| `PUT` / `DELETE` | `/community/posts/{post}/save` | Save / unsave a post |
| `PUT` / `DELETE` | `/community/posts/{post}/repost` | Repost / cancel a repost |
| `PUT` / `DELETE` | `/community/comments/{comment}/like` | Like / unlike a comment |

Only published public posts can be reposted; other posts return `422 VALIDATION_ERROR`. A `DELETE` always clears your own reaction, even when the post is no longer visible and the response is `404`.

## Profiles and follows

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/community/users/{user}` | Author profile |
| `PUT` | `/community/users/{user}/follow` | Follow (idempotent); returns the profile |
| `DELETE` | `/community/users/{user}/follow` | Unfollow (idempotent); returns the profile |

```json
{
  "data": {
    "id": 7,
    "username": "reader.one",
    "full_name": "Nguyen Van An",
    "avatar_url": null,
    "cover_url": null,
    "follower_count": 12,
    "following_count": 3,
    "is_following": true
  }
}
```

Following yourself returns `422 VALIDATION_ERROR`.

## Notifications

The service records a notification when someone comments on your post, replies to your comment, likes your post or comment, reposts your post, or follows you. You are never notified of your own actions, and repeating an idempotent reaction does not create a duplicate.

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/community/notifications` | Your notifications, newest first |
| `PATCH` | `/community/notifications/{notification}/read` | `200` the notification with `read_at` set |
| `POST` | `/community/notifications/read-all` | `200` `{ "data": { "updated_count": 3 } }` |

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

`type` is one of `comment`, `reply`, `post_like`, `comment_like`, `repost`, or `follow`. An unread notification has `read_at: null`; read state is stored on the server, so it is the same on every device.

When the target post or comment is deleted or no longer visible to you, the notification stays in the list with `is_available: false` and `post_id` and `comment_id` set to `null`. Disable navigation for it. `actor` is `null` if the acting account no longer exists.

Only the recipient can see or mark a notification; any other account receives `404 NOT_FOUND`.

## Rate limits

| Operation | Limit per user |
| --- | --- |
| Image upload | 10 per minute |
| Other community writes (create, edit, delete, reactions, follows, mark-as-read) | 30 per minute in total |

Exceeding a limit returns `429 TOO_MANY_REQUESTS`. Wait before retrying and honor `Retry-After` when present.

## Community errors

| Status | Code | When |
| --- | --- | --- |
| `401` | `UNAUTHENTICATED` | Missing, invalid, or revoked bearer token |
| `403` | `FORBIDDEN` | Editing or deleting another user's post or comment |
| `404` | `NOT_FOUND` | The post, comment, image, user, topic, or notification is missing or not visible to you |
| `404` | `BOOK_NOT_FOUND` | `book_id` references a missing or unpublished book |
| `409` | `CONFLICT` | Deleting an image that is attached to a post |
| `422` | `VALIDATION_ERROR` | Invalid fields; see `error.fields` |
| `429` | `TOO_MANY_REQUESTS` | Rate limit exceeded |
