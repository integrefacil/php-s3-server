# Tasks: Monorepo Split and PHP 8.5 Modernization

## Layout and paths

- [x] T1 Move the gateway into `backend-s3/` with `git mv`.
- [x] T2 Move `full_test.py` to `backend-s3/tests/e2e/`.
- [x] T3 Move `s3.html` to `backend-s3/tests/manual/`.
- [x] T4 Add `backend-s3/bootstrap.php` with layout detection.
- [x] T5 Preserve runtime paths and add `S3_*` env overrides.
- [x] T6 Update legacy `.config.ini` migration.
- [x] T7 Add `backend-panel/` placeholder (README + PHP 8.5 composer pin).
- [x] T8 Update `.gitignore` and add `.php-version`.

## PHP version and tooling

- [ ] ~~T9 Pin `backend-panel` to a full Laravel 13 app~~ Cancelled: superseded by
  `005-admin-panel` (the panel is an in-process module of `backend-s3/`).
- [x] T10 Pin `backend-s3` to `~8.5.0` and `config.platform.php` 8.5.99.
- [x] T11 Upgrade Symfony Filesystem to ^7.4.
- [x] T12 Upgrade PHPUnit to ^13.
- [x] T13 Add PHPStan (level 5) and Rector (`withPhpSets()`).
- [x] T14 Add composer scripts (`test`, `analyse`, `rector`, `check`).
- [ ] T15 Raise PHPStan to level 6 and enable strict rules.
- [ ] T16 Run Pint/format normalization in a dedicated change.

## Language features

- [x] T17 Add `declare(strict_types=1)` to all PHP files.
- [x] T18 Add typed class constants.
- [x] T19 Use readonly dependencies and promoted `S3Exception` fields.
- [x] T20 Add `#[\SensitiveParameter]` to signature secrets.
- [x] T21 Replace `DateTime` with `DateTimeImmutable` in auth.
- [x] T22 Use `json_validate()` for the listing cache.
- [x] T23 Use `array_any()` for bucket ACL checks.
- [x] T24 Add `#[\NoDiscard]` to critical write methods.
- [x] T25 Add `#[\Override]` to test doubles.
- [x] T26 Add Router constructor injection and remove test reflection.
- [x] T27 Add `invalidRequest` resource parameter and regression test.

## Docs and CI

- [x] T28 Update `README.md`.
- [x] T29 Update `README-zh.md`.
- [x] T30 Update `design-v2.en.md` and `design-v2.md`.
- [x] T31 Mark `design.md` as historical.
- [x] T32 Update `specs/constitution.md` (PHP 8.5 + plane separation).
- [x] T33 Add `specs/003-monorepo-php85/`.
- [x] T34 Split CI into backend jobs (PHP 8.5 + experimental 8.6).
- [x] T35 Update the release workflow to archive only `backend-s3/`.
- [x] T36 Adapt the E2E script to `S3_*` env isolation.

## Validation

- [x] T37 `composer validate --strict` and `composer audit`.
- [x] T38 PHPUnit 13 suite green (254 tests).
- [x] T39 PHPStan level 5 clean.
- [x] T40 Rector dry-run clean.
- [x] T41 E2E `full_test.py` green (58 checks).
- [x] T42 Run the suite on PHP 8.6 (local PHP 8.6.0: 254 tests, PHPStan and
  Rector clean; CI keeps an experimental 8.6 job).
- [ ] T43 Scaffold Laravel 13 + Inertia + React + shadcn/ui.
