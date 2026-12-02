# Tasks: Admin Panel Module

## Layout and tooling

- [x] T1 Remove `backend-panel/` and add the `.s3-monorepo` marker.
- [x] T2 Update `bootstrap.php` and `Config::projectRoot()` to use the marker.
- [x] T3 Add `twig/twig ^3.31`, `suggest: ext-pdo_sqlite` and admin scripts to `composer.json`.
- [x] T4 Add `package.json`, `admin-ui/` and the committed `assets/admin/` build.

## Database

- [x] T5 `Connection` (WAL, busy_timeout, foreign keys, `0600`).
- [x] T6 `Migrator` + `001_init.sql` (users, sessions, audit, login attempts, settings history).
- [x] T7 `SqliteSessionHandler` (strict id validation, revocation, listing).
- [x] T8 `UserRepository` (Argon2id, TOTP state, disable/enable).

## Security

- [x] T9 `AdminAuth` (password, optional TOTP, idle/absolute timeouts).
- [x] T10 `Csrf`, `RateLimiter`, `Totp`, `AuditLog`.
- [x] T11 Hardened native session store + in-memory store for tests.
- [x] T12 `admin.php` CLI: migrate, user create/passwd/list/disable/enable, TOTP, audit purge.

## Support

- [x] T13 `ConfigEditor` (lock, validation, atomic write, backup, re-parse).
- [x] T14 `View` (Twig autoescape + strict variables, `bytes`/`datetime` filters).
- [x] T15 `Presigner` (SigV4 query GET).
- [x] T16 `MultipartCleaner` shared by CLI and panel; `cleanup_multipart.php` refactored.

## HTTP

- [x] T17 `AdminRouter` (prefix/host matching, assets, preflight, routing, error pages).
- [x] T18 `index.php` integration before S3 SigV4.
- [x] T19 Controllers: auth, dashboard, buckets, objects, keys, settings, audit, maintenance.

## UI

- [x] T20 dashboard-01-style inset shell (sidebar, header, `max-w-7xl` page header/content column), auth layout, flash/CSRF partials.
- [x] T21 Templates: login, TOTP, dashboard (KPI cards, SVG chart, audit table), buckets, objects, keys (tables + dialog forms), settings, audit, error.
- [x] T22 `admin.js` without inline handlers (CSP-safe): dialog open/fill/auto-open, alert-dialog dismissal rules, reactive validation and combobox/dropdown dispatch.

## Tests and docs

- [x] T23 PHPUnit: TOTP, migrator, config editor, auth, rate limiter, router.
- [x] T24 HTTP E2E `tests/e2e/admin_test.py`.
- [x] T25 README (en/zh), design v2 (en/zh), deploy examples, constitution, spec 003 superseded note.
- [x] T26 CI: remove the panel job, add `pdo_sqlite`, admin E2E and asset build check.
- [x] T27 Release: package `backend-s3/` including `admin.php` and `assets/admin/`, excluding dev-only UI sources.

## Validation

- PHPUnit: 337 tests / 720 assertions (PHP 8.5).
- PHPStan level 5: no errors.
- Rector dry-run: no changes.
- S3 E2E: 66/66.
- Admin E2E: 35/35.
