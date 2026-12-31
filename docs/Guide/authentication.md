# Authentication

Tang Kinh Cac uses bearer tokens for authenticated API access. Tokens are opaque: clients must not parse them or depend on their internal format.

## Register a reader account

```http
POST /api/v1/auth/register
```

Request:

```json
{
  "full_name": "Nguyen Van An",
  "username": "reader.one",
  "birth_date": "1990-06-15",
  "phone_number": "+84901234567",
  "email": "reader@example.com",
  "password": "correct-horse-battery-staple",
  "password_confirmation": "correct-horse-battery-staple"
}
```

```bash
curl --request POST \
  --url "https://api.example.com/api/v1/auth/register" \
  --header "Accept: application/json" \
  --header "Content-Type: application/json" \
  --data '{
    "full_name": "Nguyen Van An",
    "username": "reader.one",
    "birth_date": "1990-06-15",
    "phone_number": "+84901234567",
    "email": "reader@example.com",
    "password": "correct-horse-battery-staple",
    "password_confirmation": "correct-horse-battery-staple"
  }'
```

Successful response: `201 Created`

```json
{
  "data": {
    "user": {
      "id": 1,
      "full_name": "Nguyen Van An",
      "username": "reader.one",
      "birth_date": "1990-06-15",
      "phone_number": "+84901234567",
      "email": "reader@example.com",
      "role": "reader",
      "membership": "standard",
      "avatar_url": null,
      "cover_url": null
    }
  }
}
```

Registration creates the account but does not log the user in and does not return a token. Call the login endpoint afterward.

### Registration rules

| Field | Rules |
| --- | --- |
| `full_name` | Required string, 2–100 characters after trimming |
| `username` | Required, 4–20 characters; letters, digits, `.` and `_` only |
| `birth_date` | Required `YYYY-MM-DD` date; cannot be in the future |
| `phone_number` | Required; optional leading `+`, followed by 9–15 digits after normalization |
| `email` | Required valid email, maximum 255 characters |
| `password` | Required string, 8–128 characters |
| `password_confirmation` | Must match `password` |

Email addresses are normalized to lowercase. Usernames are checked for uniqueness without case differences. Spaces and common punctuation are removed from phone numbers before validation.

Possible conflicts:

- `409 EMAIL_ALREADY_USED`
- `409 USERNAME_ALREADY_USED`

## Log in

```http
POST /api/v1/auth/login
```

Request:

```json
{
  "email": "reader@example.com",
  "password": "correct-horse-battery-staple",
  "device_name": "Pixel 9"
}
```

Successful response: `200 OK`

```json
{
  "data": {
    "token": "1|plain-text-token-returned-once",
    "token_type": "Bearer",
    "user": {
      "id": 1,
      "full_name": "Nguyen Van An",
      "username": "reader.one",
      "birth_date": "1990-06-15",
      "phone_number": "+84901234567",
      "email": "reader@example.com",
      "role": "reader",
      "membership": "standard",
      "avatar_url": null,
      "cover_url": null
    }
  }
}
```

The plain-text token is returned only when it is issued. Store it in platform-provided secure storage. Do not store it in plain-text preferences, source code, crash reports, or logs.

Invalid credentials return the same `401 INVALID_CREDENTIALS` response whether the email is unknown or the password is incorrect.

## Sign in with Google or Facebook

```http
POST /api/v1/auth/social/{provider}
```

`provider` is `google` or `facebook`. Request:

```json
{
  "token": "<provider token>",
  "device_name": "Pixel 9"
}
```

| Provider | `token` |
| --- | --- |
| `google` | The **ID token** from Sign in with Google. Request it with the service's Web client ID as `serverClientId`. |
| `facebook` | The user **access token** from Facebook Login, with the `public_profile` and `email` permissions. |

The response is the same `200 OK` token response as [Log in](#log-in). There is no separate registration step:

- The first sign-in creates a `reader` account without a password. Later sign-ins return the same account.
- A Google account whose email is verified signs into the existing account with that email, if there is one.
- A Facebook account always has its own account, even if its email matches another account. Its `email` is `null`.

Accounts created this way return `null` for `birth_date` and `phone_number`, and Facebook accounts also for `email`. Handle these fields as optional. Such an account cannot use password login.

Your app keeps only the public Google client ID and Facebook App ID. The Facebook App Secret belongs to the service and must never be shipped in the app.

| Situation | Response |
| --- | --- |
| Token is invalid, expired, or issued to another app | `401 INVALID_SOCIAL_TOKEN` |
| Provider is unknown | `404 NOT_FOUND` |
| `token` or `device_name` is missing | `422 VALIDATION_ERROR` |
| The provider cannot be reached, or its sign-in is not enabled | `503 SOCIAL_PROVIDER_UNAVAILABLE` |

## Send the token

```http
Authorization: Bearer 1|plain-text-token-returned-once
```

Example:

```bash
curl --request GET \
  --url "https://api.example.com/api/v1/auth/me" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer <access-token>"
```

## Get the current user

```http
GET /api/v1/auth/me
Authorization: Bearer <access-token>
```

The response contains the same user shape shown in the login response.

There are three kinds of account. `role` is `reader` for members and `admin` for staff. Members are either standard or VIP, shown by `membership`. Admin accounts are reserved for a separate admin interface; registration always creates a `reader`.

`membership` is `standard` or `vip`. Check this field to decide whether to offer a VIP content action. The server checks membership again when a client requests an EPUB or audiobook; the client-side check does not grant access. New accounts start as `standard`, and registration cannot assign VIP membership.

## Avatar and profile cover

`avatar_url` and `cover_url` are `null` until the user uploads an image; show a default image when they are `null`. They are public signed URLs: load them without the bearer token. See [Avatar and profile cover](profile-images.md) for uploading, removing, and loading images.

## Log out

```http
POST /api/v1/auth/logout
Authorization: Bearer <access-token>
```

Successful response: `204 No Content`

Logout revokes only the token used for that request. Tokens issued to other devices remain valid.

After logout, delete the local token even if the client does not plan to make another request.

## Rate limiting

Registration, login, and Google or Facebook sign-in are rate-limited. A limited request returns `429 TOO_MANY_REQUESTS`. Clients should stop immediate retries, honor the `Retry-After` header when present, and let the user try again later.
