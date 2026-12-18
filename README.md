# HIP-Info API: Slim 4 skeleton

Same `/api/v1` contract as the Laravel backend (`~/PhpstormProjects/hip-info-api/docs/API.md`), so the Android app does not change.
Done: `POST /login`, `POST /logout`, `GET /me`, `GET /content` (ETag/304), `POST /sync` (encrypted at rest). Admin panel shell + Users (Twig, htmx, Bootstrap 5.3, vendored in `public/assets`). Content editing pages (Topics, FAQs, Messages, Sugar targets under `/admin/content`, admin only) and an English content seeder are done. Dashboard at `/admin` (both roles): totals plus server-rendered SVG charts (readings per day, share within/above/below target, BMI categories, plus Stay Active: participants logging per day and activities used); no JavaScript or CDN, so it works under the CSP. Research side (administrators and researchers): `/admin/participants` (pseudonymised, username only), `/admin/export` (CSV for Excel: readings with below/within/above status and local time, weights with gain, participant summary with BMI, Stay Active log with one row per day and activity; date and participant filters). Administrators also get `/admin/audit` (who exported, viewed or changed what; no health values). Tests: `tests/MetricsTest.php` needs no database.

    composer install
    cp .env.example .env            # set DB_* and APP_KEY (back APP_KEY up separately from DB backups)
    php bin/migrate.php             # applies db/schema.sql
    php bin/seed-content.php        # loads the English app content from db/seed/content.json (re-run safe; --overwrite resets edits)
    php bin/create-admin.php "Your Name" you@example.org   # first administrator; panel at /admin
    php -S 127.0.0.1:8088 -t public # dev server

Tests need a MySQL database: `TEST_DB_DSN=... TEST_DB_USER=... TEST_DB_PASS=... vendor/bin/phpunit` (tables are truncated).
Requires PHP 8.4 with `pdo_mysql` and `sodium`.

Layout: `public/index.php` (entry) · `src/App.php` (container, routes, JSON error handler) · `src/Auth/TokenService.php` ·
`src/Http/{Controller,Middleware}` · `src/Content/ContentRepository.php` · `db/schema.sql`.

`src/Sync/`: `SyncValidator` (field-path errors), `SyncService` (push/pull rules), `GlucoseSlot`. `src/Crypto/Cipher.php`: libsodium field encryption (`v1:` prefix).

Admin panel (`/admin`, `src/Admin/`, `templates/`): DB-backed sessions (HttpOnly, SameSite=Strict, id rotated at login), CSRF token on every POST (form field or `X-CSRF-Token` header that htmx sends), CSP with no inline script or CDN, login lockout + rate limit.
Users: filter/search via htmx, create participant (generated username + PIN shown once) or staff (email + 12+ char password), edit, activate/deactivate (revokes API tokens), unlock, reset PIN. Admins cannot deactivate or demote themselves. Researchers can log in but cannot manage users.
Set `COOKIE_SECURE=true` behind TLS termination.

## Serving under a sub-path (Apache)

To serve at `https://apps.infoshipco.com/hip-info/` (admin at `/hip-info/admin`, API at `/hip-info/api/v1/`):

1. Set `APP_BASE_PATH=/hip-info` and `COOKIE_SECURE=true` in `.env` (leave `APP_BASE_PATH` empty to serve at the domain root).
2. Map the URL to the `public/` directory, with `mod_rewrite` enabled and `.htaccess` honoured:

       Alias /hip-info /var/www/hip-info-slim/public
       <Directory /var/www/hip-info-slim/public>
           AllowOverride All
           Require all granted
       </Directory>

   `public/.htaccess` sends every non-file request to `index.php`. If you cannot use `AllowOverride`, put its rules in the `<Directory>` block and add `RewriteBase /hip-info/`.
3. Keep everything outside `public/` (`.env`, `src/`, `vendor/`, `var/`, `db/`) out of the web root. Make `var/` writable by the web user.
4. Build the Android release with `-Phipinfo.releaseApiBaseUrl=https://apps.infoshipco.com/hip-info/api/v1/`.
