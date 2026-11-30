# Community Services Implementation Plan

- **Plan status:** Proposed, urgent
- **Plan date:** 2026-11-30
- **Target start:** 2026-11-30
- **Target release candidate:** 2026-12-14 (15 calendar days, inclusive)
- **Source documents:** `implementation_plan.md`, `specification.md`, `laravel_backend_architecture.md`, `Guide/conventions-and-errors.md`, `openapi/openapi.yaml`, and the Android team's community gap report

## 1. Executive Summary

| Field | Value |
| --- | --- |
| Goal | Make the server the source of truth for community posts, images, comments, reactions, reposts, saves, follows, feeds, discovery, and in-app notifications. |
| Starting point | Existing Sanctum authentication, user identity, book catalog, `/api/v1` conventions, PostgreSQL, and private storage. No community API is implemented yet. |
| Delivery strategy | Agree on the Android contract first, then deliver small database-to-API slices with authorization, tests, OpenAPI, and Android checks at each gate. |
| Timeline | 15 calendar days, 2026-11-30 through 2026-12-14. |
| Baseline capacity | One dedicated backend developer, with an Android integrator available at each contract gate and a reviewer/QA available in the final three days. |
| Release condition | Android can replace its community mock data and local interaction state with server responses; all listed acceptance checks pass. |

This is an extension to the existing API, not a claim that community is already supported by the v1 specification or Guide. The 15-day target assumes timely Android contract feedback and no new product requirements after the first gate. It is a release-candidate target, not a production deployment date.

## 2. Scope and Priorities

### Must Have — 15-day release candidate

- Authenticated post creation, drafts, editing, deletion, public/private visibility, optional book association, and attached images.
- Public feed, followed-user feed, own public/private published posts, author profile posts, saved posts, post detail, and paginated comments with nested replies.
- Server-owned like/unlike for posts and comments, save/unsave, repost/cancel repost, and follow/unfollow.
- Server-computed counts and viewer flags such as `is_liked`, `is_saved`, `is_reposted`, and `is_following`.
- Search for public posts, basic topic tags, and a public discovery feed.
- Persisted in-app notifications for relevant interactions, with list and mark-as-read operations.
- PostgreSQL migrations, constraints and indexes; private image storage; authorization and abuse limits; PHPUnit feature tests; OpenAPI and Guide updates.

### Explicit limits for this release

- Existing book, EPUB, audio, authentication, and VIP contracts remain compatible.
- Community access uses an authenticated account. A private post is visible only to its author; following someone does not grant access to private posts.
- A draft is visible and editable only by its author and never appears in feeds, search, counts, or notifications.
- Reposting is available only for a published public post and changes its count/viewer flag; it does not create a separate feed item in this release.
- Notifications are persisted and fetched by polling. Push notifications, WebSockets, and email are outside this deadline.
- Topics are tags on posts, not a separate editorial or moderation system.
- Nested replies are fetched one direct-reply page at a time; no endpoint returns an entire conversation tree. No comment repost, image editing, video, reporting/moderation dashboard, or recommendation engine in this release.

Any Android screen that needs a behavior beyond these limits must be raised at the Day 1 contract review. If it cannot fit the deadline, record it as a follow-up instead of silently changing the API contract.

## 3. Team Allocation

| Role | Primary responsibilities | Planned load |
| --- | --- | --- |
| Backend owner | Contract, migrations, endpoints, storage, authorization, tests, OpenAPI, operations | Full time, Days 1–15 |
| Android integrator | Confirm fields, consume each released slice, replace mock/local state, report mismatches | Daily feedback; focused checks on Days 3, 6, 9, 12, 15 |
| Reviewer / QA | Security and visibility review, acceptance matrix, clean migration, release decision | Focused review on Days 3, 9, 13–15 |

The Android integration work is a dependency, not optional polish: a server-only green test suite does not prove that the current screens can use the contract.

## 4. Delivery Principles and Proposed Contract

1. **Preserve API conventions.** Use `/api/v1`, bearer authentication, `snake_case`, the existing `data`/`meta` success envelopes, safe error codes, request IDs, and bounded pagination.
2. **Derive the actor from the token.** Never accept an `author_id`, `user_id`, or interaction count from Android as authority.
3. **Apply visibility to every read path.** Feed, search, detail, book association, repost, comments, image download, and notifications must not expose a private or draft post to another user.
4. **Keep writes idempotent where practical.** Unique actor/target constraints prevent duplicate likes, saves, reposts, and follows; repeated toggle requests must have a documented outcome.
5. **Return usable state.** Post and comment resources include stable IDs, author summaries, timestamps, counts, and the current viewer's flags. The client may cache them but must refresh from the server after login or on another device.
6. **Keep media private.** Validate image type and size, store outside the public web root, and return authorized image URLs rather than filesystem paths.

The following endpoint names are **proposed**, not yet implemented. Freeze exact request and response shapes with Android on Day 1, then publish them in OpenAPI before Android replaces its mocks.

| Capability | Proposed `/api/v1` endpoints |
| --- | --- |
| Posts and drafts | `GET/POST /community/posts`, `GET/PATCH/DELETE /community/posts/{post}`, `GET /community/me/posts`, `GET /community/me/drafts` |
| Post images | `POST /community/post-images`, `DELETE /community/post-images/{image}` for unattached uploads, `GET /community/post-images/{image}/download` (authorized); ordered image IDs on post create/update |
| Feeds and discovery | `GET /community/following-feed`, `GET /community/discover`, `GET /community/users/{user}`, `GET /community/users/{user}/posts` |
| Comments and replies | `GET/POST /community/posts/{post}/comments`, `GET /community/comments/{comment}/replies`, `PATCH/DELETE /community/comments/{comment}`; `parent_id` may identify any live comment in the same post |
| Reactions and saves | `PUT/DELETE /community/posts/{post}/like`, `PUT/DELETE /community/comments/{comment}/like`, `PUT/DELETE /community/posts/{post}/save` |
| Reposts and follows | `PUT/DELETE /community/posts/{post}/repost`, `PUT/DELETE /community/users/{user}/follow` |
| Search and topics | `GET /community/search?q=...`, `GET /community/topics`, `GET /community/topics/{topic}/posts` |
| Notifications | `GET /community/notifications`, `PATCH /community/notifications/{notification}/read`, `POST /community/notifications/read-all` |

Use book IDs or slugs already accepted by the catalog contract for an optional post association, but reject missing or unpublished books. Decide the exact field with Android at the contract gate. Define empty states, sorting, page size limits, upload limits, error codes, and whether deleting a post cascades or hides its interactions in that same gate.

## 5. Phase Breakdown

### Phase 1: Contract and Data Foundation — Days 1–3, Nov 30–Dec 2

**Milestone C1: Android-approved community contract — Dec 2**

| ID | Task | Owner | Depends on | Deadline |
| --- | --- | --- | --- | --- |
| C01 | Walk through actual Android community screens and map every action to fields, states, and API calls. Freeze the minimal request/response examples. | Backend + Android | — | Day 1 |
| C02 | Define post, image, comment, reaction, save, repost, follow, topic, and notification schema; add uniqueness, foreign keys, indexes, and explicit delete behavior. | Backend | C01 | Day 2 |
| C03 | Add factories, visibility rules, and migration tests on a clean PostgreSQL test database. Create the OpenAPI skeleton and error-code list. | Backend | C02 | Day 3 |

**Exit criteria:** Android agrees to the post/comment resource shape; migrations run cleanly; duplicate interactions and invalid relationships are rejected; private/draft visibility rules are written down.

The Android-reviewed C01 contract is in [community_api_contract.md](community_api_contract.md). C02 must use its confirmed resource shapes, nested-reply rules, and validation limits.

### Phase 2: Posts and Images — Days 4–6, Dec 3–5

**Milestone C2: Server-owned post content — Dec 5**

| ID | Task | Owner | Depends on | Deadline |
| --- | --- | --- | --- | --- |
| C04 | Implement create, edit, delete, draft/publish, own drafts, public feed, author feed, and detail with optional book association. | Backend | C1 | Day 5 |
| C05 | Implement validated image upload, ownership, post attachment, private download, and orphan cleanup. | Backend | C04 | Day 6 |
| C06 | Cover authorization, visibility, validation, pagination, image access, and post lifecycle in feature tests; publish matching OpenAPI and Android examples. | Backend + Android | C04–C05 | Day 6 |

**Exit criteria:** Android can create a draft, publish a post with an image, list it, open it, edit it, and delete it. Another account cannot read a private post or fetch its image.

### Phase 3: Comments and Interactions — Days 7–9, Dec 6–8

**Milestone C3: Persistent engagement — Dec 8**

| ID | Task | Owner | Depends on | Deadline |
| --- | --- | --- | --- | --- |
| C07 | Add paginated comments, nested direct-reply pages, author edit/delete, deleted-comment tombstones, and post/comment counts. | Backend | C2 | Day 7 |
| C08 | Add post/comment like, post save, and repost endpoints with server-computed counts and viewer flags. | Backend | C07 | Day 8 |
| C09 | Add saved-post list, idempotency/duplicate tests, concurrent-write constraint checks, OpenAPI examples, and Android integration checks. | Backend + Android | C08 | Day 9 |

**Exit criteria:** Engagement survives app restart and login on another device. Repeated writes do not inflate counts; deleted or hidden content cannot be interacted with; only the comment author can edit/delete it.

### Phase 4: Social Feeds, Search, and Notifications — Days 10–12, Dec 9–11

**Milestone C4: Discoverable community — Dec 11**

| ID | Task | Owner | Depends on | Deadline |
| --- | --- | --- | --- | --- |
| C10 | Add follow/unfollow, following feed, public discovery ordering, and author profile counts. | Backend | C3 | Day 10 |
| C11 | Add bounded public-post search and topic tags/filters, reusing the project's proven text-search approach where appropriate. | Backend | C10 | Day 11 |
| C12 | Add persisted in-app notifications for comments, replies, likes, reposts, and follows; list and mark-as-read APIs. | Backend | C10–C11 | Day 12 |

**Exit criteria:** Following changes the feed; search and topics return only public published posts; notification reads are owner-only; Android can display unread state without keeping it only in device memory.

### Phase 5: Integration and Release Candidate — Days 13–15, Dec 12–14

**Milestone C5: Community release candidate — Dec 14**

| ID | Task | Owner | Depends on | Deadline |
| --- | --- | --- | --- | --- |
| C13 | Reconcile every endpoint, schema, status, error code, and example with OpenAPI and a new customer-facing Guide section. | Backend | C2–C4 | Day 13 |
| C14 | Run the full PostgreSQL test suite, formatting and analysis; review privacy, abuse limits, upload handling, query counts, indexes, and migration safety. | Backend + QA | C13 | Day 14 |
| C15 | Exercise the current Android screens against a seeded test instance with two accounts; fix contract defects and record release evidence and known limits. | Backend + Android + QA | C14 | Day 15 |

**Exit criteria:** All community actions named in the Must Have list have working API calls and matching OpenAPI, tests, and Android smoke evidence; no critical/high authorization or data-leak defect remains.

## 6. Dependency Graph

```text
Android screen/contract review
  -> schema + visibility rules
  -> posts + images
  -> comments + interactions
  -> follows + feeds + search/topics
  -> notifications
  -> full contract review + Android smoke test + release candidate
```

Posts and image authorization sit on the critical path. Android can start mapping resources once C1 is approved; it need not wait for notifications to begin replacing mock post data.

## 7. Milestone Timeline

| Days | Dates | Focus | Deliverable |
| --- | --- | --- | --- |
| 1–3 | Nov 30–Dec 2 | Contract and data | Agreed DTOs, migrations, visibility tests |
| 4–6 | Dec 3–5 | Posts and images | Real post lifecycle and authorized images |
| 7–9 | Dec 6–8 | Comments and interactions | Persistent comments, likes, saves, reposts |
| 10–12 | Dec 9–11 | Social and discovery | Follows, feeds, topics, search, notifications |
| 13–15 | Dec 12–14 | Acceptance | OpenAPI/Guide, security review, Android smoke, release candidate |

These are **calendar days** and include weekends. The baseline requires work and prompt integration feedback across those days. If staffing is limited to ordinary weekdays, the stated full scope is not credible by Dec 14; reduce scope through explicit product approval or move the date.

## 8. Verification Strategy

### Automated checks on every slice

- Feature tests for success, missing/revoked token, validation errors, ownership, visibility, deleted targets, and stable response envelopes.
- Database tests for foreign keys, duplicate likes/saves/reposts/follows, and migration from an empty PostgreSQL database.
- Image tests for MIME/type/size rejection, authorization, missing files, and no path disclosure.
- Pagination, deterministic ordering, count accuracy, and reasonable query count on populated feeds.
- Formatter, static analysis, and relevant test suites on each completed slice; full suite at C5.

### Cross-account acceptance matrix

Use at least two reader accounts and a book from the existing catalog. Prove: the author can create/edit/delete and see drafts/private content; another user sees public published content only; another user cannot fetch private images or modify content; both users see accurate counts and viewer flags after repeated interactions and fresh login; following, saving, reposting, searching, and notification read state survive a new device/session.

### Phase-gate evidence

- C1: approved Android field and endpoint examples.
- C2–C4: passing endpoint tests, matching OpenAPI operations, and Android checks against real responses.
- C5: full quality-command output, two-account Android smoke results, and a list of any deferred behavior.

## 9. Risks and Mitigations

| Risk | Impact | Mitigation / trigger |
| --- | --- | --- |
| 15 calendar days with one backend developer leaves little margin | Late or partial delivery | Lock the contract on Day 1; make each slice shippable; reserve Days 13–15 for integration and fixes. Escalate new requirements immediately. |
| Android mock models differ from server resources | Screen integration stalls | Review real screen states on Day 1 and verify DTOs at every milestone. |
| Private/draft content leaks through feeds, images, replies, search, or reposts | Severe privacy defect | Centralize post visibility checks and test every read path with two accounts. |
| Duplicate or simultaneous interaction writes inflate counts | Wrong user-visible numbers | Add unique actor/target constraints and derive counts from persisted records. |
| Image uploads consume storage or accept unsafe files | Abuse and operational cost | Limit size/count/type, use private storage, authorize downloads, and clean up unused uploads. |
| Feed/search queries slow as content grows | Poor app experience | Bound page size, index common filters/sorts, inspect query counts and representative data before C5. |
| Notifications leak private content or create excessive writes | Privacy or load defect | Store minimal event data, check current visibility when resolving targets, and test recipient ownership. |
| Old v1 documentation says community is out of scope | Client confusion | Publish this as a separately planned extension; update OpenAPI and Guide only as endpoints ship. |

## 10. Definition of Done

A task is done only when its migration/model behavior, endpoint, authorization, validation, failure cases, feature tests, and OpenAPI example agree. A milestone is done only when Android can consume its real response and the exit criteria pass. The release candidate is done only when the complete acceptance matrix passes, existing API tests remain green, and the project owner records any remaining limits.

## 11. Change Control

- The Day 1 contract and the Must Have list are the 15-day scope baseline.
- Any new screen behavior or field with migration/authorization impact needs an explicit schedule and scope decision before implementation.
- Compatible optional fields may extend `/api/v1` only with OpenAPI and test updates; breaking existing responses require a separately agreed versioned contract.
- Do not hide unfinished behavior behind client-side mock counts or local-only interaction state at release.
