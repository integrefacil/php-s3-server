# Feature Spec: Monorepo Split and PHP 8.5 Modernization

> **Superseded (panel decision):** `specs/005-admin-panel` replaced the Laravel
> `backend-panel/` with an in-process admin module under `backend-s3/src/Admin/`.
> The monorepo marker changed from a sibling `backend-panel/` directory to the
> committed `.s3-monorepo` file, and `backend-s3/` remains the single
> deployable.

- **Slug:** `003-monorepo-php85`
- **Status:** Implemented (backend-s3 phase); panel layout superseded by 005
- **Scope:** repository layout, shared PHP version, backend-s3 language and
  tooling modernization, docs and CI.

## Problem Statement

The gateway lives at the repository root, which makes it hard to add the
administrative panel as a separate deployable. The gateway also declares PHP
8.1 while the planned panel (Laravel 13) requires PHP 8.3+; both backends must
run on the same PHP version. Finally, the gateway does not use language/runtime
features available in modern PHP, and CI does not run static analysis or
upgrade checks.

## User Stories

### US1 (P1) — Two backends in one repository

As a maintainer, I want `backend-s3/` (data plane) and `backend-panel/`
(control plane) in separate directories, so each can be deployed independently
without duplicating the repository.

**Acceptance:**
- The gateway (`src/`, `tests/`, `index.php`, `cleanup_multipart.php`,
  `composer.json`, `composer.lock`, `phpunit.xml`, `.htaccess`) lives under
  `backend-s3/`.
- `backend-panel/` exists with a PHP 8.5 pin and documents the planned
  Laravel 13 + Inertia + React + shadcn/ui stack.
- Runtime paths are preserved: `data/` defaults to the project root;
  `config.ini`, `tmp/` and `error_log` default to the project parent.
- `S3_PROJECT_ROOT`, `S3_CONFIG_FILE`, `S3_DATA_DIR`, `S3_TMP_DIR` and
  `S3_LOG_FILE` override the defaults.

### US2 (P1) — Shared PHP 8.5 runtime

As a maintainer, I want both backends pinned to the same PHP version, so the
panel and the gateway can run on one host/runtime.

**Acceptance:**
- Both `composer.json` files require `"php": "~8.5.0"` and set
  `config.platform.php` to `8.5.99`.
- The repository has a `.php-version` file with `8.5`.
- CI runs PHP 8.5; an experimental PHP 8.6 job is allowed to fail.
- PHP 8.6 is not enabled in production until Laravel 13 publishes support.

### US3 (P1) — Modern PHP in the gateway

As a maintainer, I want the gateway to use current PHP features and tooling,
so the code is safer and easier to maintain.

**Acceptance:**
- `declare(strict_types=1)` in every PHP file.
- Typed class constants where applicable.
- Readonly constructor-injected dependencies and promoted exception fields.
- `#[\SensitiveParameter]` on secret-bearing parameters.
- `json_validate()` before decoding the listing cache.
- `array_any()` for bucket ACL checks.
- `#[\NoDiscard]` on write/assemble operations whose return value matters.
- `#[\Override]` on test doubles.
- PHPUnit 13, PHPStan (level 5), Rector (PHP 8.5 set) and PHPUnit all pass.

### US4 (P2) — Documentation and CI reflect the new layout

As a contributor, I want the docs and pipelines to describe the monorepo,
runtime paths, PHP version and deployment model, so I can build and deploy
without guessing.

**Acceptance:**
- `README.md`, `README-zh.md`, `design-v2.en.md`, `design-v2.md` and
  `specs/constitution.md` describe the new layout and PHP 8.5 baseline.
- CI validates `backend-s3` (composer, tests, PHPStan, Rector) and validates
  the `backend-panel` composer file.
- The release workflow archives only `backend-s3/`, with the gateway at the
  archive root.
- `full_test.py` lives under `backend-s3/tests/e2e/` and uses `S3_*` env
  overrides instead of writing the real `config.ini`.

## Out of Scope

- Scaffolding the Laravel panel (next phase).
- PHP 8.6 adoption (`clamp()`, partial function application,
  `Time\Duration`, `Io\Poll`, readonly property defaults, `SortDirection`).
- Full PHPStan level 6+ and strict-rules cleanup.
- Code-style normalization with Pint.
- Migrating the data plane to Laravel.
