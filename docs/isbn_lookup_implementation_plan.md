# Project Plan: ISBN Book Lookup with Gemini

- Plan status: Draft for approval
- Plan date: 2026-12-16
- Target: release candidate 2026-12-18 (3 working days)
- Source documents: client "ISBN lookup" feature spec v4 and LookupResult JSON Schema v4 (pasted 2026-12-16)
- Supersedes: the v3-based draft of this plan (reviews as `statement` objects, limiter counting every request)

## Changes from the v3 draft

| Area | v3 draft | v4 (this plan) |
| --- | --- | --- |
| Review shape | A `statement` with exactly one source and `basis=source_summary` | Its own `review` object: `text`, `content_type`, `scope`, `source_id` (one string), `original_language` (required, non-empty). No `basis`, no `translated` |
| Review checks | Source kind is a review kind | Same, plus: `verbatim` and `abridged` need `original_language = vi`; `translated` and `translated_abridged` need a language other than `vi` |
| Statement checks | — | `translated = true` with `original_language = vi` is rejected |
| Rate limit | `throttle` middleware, counts every request | Counts only accepted lookups (valid ISBN), as the spec says: limiter hit in the controller after validation |
| Prompt | Spec v3 §7 | Spec v4 §7 |
| Guide | Attribution line only | Content labels (`Trích nguyên văn`, `Đã rút gọn`, `Bản dịch`, `Đã dịch và rút gọn`), label + attribution format, tunnel 100 s ceiling |
| Unchanged | | Any public website, `site_name`, at most 4 reviews, every citation must match resolved grounding, 502 when a needed target does not resolve |

## Context

The Android client wants to scan or type a book's ISBN and get a short Vietnamese profile of the book: metadata, an introduction, reviews, praise, criticism and edition notes. Each item must cite a real public source. Any website is allowed, but the citation must come from Gemini's own search evidence. Gemini with Google Search grounding does the research. The server owns the key, the fixed prompt and the schema. It also checks that every citation matches a URL the search actually returned. A wrong or unsupported answer must fail loudly (502). It must never come back as a fake `not_found`.

## 1. Executive Summary

| Field | Value |
| --- | --- |
| Goal | `POST /api/v1/books/isbn-lookup` returns a validated, cited `LookupResult` (schema v4) for a valid ISBN-10/13 |
| Scope | One stateless endpoint: ISBN validation, one Gemini call with Google Search, citation-redirect resolution, shape and semantic validation, error mapping, OpenAPI, guide, tests |
| Delivery strategy | Contract and validation first, tested against recorded and faked Gemini responses, then one live call to confirm field names |
| Timeline | Day 0 key setup → Day 1 contract and core → Day 2 Gemini and validation → Day 3 docs and live check |
| Baseline capacity | 1 backend developer (Claude) plus the project owner for the key and the live check |
| Release condition | All acceptance tests pass with `Http::fake`, at least one real lookup succeeds end to end, and OpenAPI matches the route |

## 2. Scope and Priorities

**Must have**

- ISBN-10/13 normalization and checksum (`978`/`979` only). Return `422 ISBN_INVALID` before any provider call.
- One Gemini `generateContent` call with `google_search` and the JSON schema (without `grounding`), the fixed Vietnamese prompt (spec §7), no retries, 45 s timeout and 55 s total deadline.
- Bounded redirect resolution of grounding chunk URLs (spec rules).
- Shape validation, plus every semantic rule in spec v4. Any violation means 502 for the whole result: no filtering and no repair.
- Errors: `ISBN_LOOKUP_INVALID_RESPONSE` 502, `ISBN_LOOKUP_UNAVAILABLE` 503, `ISBN_LOOKUP_TIMEOUT` 504, and 429 with `Retry-After`.
- `grounding.search_suggestions_html` copied unchanged from `searchEntryPoint.renderedContent`.
- OpenAPI path and schemas, `docs/Guide/isbn-lookup.md`, and a feature test per acceptance check.

**Should have**

- Short failure log lines that hold only a reason tag (`timeout`, `quota`, `bad_json`, `citation_mismatch`…). They never hold the ISBN, the prompt, the response, the URLs or the key.

**Won't have (this release)**

- DB tables, cache, scan history, queues or jobs.
- Client-supplied prompt, model or sources.
- Vertex AI, automatic retry or repair of a bad answer, or linking the result to our own catalog.

## 3. Decisions Required

| ID | Decision | Proposed default | Owner | Needed by |
| --- | --- | --- | --- | --- |
| D1 | Gemini model | `gemini-3.8-flash` (as the spec recommends; Preview), pinned through `GEMINI_MODEL` so it can switch to a stable Gemini 4 model without code changes | Project owner | Day 1 |
| D2 | How the 5/min limit counts | Only accepted lookups (valid ISBN), as spec §5 says. Laravel's existing `RateLimiter` with key `isbn-lookup:{user id}`, hit in the controller after validation and before Gemini. Its window is fixed (it starts at the first hit), not truly rolling: at a window edge a user can get up to 9 lookups within a few seconds. A true rolling window needs about 8 more lines (timestamps in cache) | Project owner | Day 1 |
| D3 | Cost ceiling | Free tier only (5,000 grounded search queries per month on Gemini 3+). No billing account linked for the demo | Project owner | Day 0 |

**Day 0 prerequisites**

| ID | Item | Owner |
| --- | --- | --- |
| P01 | Create a free Google AI Studio API key and put it in `.env` as `GEMINI_API_KEY` (never in git, chat or logs) | Project owner |
| P02 | One manual live call (curl against the key) to confirm the REST field names: `tools: [{google_search: {}}]`, `generationConfig.responseMimeType` / `responseJsonSchema`, and the shape of `groundingMetadata` and its redirect URIs. Record a sanitized response as the test fixture | Backend + Project owner |

## 4. Delivery Principles

- Follow the existing patterns:
  - work in Actions;
  - one exception class with named constructors, like `app/Exceptions/PurchaseRejected.php`, mapped in `app/Http/Responses/ApiErrorResponse.php`;
  - a FormRequest under `app/Http/Requests/Api/V1/`;
  - an invokable controller under `app/Http/Controllers/Api/V1/`.
- No new Composer dependency: use the Laravel `Http` client and the `Validator`.
- Treat Gemini output as untrusted input: validate everything and trust nothing.
- Never fail open: a provider or validation failure is never turned into `not_found`.
- Never expose the key, raw exceptions, raw provider output or private hosts in a response or log.

## 5. Design

### 5.1 Request flow

```text
POST /books/isbn-lookup {isbn}
 → auth:sanctum
 → IsbnLookupRequest: strip spaces/hyphens, upper X, length + checksum, 978/979  → 422 ISBN_INVALID (not counted)
 → RateLimiter isbn-lookup:{user}: 5 per 60 s → 429 + Retry-After (ThrottleRequestsException, existing mapping), no Gemini call
 → LookupBookByIsbn (deadline = start + 55 s)
     1. POST {base}/models/{model}:generateContent, header x-goog-api-key, timeout 45 s
        errors: cURL 28 → 504 · connect fail / 429 / 5xx / missing key / promptFeedback.blockReason / SAFETY → 503
                MAX_TOKENS / no text / bad JSON → 502
     2. ResolveCitationUrls(groundingChunks, budget = min(5 s, time left))
     3. ValidateIsbnLookupResult(decoded, normalized ISBN, resolved URLs)   → 502 on any violation
     4. add grounding.search_suggestions_html = searchEntryPoint.renderedContent ?? null
 → 200 {"data": LookupResult}
```

### 5.2 Citation redirect resolution (`app/Actions/Books/ResolveCitationUrls.php`)

- Start only from `groundingChunks[].web.uri`.
  - A URI that is not a `vertexaisearch.cloud.google.com` redirect is used as it is.
  - A redirect URI is followed hop by hop: `HEAD` first, with a `GET` fallback on 405/501 that reads headers only (streamed, body never read).
- Limits:
  - at most 5 redirects per chunk;
  - one shared 5 s budget for all chunks;
  - `allow_redirects=false`, no cookies, no auth headers.
- Every hop must be HTTPS. Its host's A and AAAA records must all be public: `filter_var` with `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`, plus loopback and link-local. The checked IP is pinned with `CURLOPT_RESOLVE` so DNS cannot change between the check and the request.
- The DNS lookup is a constructor-injected callable, so tests can stub it.
- A chunk that fails or runs out of budget is simply left unresolved. If a source cites it, validation fails with 502.
- `shortcut: chunks resolve one after another inside the 5 s budget; switch to Http::pool if real answers carry many redirect chunks.`

### 5.3 Validation (`app/Actions/Books/ValidateIsbnLookupResult.php`)

1. **Shape:** `Validator::make` checks:
   - required keys and nullability;
   - enums: `status`, `language`, `basis`, `scope`, `content_type`, `kind`, `review_coverage`;
   - `review` keys (`text`, `content_type`, `scope`, `source_id`, `original_language`) and `statement` keys (`text`, `basis`, `scope`, `source_ids`, `original_language`, `translated` boolean);
   - `input_isbn` regex;
   - array limits: reviews ≤ 4; praise, criticism and edition_notes ≤ 3 each; `source_ids` min 1 and distinct;
   - non-empty strings (including `site_name`), `url` starting with `https://`, `publication_year` integer.

   It also rejects unknown keys at every level, because the schema says `additionalProperties: false`. Gemini does not enforce `minLength`, `uniqueItems` or `maxItems`, so we check them here.
2. **Semantics:** every spec v4 rule:
   - `input_isbn` equals the normalized ISBN;
   - `not_found`: everything is empty or null, coverage is `not_applicable`, and limitations are non-empty;
   - `found`: `book` is set and coverage is not `not_applicable`;
   - coverage `none`: reviews, praise and criticism are empty, and there is a limitation. A found book with publisher metadata only is a valid `found` with coverage `none`, never `not_found`;
   - coverage `limited`: there is a limitation;
   - source ids are unique and every reference resolves;
   - each review's `source_id` resolves to a source of kind `editorial_review` or `reader_review`;
   - review language matches its label: `verbatim` and `abridged` need `original_language = vi`; `translated` and `translated_abridged` need a language other than `vi`;
   - a statement with `translated = true` must not have `original_language = vi`;
   - the server cannot check that `verbatim` text matches the page word for word, because reading page bodies is out of scope. This stays a prompt rule;
   - praise and criticism cite review kinds only;
   - edition notes have `scope=edition`.
3. **Provenance:**
   - No website allowlist: any public site is accepted, as long as it is grounded. Website membership alone never decides acceptance (spec v4 acceptance 9).
   - Safe URL: `https`, and the host is not `localhost` or a private or reserved IP literal.
   - The source URL equals a resolved chunk URL. Before comparing: lower-case the host, drop the fragment and trim a trailing `/`. A source whose target did not resolve fails the whole result with 502.

### 5.4 Prompt, schema and config

- `resources/isbn-lookup/prompt.txt` holds the fixed Vietnamese template from spec v4 §7, with `{normalized_isbn}` as the only placeholder.
- `resources/isbn-lookup/schema.json` holds the full schema v4. The action removes `grounding` before sending it to Gemini.
- `config/services.php` gains `gemini`:
  - `key` = `GEMINI_API_KEY`;
  - `model` = `GEMINI_MODEL` (default `gemini-3.8-flash`).
- The base URL, the 45 s timeout and the 55 s deadline are fixed by the spec, so they are constants in `LookupBookByIsbn`, not config.
- `.env.example` gets the two variables, with empty or default values.

### 5.5 Errors (`app/Exceptions/IsbnLookupFailed.php`)

Named constructors give the API code and status: `invalidIsbn()` 422, `invalidResponse(reason)` 502, `unavailable(reason)` 503, `timeout()` 504. One branch in `ApiErrorResponse` maps them. Messages are generic. `reason` is used only for the log tag and is never sent to the client.

## 6. Phase Breakdown

### Day 1 — Contract and Core (Wed 2026-12-16 / Thu 2026-12-17)

| ID | Task | Description | Effort | Depends on |
| --- | --- | --- | --- | --- |
| ISBN00 | Commit the plan | Commit this plan once approved | 0.05 d | Approval |
| ISBN01 | Config and errors | Add the `services.gemini` config and `.env.example` keys, the `IsbnLookupFailed` exception, and the `ApiErrorResponse` branch | 0.25 d | — |
| ISBN02 | ISBN request and route | Add `IsbnLookupRequest` (normalize, checksum, 978/979, `failedValidation` → `ISBN_INVALID`), the invokable `IsbnLookupController` with the `RateLimiter` check after validation (D2), and the route `POST /books/isbn-lookup` (no `throttle` middleware) | 0.25 d | ISBN01 |
| ISBN03 | Validator | Add `ValidateIsbnLookupResult` (§5.3) with tests that feed it hand-built results: one test per rule, plus a valid `found` and a valid `not_found` | 0.5 d | ISBN01 |

### Day 2 — Gemini and Citations (Thu 2026-12-17)

| ID | Task | Description | Effort | Depends on |
| --- | --- | --- | --- | --- |
| ISBN04 | Citation resolver | Add `ResolveCitationUrls` (§5.2) with tests: a direct URL, a redirect chain, more than 5 hops, an `http://` hop, a private-IP hop, and an exhausted budget | 0.5 d | — |
| ISBN05 | Lookup action | Add `LookupBookByIsbn`: prompt, schema, the Gemini call, the error mapping in §5.1, the deadline, resolver → validator, and the grounding field. Wire it into the controller | 0.5 d | ISBN02–04, P02 |

### Day 3 — Contract, Docs, Live Check (Fri 2026-12-18)

| ID | Task | Description | Effort | Depends on |
| --- | --- | --- | --- | --- |
| ISBN06 | Feature tests | `tests/Feature/Books/IsbnLookupTest.php` with `Http::fake`, one test per spec acceptance check (§7) | 0.25 d | ISBN05 |
| ISBN07 | OpenAPI and guide | OpenAPI: the path (`lookupBookByIsbn`, bearerAuth, `X-Request-ID`, error examples for 401/422/429/502/503/504) and the `IsbnLookupResult` schemas. Docs: `docs/Guide/isbn-lookup.md` (§8), the link in `docs/Guide/README.md`, the codes in `docs/Guide/conventions-and-errors.md`, and the `GEMINI_*` setup in `docs/development_setup.md` | 0.25 d | ISBN05 |
| ISBN08 | Live check and audit | Real lookups with a known Vietnamese ISBN, a foreign ISBN and a nonsense-but-valid ISBN. Record each outcome and the latency in the guide. Confirm that a long lookup is not cut off by PHP `max_execution_time` under `php artisan serve` or by the tunnel's 100 s ceiling, and write both limits in the guide. Confirm the key does not appear in `git grep` or in `storage/logs`. Run `pint`, `phpstan` and the full suite | 0.25 d | ISBN06–07 |

Commits use `feat: ISBN0x — …` / `docs: ISBN0x — …`, with no co-author line and no push unless asked.

## 7. Acceptance Tests (all with `Http::fake`, no real network)

1. A valid ISBN-13 with hyphens or spaces returns 200 and a valid `found` result.
2. A valid ISBN-10 ending in `x` is normalized to `X`, and `input_isbn` matches.
3. Bad checksum, wrong length, or an EAN not starting with 978/979: 422 `ISBN_INVALID`, and Gemini is never called (`Http::assertNothingSent`).
4. Unauthenticated: 401.
5. The 6th accepted lookup in a minute: 429 with `Retry-After`, and Gemini is not called. Invalid-ISBN requests do not use up the limit.
6. A valid `not_found` passes through. A `not_found` with a non-empty array gives 502.
7. A Gemini timeout gives 504. A connection failure, 429, 5xx, a missing key or a block/SAFETY gives 503, never `not_found`.
8. Bad JSON, `MAX_TOKENS`, or an unknown extra key gives 502.
9. A citation to a URL not among the grounding chunks gives 502.
10. A grounded source from any public site (for example a bookstore or a personal blog) is accepted. A source URL with `http`, `localhost` or a private IP literal gives 502.
11. A review whose `source_id` points to a `publisher_description` or `book_metadata` source, has a `basis` key, or lists `source_ids` gives 502. `verbatim` with `original_language = en`, `translated` with `vi`, or a statement with `translated = true` and `vi` gives 502.
12. An unresolved or duplicate source id gives 502.
13. Coverage `none` with reviews present, or `limited` with no limitation, gives 502.
14. A redirect chunk that resolves to a public HTTPS URL is accepted. A hop to a private IP, to `http`, or past 5 hops makes the citing source fail with 502.
15. `search_suggestions_html` equals `renderedContent` byte for byte, or is null when there is none.
16. No error response or log line contains the key, the prompt, the provider body or the ISBN. The request sends the key in the header, never in the URL.
17. More than 4 reviews gives 502. An empty or missing `site_name` gives 502.
18. A found book with publisher metadata only returns 200 `found` with coverage `none`, empty reviews, praise and criticism, and a limitation. It is never turned into `not_found`.

## 8. Guide Content (`docs/Guide/isbn-lookup.md`)

- The endpoint, the request and the response envelope.
- The schema field by field.
- What `basis`, `scope` and `review_coverage` mean.
- Error codes and how the client should react to each.
- Timeouts: the server gives up after 55 s. The Android HTTP timeout should be 65 s.
- Review cards: text first, then the content label and the attribution, for example `Trích nguyên văn · Bạn đọc MSG_23 trên Fahasa`. Labels: `verbatim` → Trích nguyên văn, `abridged` → Đã rút gọn, `translated` → Bản dịch, `translated_abridged` → Đã dịch và rút gọn. Use quotation marks only for `verbatim`.
- Attribution: build it from `kind`, `site_name` and `author` (spec §6 list, for example "Theo {author} trên {site_name}"). Publisher descriptions are not reviews and do not count as one. `ai_inference` statements show "Suy luận của AI". Do not print long URLs; the source label can be the link.
- Search Suggestions: render `search_suggestions_html` unchanged in an isolated WebView. Do not modify, restyle or strip it, and open links in the external browser.
- A sanitized `found` example.
- Demo limitation: `php artisan serve` on Windows handles one request at a time, so a lookup of up to 55 s blocks other calls, including payment webhooks. Do not demo a lookup and a payment at the same moment. The quick tunnel cuts requests at 100 s, so the 55 s deadline stays below it. Not suitable for concurrent production traffic.

## 9. Risks and Mitigations

| Risk | Impact | Mitigation |
| --- | --- | --- |
| REST field names differ from what the docs suggest | The first live call fails | P02 live call before ISBN05. The names live in one action |
| Preview model is changed or removed | Lookups return 503 | Model set by `GEMINI_MODEL`, and the guide says how to switch |
| Gemini cites pages it did not ground, or hallucinates URLs | Wrong information shown | Provenance check against resolved chunks, and the whole result fails with 502 |
| Many real answers fail validation (strict rules) | The feature looks broken | Expected by the spec ("fail, don't filter"). The live check measures the rate. Prompt wording can be tuned server-side without contract changes |
| Open web means weaker sources (blogs, shops, copied reviews) | Low-quality claims shown | Every source must be grounded. The prompt classifies `kind` and counts a syndicated review once. The `kind` rules keep publisher text out of reviews, praise and criticism |
| A `verbatim` review is not really word for word | A paraphrase is shown as a quote | The server cannot check this without reading page bodies (out of scope). The prompt requires exact text, and the language/label rule catches translated text labeled `verbatim` |
| SSRF through redirect resolution | Internal network probed | HTTPS only, public-IP check on every hop, IP pinned, 5 hops, 5 s budget, no body read, start only from grounding chunk URLs |
| Serial dev server | A 55 s lookup blocks the demo | Documented. Acceptable for a localhost school demo |
| Free-tier quota exhausted | 503 | Throttle of 5/min per user. Quota errors map to 503, never to `not_found` |

## 10. Definition of Done

- Every §7 test passes. `pint`, `phpstan` and the full suite are green.
- `OpenApiTest` passes with the new route documented.
- At least one real lookup succeeded, and its outcome is recorded.
- No key, prompt, provider body or ISBN appears in git, responses or logs.
- No new dependency, table or job.

## Verification

1. `php artisan test --compact tests/Feature/Books/IsbnLookupTest.php`, plus the validator and resolver tests, then the full suite, `vendor/bin/pint --dirty --format agent`, `composer analyse` and `vendor/bin/yaml-lint openapi/openapi.yaml`.
2. With `GEMINI_API_KEY` set: `php artisan serve`, log in as `reader@example.test`, then `curl -X POST /api/v1/books/isbn-lookup -H "Authorization: Bearer …" -d '{"isbn":"…"}'`. Check the 200 body against the schema and open every source URL by hand.
3. Send 6 quick requests and check that the 6th returns 429. Send an invalid ISBN and check for 422 with no outbound call.
