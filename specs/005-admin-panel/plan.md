# Plan: Admin Panel Module

## Architecture

```
index.php
  └─ AdminRouter::matches()  (ADMIN_ENABLED + ADMIN_PATH)
       └─ AdminRouter::handle()
            ├─ security headers + ADMIN_HOST check
            ├─ /assets/* (public, from assets/admin/)
            ├─ pdo_sqlite preflight + migrations
            ├─ provisioned-user check (503 otherwise)
            ├─ session (SQLite handler) + context
            └─ controllers
```

The panel path is handled before S3 SigV4 authentication and never emits the
gateway CORS headers. When disabled, the prefix is not intercepted at all.

## Components

| Component | Responsibility |
|---|---|
| `AdminRouter` | path/host matching, preflight, routing, error pages |
| `Database\Connection` | SQLite + WAL/busy_timeout/foreign keys |
| `Database\Migrator` | `PRAGMA user_version` sequential migrations |
| `Database\SqliteSessionHandler` | sessions, revocation list |
| `Database\UserRepository` | Argon2id users, TOTP state |
| `Security\AdminAuth` | password/TOTP login, timeouts |
| `Security\Csrf` | per-session token |
| `Security\RateLimiter` | login throttling |
| `Security\Totp` | RFC 6238, no dependency |
| `Security\AuditLog` | append-only audit + retention |
| `Support\ConfigEditor` | atomic validated INI writes |
| `Support\View` | Twig (autoescape, strict variables) |
| `Auth\Presigner` | SigV4 query presigned GET |
| `Storage\MultipartCleaner` | shared by CLI and panel |

## Data Model (SQLite)

`users`, `sessions`, `audit`, `login_attempts`, `settings_history`.
Objects, `data/.usage.json` and `config.ini` are never duplicated into the
database.

## Routes

`/admin` (dashboard), `/admin/login`, `/admin/login/totp`, `/admin/logout`,
`/admin/theme`, `/admin/buckets`, `/admin/objects`,
`/admin/objects/{download,link,upload,delete}`, `/admin/keys`,
`/admin/settings`, `/admin/audit`,
`/admin/maintenance/{multipart,reconcile}`, `/admin/assets/{file}`.

## Configuration

`ADMIN_ENABLED`, `ADMIN_PATH`, `ADMIN_HOST`, `ADMIN_UPLOAD_KEY`,
`ADMIN_DB`, `S3_PUBLIC_HOST` (all optional; defaults keep the gateway
unchanged).

## UI

Basecoat 1.3.0, style pack **Luma**, themed with the shadcn preset
`b6tOz1yIk` (olive base/theme, Inter, default radius), with the layout ported
from the shadcn `dashboard-01` block: inset sidebar/content panel, header,
gradient KPI cards, dependency-free SVG area chart and the audit table.
`dashboard-01` is React-only, so its structure is reproduced in Twig/Basecoat
instead of adding React, Recharts and dnd-kit to the panel. Every CRUD page is
a Basecoat table; create/edit forms live in `<dialog class="dialog">` modals and
destructive operations use `<dialog class="alert-dialog">` with a destructive
button (Cancel + specific action, no typed confirmation, no Escape/backdrop
dismissal). Listing mode and the audit action filter use the Basecoat
Combobox, and row actions use the Dropdown Menu. Page content is constrained to
`max-w-7xl`, with the title/description/actions rendered as a page header
instead of a toolbar. Login and TOTP use a split card with the illustration
asset on the right (hidden on small screens). Forms use the Basecoat Field error contract
(`data-invalid`, `aria-invalid`, `<p role="alert">`) with reactive validation in
`admin.js` and field-level errors after server-side validation. Tailwind 4.3
compiles `admin-ui/theme.css` and `admin-ui/inset.css` into
`assets/admin/app.css`, and both the CSS and the self-hosted Inter variable
font are committed. Basecoat's runtime and a small
`admin.js` (sidebar, dialogs, combobox/dropdown dispatch, reactive validation,
copy button) are self-hosted, so the CSP stays `script-src 'self'`. Twig
templates use autoescaping and `strict_variables`.

## Runtime Layout

The monorepo marker is `.s3-monorepo`; removing `backend-panel/` no longer
affects `S3_PROJECT_ROOT`. Release archives contain only `backend-s3/` (no
marker), preserving the standalone layout.

## Testing

- Unit: TOTP vectors, migrator idempotency, config editor round-trip and
  backups, auth/TOTP/timeouts, rate limiting, router matching/host/503/assets.
- E2E: login, CSRF rejection, buckets, upload, quota rejection, keys,
  settings, reconcile, presigned link, logout, disabled-panel fallback.

## Risks

- The panel shares the PHP process with the data plane. Mitigated by a
  separate router, `ADMIN_ENABLED`, and optional `ADMIN_HOST` isolation.
- `pdo_sqlite` is not universal; the panel degrades to `503` and the gateway
  is unaffected.
- Basecoat is a small project; its MIT CSS is vendored/compiled, so the
  dependency can be replaced without changing templates' semantics.
