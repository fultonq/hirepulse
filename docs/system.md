# HirePulse system guide

How the application is put together, what every file does, and how each workflow runs end to end,
written so that fixes and changes can be made confidently. For setup and operations see
[README.md](../README.md); for the security model see [SECURITY.md](../SECURITY.md).

**Contents**

1. [Architecture at a glance](#1-architecture-at-a-glance)
2. [Repository map](#2-repository-map)
3. [The life of a request](#3-the-life-of-a-request)
4. [Workflows](#4-workflows)
5. [PHP file reference](#5-php-file-reference)
6. [API reference](#6-api-reference)
7. [Data model](#7-data-model)
8. [Web client (public/assets/app.js)](#8-web-client-publicassetsappjs)
9. [Scripts, build, deploy and release](#9-scripts-build-deploy-and-release)
10. [Tests](#10-tests)
11. [How to make common changes](#11-how-to-make-common-changes)
12. [Conventions and pitfalls](#12-conventions-and-pitfalls)

---

## 1. Architecture at a glance

```mermaid
flowchart LR
  B[Browser<br/>index.html + app.js] -->|HTTPS| P[TLS proxy / load balancer]
  P --> W["web container<br/>nginx (unprivileged)"]
  W -->|"static: /, /assets/*"| B
  W -->|"FastCGI: /api/*, /healthz, /readyz"| A["app container<br/>PHP-FPM: public/index.php"]
  A -->|PDO, utf8mb4, UTC| D[("db container<br/>MySQL 8.4")]
```

- **No framework, no runtime dependencies.** Plain PHP 8.3+ with a small kernel (`app/Core`), a PSR-4 style
  autoloader (`app/bootstrap.php`) and a dependency-free test runner. The UI is one vanilla JavaScript file.
- **Stateless app containers.** Sessions live in MySQL (`sessions` table), so `app` can be read-only and replicated.
- **One front controller.** Every API call enters through `public/index.php` → `App\Core\App::handle()`.
- **All security controls are server-side**: CSRF, authentication, RBAC, session expiry, audit logging.
  The UI hiding a button is cosmetic only.
- **Everything is JSON** under `/api`. Errors are always `{"error": "...", "code": "...", "details": {...}}`.

## 2. Repository map

```
app/
  bootstrap.php            autoloader (App\ -> app/), UTC timezone, UTF-8; required by every entry point
  routes.php               the route table: URL -> controller method + permission
  Core/                    the framework: kernel, router, request/response, sessions, DB, migrator, logger
  Middleware/Security.php  security headers, session expiry, CSRF, authentication, RBAC checks
  Services/                domain logic with no HTTP knowledge (validation, RBAC matrix, stage rules,
                           audit log, password hashing, login throttle, report periods, Kaplan–Meier)
  Controllers/             one class per resource/feature; Concerns/ReportQueries.php is a shared trait
database/migrations/       versioned SQL (001 schema, 002 reporting indexes); never edit an applied file
public/
  index.php                front controller (also the router script for `php -S` in development)
  index.html               the single page shell
  assets/app.js, app.css   the whole web client; favicon.svg
scripts/                   migrate, create-admin, seed-dev (demo data), deploy.sh, release.sh, secret_scan.py
docker/                    nginx and PHP-FPM configuration baked into the images
tests/                     run.php (runner), TestCase/IntegrationTestCase, Unit/, Integration/, static_check.py
Dockerfile                 two targets: `app` (php-fpm) and `web` (nginx + static UI)
docker-compose.prod.yml    db + app + web, hardened (read-only, cap_drop ALL, internal backend network)
.github/workflows/ci.yml   lint, static gates, secret scan, tests, image build, Trivy scan, smoke test, publish
docs/                      PRODUCTION_CHECKLIST.md, REVISION_NOTES.md, this file
```

## 3. The life of a request

Example: the browser calls `PATCH /api/departments/3` with `{"description":"…"}`.

| Step | Where | What happens |
|---|---|---|
| 1 | `docker/nginx/default.conf` | `/api/*` is sent over FastCGI to `app:9000`, always to `public/index.php` (no other PHP file is reachable). nginx adds `REQUEST_ID`. |
| 2 | `public/index.php` | Builds a `NativeSession` backed by `DbSessionHandler`, creates `Request::fromGlobals()`, calls `App::create()->handle()`, sends the `Response`. Any bootstrap failure becomes a generic 500. |
| 3 | `Core/App::create()` | Builds a `Router` and loads `app/routes.php`. |
| 4 | `Core/Router::match()` | Finds the route: `PATCH /api/departments/{id}` → `[DepartmentController, update]`, `permission: departments.write`, and `params = ['id' => 3]` (ids are always positive integers). Unknown path → 404; wrong method → 405 with `Allow`. |
| 5 | `Security::enforceSessionPolicy()` | If signed in: expire after 30 min idle / 8 h absolute (destroys the session), else refresh `last_seen`. |
| 6 | `Security::requireJson()` + `requireCsrf()` | Unsafe methods only: body must be `application/json`; `X-CSRF-Token` must equal the session token (`hash_equals`); `Origin`, if sent, must match the host or `APP_URL`. |
| 7 | `Security::requireAuth()` | Loads the user **from the database** (so deactivation/role changes apply immediately); checks `is_active` and `session_version`. Then the `must_change_password` gate, then `requirePermission()` against `Rbac`. |
| 8 | Controller | `CrudController::update()` → validates with `Validator`, locks the row (`SELECT … FOR UPDATE`), updates changed columns, writes `AuditLogger::record('department.update', …)` **in the same transaction**. |
| 9 | `App::handle()` | Converts outcomes: `HttpException` → its status; MySQL 1062/1451/1452 → 409/409/422; connection loss/deadlock → 503 + `Retry-After`; anything else → logged, generic 500. Adds `X-Request-Id`, security headers (`Security::applyHeaders`), writes one JSON access-log line (no query string). |

Route options (defaults in `Router::DEFAULTS`): `auth` (true), `permission` (null), `session` (true; false only for
health probes), `allow_pending_password` (false; true for logout, me and password change).

## 4. Workflows

### 4.1 Sign-in, session and sign-out
1. **Page load:** `app.js` calls `GET /api/session` → `AdminController::session()` returns a CSRF token and the
   current user (or null) plus the session timeouts.
2. **Login:** `POST /api/login` → `AdminController::login()`:
   `LoginThrottle::check()` (5 failures per account / 25 per IP per 15 min → 429) → look up by username or email →
   `PasswordHasher::verify()` (against a dummy hash when the user doesn't exist, to equalise timing) → on failure
   `LoginThrottle::recordFailure()` + audit `auth.login_failed` + generic 401 → on success: rehash if needed,
   `session->regenerate()` (fixation defence), set `user_id`, `authenticated_at`, `last_seen`, `session_version`, a new
   `csrf_token`; audit `auth.login`.
3. **Every request:** `Security::enforceSessionPolicy()` + `requireAuth()` as in §3.
4. **Forced password change:** users created or reset by an admin have `must_change_password = 1`; every route except
   `/api/me`, `/api/me/password`, `/api/logout` answers 403 `password_change_required`, and the UI shows the change form.
5. **Password change:** `AdminController::changePassword()` checks the current password (throttled), applies
   `Validator::password()`, stores a new hash, clears the flag, **increments `session_version`** (signs out every other
   session), regenerates the session, audits `user.password_change`.
6. **Logout:** audit `auth.logout`, destroy session. The client also signs out visibly after the idle timeout.

### 4.2 User provisioning and four-eyes role approval
1. Admin creates a user: `UserController::store()`. The account is always created as **viewer** with
   `must_change_password = 1`; password policy enforced; audit `user.create`.
2. If a higher role was requested, a `role_requests` row is created (`pending`) and audited `role.request`.
   Requests can also be made later: `RoleApprovalController::store()` (one pending request per user, enforced by the
   unique generated column `pending_user_id`).
3. Approval: `RoleApprovalController::approve()` locks the request and the user; the approver must be neither the
   requester nor the affected user (403 `four_eyes_required`); the last active admin cannot be demoted; then the role
   is changed and audited `role.approve` + `user.role_change`.
4. Reject: `reject()` → `rejected`, or `cancelled` when called by the original requester.
5. Deactivate: `UserController::update(is_active=false)` increments `session_version` (immediate sign-out);
   self-deactivation and deactivating the last admin are refused. Admin reset: `resetPassword()`.
6. Break-glass: `scripts/create-admin.php` creates an admin directly (first admin, or recovery).

### 4.3 Positions, candidates and the pipeline
- Departments, positions, templates and candidates share `CrudController` (list with paging/filters, show, create,
  update, delete — every successful mutation is audited `<entity>.create|update|delete` with field names only).
- **Candidates** (`CandidateController`): can only be added to `open` positions; creation also inserts the first
  `stage_events` row (`NULL → applied`). `current_stage` is **not** writable through PATCH.
- **Stage changes:** `POST /api/candidates/{id}/stage` → `changeStage()` locks the candidate, checks
  `StageMachine::canTransition()` (409 `invalid_transition` with the allowed targets), updates `current_stage` and
  `stage_entered_at`, inserts a `stage_events` row (with optional note and actor), audits `candidate.stage_change`.
- **Stages:** `applied → screening → interview → offer → hired`; `rejected`/`withdrawn` from any active stage;
  `interview → screening` and `offer → interview` allowed (rework); `rejected`/`withdrawn → applied` (reopen);
  `hired` is final. Defined only in `Services/StageMachine.php` (the UI reads it from `/api/meta`).
- **Row-level access:** hiring managers only see candidates of positions where they are `hiring_manager_id`
  (`CandidateController::scope()`); viewers cannot read candidates at all.
- **Deletion** of a candidate cascades to their stage history (data-erasure requests); the audit row keeps only the id.

### 4.4 Audit
`AuditLogger::record(action, entityType, entityId, metadata, request, actorId)` inserts into `audit_log` with the actor,
IP and request id. Call it **inside** the mutation's transaction. Metadata holds ids, field names and transitions only,
never PII. Admins read it via `GET /api/audit` (filters: entity_type, action, entity_id, actor_id).

### 4.5 Analytics dashboard
`GET /api/reports/analytics?period=…&department_id=…` → `AnalyticsController::analytics()`:
- `ReportPeriod::resolve()` turns `ytd | last12 | all | year:YYYY` into `[from, to)` plus the comparison window.
- `kpis()` runs twice (period and comparison): applications, hires, avg time to hire, offer acceptance, hires per
  100 applications, positions filled, avg time to fill; plus current open positions and candidates in process.
- `monthly()` (zero-filled series), `yearly()`, `funnel()`, `departments()`, `positions()`, `sources()`.
- Definitions (also in README): a hire is dated by its `hired` stage event; time to hire = application → hire;
  offer acceptance = hires ÷ (hires + offers ending rejected/withdrawn); a position is *filled* by the hire that reaches
  its headcount (`ReportQueries::filledPositionsSql()`, a `ROW_NUMBER()` window); time to fill = created → filled.
- Rendered by `viewDashboard()` / `renderDashboard()` in `app.js`.

### 4.6 Time to fill, bottlenecks and Kaplan–Meier
`GET /api/reports/time-to-fill?period=…&department_id=…&long_days=90&type_days=30&stall_days=14` →
`TimeToFillController::timeToFill()`:
- `filledInPeriod()`, `openPositions()` → slow positions (≥ `long_days`), departments, position types (> `type_days`).
- `hireStageDurations()` uses `LEAD()` over `stage_events` to measure how long each hire spent in each stage;
  `postingLag()` measures opening → first application. Each wait is attributed to an owner via
  `TimeToFillController::STAGES` (posting → HRMIS; applied, offer → HR; screening, interview → HR manager).
- Stalled candidates: in process and longer than `stall_days` in their current stage.
- `survival()` — Kaplan–Meier (`Services/KaplanMeier.php`) for positions opened in the period: filled = event;
  still open = censored at today; closed unfilled = censored at `updated_at`. Returns median (+95% CI), share filled
  by 30/60/90/120 days, the curve, per-department medians, and `open_position_forecasts` computed from **all
  history** (department curve if ≥ 10 positions, else overall; withheld where fewer than 5 positions were ever
  observed that old or none filled later).
- Rendered by `viewTimeToFill()` / `renderTimeToFill()` / `survivalSection()` in `app.js`.

### 4.7 Health
`/healthz` never touches the database (liveness). `/readyz` runs `SELECT 1` and returns 503 when it fails, dropping the
broken connection so the next probe reconnects. Neither starts a session.

## 5. PHP file reference

### Entry points
| File | Purpose |
|---|---|
| `app/bootstrap.php` | Requires PHP ≥ 8.3; registers the `App\` autoloader (`App\Core\Router` → `app/Core/Router.php`); sets UTC and UTF-8. |
| `public/index.php` | HTTP front controller. Under `php -S` it also serves `index.html` and `/assets/*`. |
| `app/routes.php` | Returns a closure that registers every route on the `Router`. The CRUD loop at the top registers 5 routes per resource. |

### Core (`app/Core`)
| File | Responsibility | Key members |
|---|---|---|
| `App.php` | HTTP kernel: match route → security pipeline → controller → error mapping → headers → access log. | `create()`, `handle(Request)`, `databaseError()` |
| `Router.php` | Exact-match routes with `{id}` placeholders (positive integers only); validates option names. | `add/get/post/patch/delete()`, `match()`, `routes()` |
| `Request.php` | Immutable request: method, path, query, lower-cased headers, body, IP, session; per-request `attributes` (user, request id). | `fromGlobals()`, `json()` (1 MiB limit, object only), `queryInt()` (**clamps** to min/max; non-numeric → 422), `queryString()`, `user()`, `userId()` |
| `Response.php` | Status, headers, body. | `withHeader()`, `send()`, `json()` (tests) |
| `JsonResponse.php` | JSON factory with safe encoding flags. | `make()`, `noContent()`, `error()` |
| `HttpException.php` | Error that maps to a status, code, details and extra headers. Messages are client-safe. | constructor |
| `ValidationException.php` | 422 `validation_failed` with `details.field`. | constructor |
| `Config.php` | Environment configuration; every key may come from `KEY_FILE`. Unset `APP_ENV` means production. | `get/require/int/bool()`, `appEnv()`, `isProduction()`, `set()/reset()` (tests) |
| `Database.php` | Lazy shared PDO (native prepares, strict SQL mode, UTC). | `connection()`, `transaction(callable)`, `setConnection()` |
| `Migrator.php` | Applies `database/migrations/*.sql` in natural order with an advisory lock and SHA-256 checksums; re-running a statement that fails with "duplicate column/key" (1060/1061) is treated as already applied. | `run()`, `files()`, `splitStatements()` |
| `Session.php` | Abstract session API (get/set/remove/regenerate/destroy). | — |
| `NativeSession.php` | PHP sessions, started lazily (no cookie → no session row), `__Host-` cookie, Secure/HttpOnly/SameSite=Strict, strict mode. | `name()`, `regenerate()`, `destroy()` |
| `ArraySession.php` | In-memory session for tests/CLI (counts regenerations/destructions). | — |
| `DbSessionHandler.php` | `SessionHandlerInterface` storing **SHA-256 of the session id** in `sessions`. | `read/write/destroy/gc/validateId/updateTimestamp()` |
| `Logger.php` | JSON lines to stderr. Never pass PII. | `info/warning/error()`, `setEnabled()` |

### Middleware
| File | Responsibility |
|---|---|
| `app/Middleware/Security.php` | `applyHeaders()` (CSP `default-src 'none'`, nosniff, DENY, no-store, HSTS in production), `enforceSessionPolicy()` (30 min idle / 8 h absolute, configurable), `csrfToken()`, `requireCsrf()`, `requireJson()`, `requireAuth()` (DB reload, `session_version` check), `requirePermission()`. |

### Services (`app/Services`) — no HTTP, reusable, unit-tested
| File | Responsibility |
|---|---|
| `Validator.php` | Every input check throws `ValidationException`. `password()` (14–128 chars, upper/lower/digit, no 5-char runs, no username/email), `text()`, `optionalText()`, `email()`, `int()`, `enum()`, `bool()`, `username()`, `phone()`, `onlyKeys()` (rejects unknown fields). |
| `Rbac.php` | The role → permission matrix (`viewer` ⊂ `hiring_manager` ⊂ `recruiter` ⊂ `admin`). `can()`, `permissions()`, `ROLES`. |
| `StageMachine.php` | Pipeline stages and allowed transitions. `canTransition()`, `allowedFrom()`, `transitions()`. |
| `AuditLogger.php` | `record()` → `audit_log`. |
| `PasswordHasher.php` | Argon2id (bcrypt cost 4 only when `APP_ENV=testing`), `needsRehash()`, `dummyHash()`. |
| `LoginThrottle.php` | DB-backed failed-login limits: `check()`, `recordFailure()`, `recordSuccess()`. |
| `ReportPeriod.php` | Period keys → `[from, to)` and comparison window; `sql()` formats datetimes. |
| `KaplanMeier.php` | Product-limit estimator, Greenwood variance, log-log 95% bands. `estimate()`, `survivalAt()`, `timeTo()` (median etc.), `conditionalProbability()`, `medianRemaining()`. Verified against the Gehan 6-MP textbook values. |

### Controllers (`app/Controllers`)
| File | Endpoints | Notes |
|---|---|---|
| `CrudController.php` | base for index/show/store/update/destroy | Subclasses provide `table()`, `entity()`, `fields()`, `validate()`; optional `from()`, `idColumn()`, `selectList()`, `orderBy()`, `filters()`, `scope()` (row-level access), `insertDefaults()`, `afterCreate()`, `present()`. Helpers `like()` (escapes `%`/`_`) and `wants()` (validate on create, or when present on update). |
| `DepartmentController.php` | `/api/departments` | name (unique), description; lists open-position counts. |
| `PositionController.php` | `/api/positions` | department, title, status (`draft/open/on_hold/closed`), headcount, location, description, hiring manager (must be an active admin/recruiter/hiring manager); filters `department_id`, `status`, `q`. |
| `CandidateController.php` | `/api/candidates`, `/{id}/stage`, `/{id}/events` | See §4.3. `scope()` restricts hiring managers. |
| `TemplateController.php` | `/api/templates` | Message templates (outreach/interview/offer/rejection/other). |
| `AdminController.php` | `/api/session`, `/login`, `/logout`, `/me`, `/me/password` | See §4.1. `present()` shapes the user + permissions for the client. |
| `UserController.php` | `/api/users…` | See §4.2. `activeAdminCount()` is shared with role approvals. |
| `RoleApprovalController.php` | `/api/role-requests…` | See §4.2. |
| `AuditController.php` | `/api/audit` | Paged, filterable audit log (admins). |
| `ReportController.php` | `/api/reports/pipeline` | Simple current-pipeline snapshot (kept for API clients). |
| `AnalyticsController.php` | `/api/reports/analytics` | See §4.5. |
| `TimeToFillController.php` | `/api/reports/time-to-fill` | See §4.6. `STAGES`/`OWNERS` hold the bottleneck attribution. |
| `MetaController.php` | `/api/meta`, `/api/meta/hiring-managers` | Reference data for the UI (stages, transitions, roles, statuses, categories) and the hiring-manager picker. |
| `HealthController.php` | `/healthz`, `/readyz` | See §4.7. |
| `Concerns/ReportQueries.php` | trait | `scopeDepartment()` (sets `$this->dept` SQL + `:dept` param), `filledPositionsSql()`, `rows/row/scalar/keyed()` (bind only placeholders present in the SQL), `round()`, `ratio()`. |

### Scripts (`scripts/`)
| File | Purpose |
|---|---|
| `migrate.php` | Apply pending migrations; `--status` lists them. Exit 1 on failure. |
| `create-admin.php` | Break-glass admin creation (`--username --email --name`; password from `HIREPULSE_ADMIN_PASSWORD` or prompt). |
| `seed-dev.php` | Generates realistic multi-year demo data (`--years`, `--reset`, `--seed`); refuses unless `APP_ENV` is development/testing. |
| `deploy.sh` | Pull images for `APP_VERSION` (or `--build`), start DB, migrate, start app/web, verify `/readyz`. |
| `release.sh` | Cut a release from `CHANGELOG.md` (see §9). |
| `secret_scan.py` | Fails on committed credentials in files git would commit. |

## 6. API reference

| Method & path | Handler | Permission |
|---|---|---|
| `GET /healthz`, `GET /readyz` | `HealthController` | public, no session |
| `GET /api/session` | `AdminController::session` | public |
| `POST /api/login` | `AdminController::login` | public (CSRF required) |
| `POST /api/logout`, `GET /api/me`, `POST /api/me/password` | `AdminController` | signed in (allowed while a password change is pending) |
| `GET /api/meta` | `MetaController::index` | signed in |
| `GET /api/meta/hiring-managers` | `MetaController::hiringManagers` | `positions.write` |
| `GET/POST /api/departments`, `GET/PATCH/DELETE /api/departments/{id}` | `DepartmentController` | `departments.read` / `departments.write` |
| `… /api/positions…` | `PositionController` | `positions.read` / `positions.write` |
| `… /api/candidates…` (DELETE needs `candidates.delete`) | `CandidateController` | `candidates.read` / `candidates.write` |
| `POST /api/candidates/{id}/stage` | `CandidateController::changeStage` | `candidates.advance` |
| `GET /api/candidates/{id}/events` | `CandidateController::events` | `candidates.read` |
| `… /api/templates…` | `TemplateController` | `templates.read` / `templates.write` |
| `GET/POST /api/users`, `GET/PATCH /api/users/{id}`, `POST /api/users/{id}/password` | `UserController` | `users.read` / `users.write` |
| `GET/POST /api/role-requests` | `RoleApprovalController` | `roles.request` |
| `POST /api/role-requests/{id}/approve`, `/reject` | `RoleApprovalController` | `roles.approve` |
| `GET /api/audit` | `AuditController::index` | `audit.read` |
| `GET /api/reports/pipeline`, `/analytics`, `/time-to-fill` | `ReportController`, `AnalyticsController`, `TimeToFillController` | `reports.read` |

List endpoints accept `limit` (1–200, default 50) and `offset`, and return `{"data": [...], "meta": {"total", "limit", "offset"}}`.

| Role | Permissions (cumulative) |
|---|---|
| viewer | departments.read, positions.read, templates.read, reports.read |
| hiring_manager | + candidates.read, candidates.advance (own positions only) |
| recruiter | + candidates.write, candidates.delete, positions.write, templates.write |
| admin | + departments.write, users.read, users.write, roles.request, roles.approve, audit.read |

## 7. Data model

All tables are InnoDB, `utf8mb4_0900_ai_ci`; all `DATETIME` values are **UTC**.

```mermaid
erDiagram
  departments ||--o{ positions : has
  users |o--o{ positions : "hiring manager"
  positions ||--o{ candidates : receives
  candidates ||--o{ stage_events : "history (cascade delete)"
  users |o--o{ stage_events : actor
  users ||--o{ role_requests : "subject (restrict)"
  users |o--o{ templates : created_by
```

| Table | Purpose / important columns |
|---|---|
| `users` | Accounts. `role`, `is_active`, `must_change_password`, `session_version` (bump to revoke all sessions), unique username/email. |
| `departments` | Unique `name`. Delete blocked while positions reference it (409 `in_use`). |
| `positions` | `department_id`, `status`, `headcount`, `hiring_manager_id`, `created_at` = opening date (time to fill starts here). |
| `candidates` | PII. `position_id`, names, email (unique per position), `source`, `current_stage`, `stage_entered_at`, `created_at` = application date. |
| `stage_events` | Append-only stage history: `from_stage`, `to_stage`, `entered_at` (ms precision), `note`, `actor_id`. Source of truth for hire dates and stage durations. |
| `templates` | Message templates; unique `name`. |
| `role_requests` | Four-eyes role changes. `pending_user_id` (generated, unique) allows one pending request per user. |
| `audit_log` | Append-only. `actor_id` (no FK, survives users), `action`, `entity_type`, `entity_id`, `metadata` JSON, `ip`, `request_id`. |
| `sessions` | `id_hash` (SHA-256 of the session id), `data`, `expires_at`. |
| `login_attempts` | Failed/successful logins for throttling (pruned after a day). |
| `schema_migrations` | Applied migration versions and checksums (managed by `Migrator`). |

## 8. Web client (`public/assets/app.js`)

One IIFE, no build step, no dependencies. Sections in file order:

| Area | Functions |
|---|---|
| DOM helpers | `h()` (createElement + textContent only — **never innerHTML**), `put()` (replaceChildren that skips null), `labelize()`, `fmtDate()`, `daysSince()`, `badge()`, `toast()`, `can(permission)` |
| API client | `api(method, path, body)` adds `X-CSRF-Token`, handles 401 (back to login), `password_change_required`, CSRF refresh; `refreshSession()`; idle timer `resetIdleTimer()` |
| Components | `table()`, `pager()`, `openDialog()`, `confirmDialog()`, `formDialog()` (field specs + inline server validation errors), `pageHead()`, `hashParams()` |
| Auth screens | `renderLogin()`, `passwordForm()`, `renderPasswordChange()`, `logout()` |
| Shell & routing | `routes` map (hash routes `#/dashboard`, `#/time-to-fill`, …, each with a permission), `renderShell()`, `route()`, `start()` |
| Charts | `s()` (SVG), `fmt`, `niceTicks()`, `responsive()` (ResizeObserver redraw), `legend()`, `showTip()`, `lineChart()`, `columnChart()`, `barList()`, `meter()`, `dataTable()`, `kpiTile()`, `section()`, `chartCard()`, `stackedBars()`, `survivalChart()` |
| Views | `viewDashboard`/`renderDashboard`, `viewTimeToFill`/`renderTimeToFill`/`survivalSection`, `viewPositions`, `viewCandidates` (+ `candidateDetail`, board view), `viewDepartments`, `viewTemplates`, `viewUsers`, `viewApprovals`, `viewAudit`, `viewAccount` |

`app.css` defines theme variables (light/dark via `prefers-color-scheme`), the validated chart palette
`--series-1…5` (used through classes `.s1….s5`), and component styles. The UI must work under the CSP
`script-src 'self'; style-src 'self'`: no inline scripts, no `style="…"` attributes in markup (setting
`element.style.width` from JS is fine).

## 9. Scripts, build, deploy and release

- **Images** (`Dockerfile`): `app` = `php:8.4-fpm-alpine` + `pdo_mysql`, `opcache`, hardened `php.ini`
  (`exec`/`shell_exec`/`proc_open` disabled), runs as `www-data`. `web` = `nginx-unprivileged` (1.31) + `index.html`
  + `assets/`; resolves `app` at request time (`resolver 127.0.0.11`).
- **Deploy:** `set -a; . ./.env; set +a; scripts/deploy.sh` (pulls `APP_VERSION`) or `scripts/deploy.sh --build`
  (local build tagged `local`). Migrations run before the new containers start.
- **Release:** add `## X.Y.Z` to `CHANGELOG.md`, then `scripts/release.sh X.Y.Z --dry-run`, then without `--dry-run`.
  It bumps `.env.example`, runs gates, commits, tags, waits for CI (which scans and publishes images to GHCR), checks the
  images are pullable, and creates the GitHub release.
- **CI** (`.github/workflows/ci.yml`): PHP lint → Python compile → shell syntax → `static_check.py` → `secret_scan.py` →
  `php tests/run.php` against MySQL → build both images → Trivy (fails on fixable HIGH/CRITICAL) → smoke test → publish.

## 10. Tests

```sh
php tests/run.php                       # unit tests only (no DB configured)
APP_ENV=testing DB_HOST=127.0.0.1 DB_PORT=33061 DB_NAME=hirepulse_test DB_USER=hirepulse DB_PASS=… php tests/run.php
php tests/run.php TimeToFill            # filter by Class::method substring
python3 tests/static_check.py           # required security markers + forbidden patterns
```

- `tests/run.php` discovers `tests/Unit/*Test.php` and `tests/Integration/*Test.php`, runs every public `test*` method.
- `TestCase` provides `assertSame/True/False/Null/Contains/Count/StringContains/Throws`, `skip()`, `fail()`.
- `IntegrationTestCase` rebuilds the schema once per run (drops every table — hence the `_test` database name guard),
  truncates tables before each test, and drives the real kernel: `call($method, $uri, $body)` (adds host, JSON
  content type and the CSRF token), `createUser()`, `loginAs($role)`, `login()`, `auditRows($action)`,
  `createDepartment()`, `createPosition()`, `candidateWithPath()` (candidate with an explicit dated stage history).

| Suite | Covers |
|---|---|
| Unit: Validator, Security, Router, Domain, ReportPeriod, KaplanMeier | validation rules, CSRF/session expiry/headers, routing + every route protected, RBAC, stage machine, migrations, config, request parsing, periods, KM against published values |
| Integration: HealthAndKernel, Auth, CrudAndRbac, Candidate, UserAdministration, Analytics, TimeToFill | probes, error mapping, login/throttle/expiry/revocation, CRUD + audit + RBAC, pipeline rules + hiring-manager scope, four-eyes approvals, analytics and time-to-fill numbers on hand-computed fixtures, demo-data integrity |

## 11. How to make common changes

**Add an endpoint**
1. Add a public method `(Request $request, array $params): Response` to a controller (or a new controller in `app/Controllers`).
2. Register it in `app/routes.php` with a `permission` (the unit test `testEveryApplicationRouteIsProtected` fails otherwise).
3. Validate input with `Validator::onlyKeys()` + the typed validators; throw `HttpException` for business-rule errors.
4. Wrap writes in `Database::transaction()` and call `AuditLogger::record()` inside it.
5. Add an integration test using `$this->call()`.

**Add a CRUD resource:** create a migration for the table; subclass `CrudController` implementing `table()`,
`entity()`, `fields()`, `validate()` (use `self::wants()` so PATCH validates only supplied fields); add a line to the
`$resources` array in `routes.php`; add permissions to `Rbac`; add a view in `app.js` (copy `viewDepartments`).

**Change the database:** add `database/migrations/00N_description.sql` (three digits, lower-case). Use
`CREATE TABLE IF NOT EXISTS` or `ALTER TABLE … ADD COLUMN/ADD INDEX` (re-runnable). **Never edit an applied migration**
— the checksum check refuses to run. Run `php scripts/migrate.php`.

**Add a permission or role:** edit the arrays in `Services/Rbac.php`; for a new role also extend the `ENUM` columns in a
migration (`users.role`, `role_requests.*_role`) and `Rbac::ROLES`.

**Change the pipeline:** edit `StageMachine::STAGES/TRANSITIONS`, the `ENUM`s on `candidates.current_stage` and
`stage_events.*` (migration), and the funnel stage list in `AnalyticsController::funnel()` /
`TimeToFillController::STAGES` if relevant. The UI picks transitions up from `/api/meta`.

**Change bottleneck attribution or thresholds:** edit `TimeToFillController::STAGES` (owner per stage) and `OWNERS`
(labels). Default thresholds are the `queryInt('long_days' | 'type_days' | 'stall_days', …)` defaults in
`timeToFill()`; the UI passes none, so it uses those defaults.

**Change session timeouts:** environment `SESSION_IDLE_SECONDS` / `SESSION_ABSOLUTE_SECONDS` (no code change).

**Add a dashboard chart:** add the data to the controller response (aggregate in SQL, return no PII), then render with
the existing components (`lineChart`, `columnChart`, `barList`, `stackedBars`, `survivalChart`) inside `chartCard()`,
and always add a `dataTable()` view. Use series classes `s1…s5` only (validated palette); never one chart with two y-axes.

## 12. Conventions and pitfalls

- **Named placeholders may appear only once per statement** (native prepared statements). That is why
  `filledPositionsSql(false)` exists and why searches use `:q1 :q2 :q3`. `ReportQueries::rows()` binds only the
  placeholders present in the SQL.
- **Integers in `LIMIT`/`OFFSET` and `INTERVAL`** are interpolated after validation, never taken raw from input.
- **Table and column names in SQL** come from code constants only; user input reaches SQL only through bound parameters.
- **`Request::queryInt()` clamps** out-of-range numbers (e.g. `limit=999` → 200); only non-numeric values are 422.
- **JSON whole floats decode as integers** (`15.0` is sent as `15`); compare numbers loosely in clients and tests.
- **Time zone:** PHP and MySQL sessions run in UTC; the UI converts for display. "Current month/quarter" in charts is UTC.
- **Audit inside the transaction**, never after it; metadata without PII.
- **Never log PII**: `Logger` context gets ids and codes only; the access log omits query strings.
- **The UI cannot use `innerHTML`, inline scripts or inline style attributes** (CSP and `static_check.py` enforce it).
- **Hiring managers' row scope** lives in `CandidateController::scope()` and applies to list, show, update, stage and events.
- **Demo data** is generated, not real: findings on it describe the simulation parameters in `scripts/seed-dev.php`.
- After changing PHP or JS for the Docker stack, rebuild (`scripts/deploy.sh --build`); static assets revalidate via ETag.
