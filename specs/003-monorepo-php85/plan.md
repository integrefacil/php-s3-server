# Implementation Plan: Monorepo Split and PHP 8.5 Modernization

## 1. Repository layout

- `git mv` the gateway into `backend-s3/`.
- Move `full_test.py` to `backend-s3/tests/e2e/` and `s3.html` to
  `backend-s3/tests/manual/`.
- Add `backend-s3/bootstrap.php` with layout detection and `S3_*` overrides.
- Add `backend-panel/` placeholder (`README.md`, `composer.json`).
- Update `.gitignore` for both backends and runtime files.

## 2. Runtime paths

- `Config` resolves:
  - project root: monorepo root when `backend-panel/` is a sibling, otherwise
    the app root (standalone release);
  - runtime root: parent of the project root;
  - `data/` under the project root; `config.ini`, `tmp/` and `error_log`
    under the runtime root.
- Legacy `.config.ini` migration checks both the old project root and the app
  root.
- Tests use constants (`S3_APP_ROOT`, `S3_PROJECT_ROOT`, `S3_RUNTIME_ROOT`)
  instead of hard-coded `dirname()` arithmetic.

## 3. Tooling

- Pin `php` to `~8.5.0` and `config.platform.php` to `8.5.99`.
- Upgrade to Symfony Filesystem ^7.4 (LTS).
- Add PHPUnit ^13, PHPStan ^2, Rector ^2.
- Add `phpstan.neon` (level 5), `rector.php` (`withPhpSets()`).
- Add `composer` scripts: `test`, `test:e2e`, `analyse`, `rector`, `check`.

## 4. Language features

- Add `declare(strict_types=1)` everywhere.
- Typed constants.
- Readonly dependencies and promoted `S3Exception` fields.
- `#[\SensitiveParameter]` on signature secret parameters.
- `DateTimeImmutable` for timestamp checks.
- `json_validate()` for the listing cache.
- `array_any()` for bucket ACLs.
- `#[\NoDiscard]` on stream writes, part writes, copy and multipart complete.
- `#[\Override]` in test doubles.
- Router constructor accepts optional Request/Response/FileStorage, removing
  reflection from the CORS test.

## 5. Docs and CI

- Update README (en/zh), design v2 (en/zh), constitution, this spec.
- Split CI into backend jobs; PHP 8.5 required, 8.6 experimental.
- Rewrite the release archive to package only `backend-s3/`.
- Move/adapt the E2E script to isolated temp config/data.

## 6. Verification

```bash
cd backend-s3
composer validate --strict
composer audit
composer test
composer analyse
composer rector
composer test:e2e
```

Expected: 254 PHPUnit tests green, 58 E2E checks green, PHPStan and Rector clean.

## 7. Risks and mitigations

- **Path regression after the move:** covered by `ConfigTest` constants and
  explicit env-override tests.
- **`#[\NoDiscard]` warnings:** ignored returns are cast to `(void)` in tests.
- **Readonly Router response:** replaced reflection with constructor injection.
- **PHP 8.6 not supported by Laravel:** pinned to 8.5; 8.6 job is experimental.
- **Large formatting diff:** Pint was intentionally left out of this change.
