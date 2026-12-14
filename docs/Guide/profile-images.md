# Avatar and Profile Cover

Each reader account can have one avatar and one profile cover. The server stores both, returns a link to each in every user and author object, and keeps the images until the reader replaces or removes them.

## Where the links appear

| Response | Fields |
| --- | --- |
| `POST /auth/register`, `POST /auth/login`, `GET /auth/me` | `avatar_url`, `cover_url` |
| `GET /community/users/{user}` (profile) | `avatar_url`, `cover_url` |
| Post `author`, comment `author` and `reply_to_author`, notification `actor` | `avatar_url` |

Both fields are `null` until the reader uploads an image. Show a default avatar or cover when they are `null`.

## Upload or replace an image

```http
POST /api/v1/me/avatar
Authorization: Bearer <access-token>
Content-Type: multipart/form-data
```

Use `POST /api/v1/me/cover` the same way for the profile cover.

Send one file in the `image` field:

| Rule | Value |
| --- | --- |
| Formats | JPEG, PNG, or WebP |
| Maximum size | 5 MB |
| Maximum dimensions | 8000 × 8000 pixels |
| Rate limit | 10 uploads per minute per user, shared by avatar and cover |

Use `POST`, not `PUT` or `PATCH`: a multipart body sent with `PUT` is not read.

Example:

```bash
curl --request POST \
  --url "https://api.example.com/api/v1/me/avatar" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer <access-token>" \
  --form "image=@avatar.jpg"
```

The response is `200` with the updated user, in the same shape as `GET /auth/me`:

```json
{
  "data": {
    "id": 7,
    "full_name": "Nguyen Van An",
    "username": "reader.one",
    "birth_date": "1990-06-15",
    "phone_number": "+84901234567",
    "email": "reader@example.com",
    "role": "reader",
    "membership": "standard",
    "avatar_url": "https://api.example.com/api/v1/users/7/avatar?v=10e46d18&signature=3f1c9a...",
    "cover_url": null
  }
}
```

Replace the image shown in the app with the new `avatar_url` or `cover_url` from this response. The previous image is deleted by the server once the new one is saved. If the upload fails, the previous image stays unchanged.

## Remove an image

```http
DELETE /api/v1/me/avatar
Authorization: Bearer <access-token>
```

Use `DELETE /api/v1/me/cover` for the cover. The response is `204 No Content`, even when there was no image. Afterwards the field is `null`; show the default image.

## Load an image

`avatar_url` and `cover_url` are public signed URLs. Load them directly in an image loader such as Coil or Glide, **without** the bearer token. Use the URL exactly as returned, because changing any query parameter invalidates the signature.

The link is built to be stable:

- It does not expire.
- It stays the same until the reader uploads a new image. A new upload produces a new link, so the app never keeps showing a replaced image.
- It keeps working when the server's domain changes, because the signature covers only the path and query. If the app stored links with an old domain, keep the path and query and replace only the scheme and host with the current API host, or refresh the user data from the API.

The response is cacheable for 24 hours (`Cache-Control: private, max-age=86400`), so cache images by their URL.

## Durability

The server keeps image files on its own storage and records them in the user's account. Restarting the server or changing its domain does not remove or change any image. An image is deleted only when its owner uploads a replacement or calls `DELETE`.

## Errors

| Situation | Response |
| --- | --- |
| Missing or invalid bearer token on upload or delete | `401 UNAUTHENTICATED` |
| Missing file, unsupported format, too large, or too many pixels | `422 VALIDATION_ERROR` with `fields.image` |
| More than 10 uploads in a minute | `429 TOO_MANY_REQUESTS`; honor `Retry-After` |
| Image link was edited or its signature is missing | `403 INVALID_MEDIA_SIGNATURE`; refresh the user data and use the new link |
| Image was removed or replaced | `404 NOT_FOUND`; refresh the user data |

## Android checklist

1. Read `avatar_url` and `cover_url` from `GET /auth/me` after login, and `avatar_url` from every author object.
2. Show the default image when a field is `null`.
3. Load image URLs without the `Authorization` header.
4. Upload with `POST` multipart and the `image` field, then use the URLs from the response.
5. On `403` or `404` when loading an image, refresh the user or list data once instead of retrying the same URL.
