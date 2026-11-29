# Revision notes — final production revision

The delivered package was a 10-file overlay (`APPLY.md`, `FINAL_PATCH.md`, `FINAL_RELEASE.md`, …)
meant for a base archive (`hirepulse-production-grade.zip`) that was not available. Most files the
overlay patched or checked did not exist, so the release gate could not pass and the migration
would fail on a fresh database. The complete application was therefore built here, with every
overlay requirement implemented and verified.

`APPLY.md`, `FINAL_PATCH.md` and `FINAL_RELEASE.md` were removed: their instructions (extract a
base zip, apply a patch) no longer apply. Their content is covered by this document, `README.md`,
`SECURITY.md` and `docs/PRODUCTION_CHECKLIST.md`.

## FINAL_PATCH.md requirements → implementation

| Requirement | Where | Verified by |
|---|---|---|
| Expire sessions after 30 min idle / 8 h absolute; update `last_seen` each request | `Security::enforceSessionPolicy` | `SecurityTest`, `AuthTest::testIdleSession…`, `…AbsoluteSession…`, `…RefreshLastSeen` |
| `login()` sets `authenticated_at` and `last_seen` after session regeneration | `AdminController::login` | `AuthTest::testLoginEstablishesSessionAfterRegeneration` |
| Password policy enforced in administrator provisioning | `UserController::store`, `resetPassword`, `scripts/create-admin.php` | `UserAdministrationTest::testProvisioningEnforcesPasswordPolicy` |
| Audit after successful CRUD create/update/delete, role/template/approval mutations | `CrudController`, `RoleApprovalController`, `UserController`, `CandidateController::changeStage` | `CrudAndRbacTest`, `UserAdministrationTest`, `CandidateTest` |
| `/readyz` runs `SELECT 1`, 503 when unavailable; `/healthz` dependency-free | `HealthController` | `HealthAndKernelTest`, CI container smoke test |
| CI: PHP syntax, Python compile, static check, container build, secret scan, image scan before publishing | `.github/workflows/ci.yml` | publish step depends on all gates |

## Defects fixed in the original overlay files

| File | Defect | Fix |
|---|---|---|
| `database/migrations/001_final_production.sql` | Assumed tables from the missing base; plain `CREATE INDEX` fails on re-run; MySQL DDL commits implicitly, so the runner's transaction gave no atomicity. | Replaced by `001_core_schema.sql`: full schema, idempotent `CREATE TABLE IF NOT EXISTS`, indexes declared inline (same names kept). |
| `scripts/migrate.php` | Loaded only `Database.php` (no autoloader/config), unordered `glob`, no locking, no checksum, misleading transaction around DDL, uncaught errors. | `App\Core\Migrator`: natural ordering, `GET_LOCK` serialisation, SHA-256 checksums (edited migrations are refused), per-statement execution with precise errors, `--status`, non-zero exit on failure. |
| `app/Services/Validator.php` | `strlen` counted bytes, not characters; ASCII-only class checks; terminated the process via `JsonResponse::send`. | `mb_strlen` / Unicode classes; throws `ValidationException` (422) handled by the kernel; added email/int/enum/username/phone validators and unknown-field rejection. |
| `scripts/deploy.sh` | Referenced a `web` service running PHP and a compose file that did not exist; no readiness verification. | Matches the shipped `docker-compose.prod.yml`, validates secret length, waits for health, verifies `/readyz`. |
| `tests/static_check.py` | Checked files that did not exist; relative paths only worked from the repo root. | Checks real files from any directory, 45 required markers plus forbidden patterns (unsafe DOM sinks, debug output, superglobals). |
| `tests/__pycache__/` | Compiled bytecode committed. | Removed; `.gitignore` added. |
| `.github/workflows/` | Empty. | Full CI pipeline. |

## Issues found and fixed during end-to-end verification

- nginx resolved the `app` upstream only at start-up: it failed to boot if the app container was not
  yet resolvable, and would keep a stale IP after an app restart. It now resolves at request time.
- Static assets were cached for 5 minutes, so a deploy could serve stale JavaScript; assets now revalidate via ETag.
- UI: empty children rendered as the literal text "null"; dialogs stayed open across navigation.
