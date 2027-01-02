# Development setup

## Requirements

- PHP 8.5.
- Composer 2.
- PostgreSQL 18 for the supported local setup.
- PHP extensions: `dom`, `fileinfo`, `filter`, `hash`, `iconv`, `json`, `libxml`, `openssl`, `PDO`, `pdo_pgsql`, `Phar`, `session`, `tokenizer`, `xml`, and `xmlwriter`. Native `ctype` and `mbstring` are recommended; Composer provides the installed polyfills when they are unavailable.

Docker, Redis, and a queue worker are not required for local version 1 development.

Confirm that PHP exposes PostgreSQL before setup:

```powershell
php -r "var_export(PDO::getAvailableDrivers());"
```

The PDO driver output must include `pgsql`.

## Native PostgreSQL setup on Windows

Open `psql` as the PostgreSQL administrator. Use the administrator password chosen during PostgreSQL installation:

```powershell
& 'C:\Program Files\PostgreSQL\18\bin\psql.exe' -U postgres -d postgres
```

Create a non-superuser role and separate development and test databases. Replace the example password with a local-only value:

```sql
CREATE ROLE tang_kinh_cac WITH LOGIN PASSWORD 'choose-a-local-password';
CREATE DATABASE tang_kinh_cac OWNER tang_kinh_cac;
CREATE DATABASE tang_kinh_cac_test OWNER tang_kinh_cac;
```

The test database must never point to development or production data.

## Application setup

```powershell
composer install
composer check-platform-reqs
Copy-Item .env.example .env
Copy-Item .env.testing.example .env.testing
php artisan key:generate
php artisan key:generate --env=testing
```

Every platform check must report `success`.

Set `DB_PASSWORD` in both `.env` and `.env.testing` to the local role password. These files are ignored by Git.

Review these environment values before migrating:

| Variable | Development value | Purpose |
| --- | --- | --- |
| `APP_URL` | `http://127.0.0.1:8000` or the LAN URL used by Android | Base URL used when Laravel generates absolute links. |
| `DB_DATABASE` | `tang_kinh_cac` | Development database. |
| `DB_USERNAME` | `tang_kinh_cac` | Non-superuser PostgreSQL role. |
| `DB_PASSWORD` | Local role password | Keep it only in ignored environment files. |
| `MEDIA_SIGNED_URL_TTL_MINUTES` | `5` | Lifetime of signed EPUB and audio URLs. |
| `GOOGLE_CLIENT_ID` | Web application OAuth client ID | Google sign-in; empty turns it off. |
| `FACEBOOK_APP_ID`, `FACEBOOK_APP_SECRET` | Facebook app values | Facebook sign-in; empty turns it off. Keep the secret only in ignored environment files. |

`.env.testing` must use `tang_kinh_cac_test`, never the development or production database.

Create the development schema and start the server:

```powershell
php artisan migrate --seed
php artisan storage:link
php artisan serve --host=0.0.0.0 --port=8000
```

The development seeder creates these local-only accounts:

| Role | Email | Password |
| --- | --- | --- |
| Reader | `reader@example.test` | `password` |

No administrator account is seeded.

These credentials are intentionally simple and must never be used outside local development.

Local base URLs:

- Windows host: `http://127.0.0.1:8000/api/v1/`
- Android Emulator: `http://10.0.2.2:8000/api/v1/`
- Physical device: `http://<host-lan-ip>:8000/api/v1/`

For a physical device, use the Windows host's LAN address, keep the device on the same network, and allow inbound TCP port `8000` through the local firewall. Local HTTP is for Android debug builds only. Production and release builds must use an HTTPS API URL.

## File storage

- EPUB and audio binaries use the private `media` disk at `storage/app/private/media/`.
- Seeded fixtures are written under `epubs/` and `audio/` inside that directory.
- Generated TTS voices live under `audio/tts/<voice>/`, listed in `audio/tts/manifest.json` (`{"book": "<slug>", "tracks": [{"voice", "sort_order", "path", "duration_seconds"}]}`). `php artisan db:seed --class=LocalMediaSeeder` registers every listed track and deactivates the human recording; its files are kept.
- Media is delivered only through short-lived signed API URLs; storage paths are never public API fields.
- `php artisan storage:link` exposes only `storage/app/public/` as `public/storage`. It does not expose private media.
- The PHP process must be able to write to `storage/` and `bootstrap/cache/`.

Changing `MEDIA_SIGNED_URL_TTL_MINUTES` affects newly generated descriptors and track lists. Android clients must request a fresh descriptor or track list after a signed URL expires.

## Payments (SePay) setup

Checkout stays off until `PAYMENTS_CHECKOUT_ENABLED=true`. To test real transfers locally:

1. In `.env`, set `PAYMENTS_ACCOUNT_NUMBER` and `PAYMENTS_ACCOUNT_NAME` to the SePay virtual account, `PAYMENTS_SUPPORT_CONTACT`, and a long random `SEPAY_WEBHOOK_API_KEY`. Keep the key only in ignored environment files and never paste it into logs or chats. For a cheap rehearsal, set `PAYMENTS_REHEARSAL_PACKAGE_PRICE` (for example `2000`).
2. Start the API with `php artisan serve --port=8000`.
3. Expose it over HTTPS with a tunnel, for example `cloudflared tunnel --url http://127.0.0.1:8000`, and note the public URL.
4. In the SePay dashboard, create a webhook to `https://<tunnel-host>/api/v1/payments/sepay/webhook` with authentication "API Key" and the same key.
5. Run the scheduler so unpaid orders expire on screen: `php artisan schedule:work` locally, or a cron entry for `php artisan schedule:run` every minute on a server.

Support commands:

| Command | Purpose |
| --- | --- |
| `php artisan payments:review` | List transfers and orders that need a decision |
| `php artisan payments:resolve {transaction} --fulfil --note="..." [--order=TKC...]` | Grant access for a reviewed transfer |
| `php artisan payments:resolve {transaction} --dismiss --note="..."` | Close a transfer without granting access |
| `php artisan payments:refund {reference} --amount=... --note="..." [--revoke-access]` | Record a refund to send by hand |
| `php artisan payments:refund-complete {refund} --bank-ref=...` | Mark that refund as sent |
| `php artisan promo:create {code} --percent=... --starts=... --ends=...` | Create a promo code; see [managing promo codes](Guide/payments.md#managing-promo-codes) |
| `php artisan promo:disable {code} [--undo]` | Switch a promo code off, or back on |

None of them delete records. See the [payments guide](Guide/payments.md) for the client flow.

## Tests

Verify that `.env.testing` names `tang_kinh_cac_test`, then run:

```powershell
php artisan migrate:fresh --env=testing --force
php artisan test
```

Never run the test commands against the development or production database.

## Quality commands

```powershell
composer format
composer analyse
composer test
vendor\bin\yaml-lint openapi\openapi.yaml
```

`composer format` applies Pint formatting. Commit only after reviewing its diff. `composer test` clears cached configuration before running the PHPUnit suite.

## Project documentation

- [Backend specification](specification.md)
- [Architecture decision](laravel_backend_architecture.md)
- [Implementation plan](implementation_plan.md)
- [Coding conventions](coding_conventions.md)
- [Version 1 acceptance evidence](acceptance_evidence.md)
- [OpenAPI contract](../openapi/openapi.yaml)
