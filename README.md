# HirePulse

Hiring-pipeline management: departments, open positions, candidates moving through a
validated stage pipeline, communication templates, user administration with four-eyes
role approvals, an append-only audit log, and pipeline reporting.

- **Backend:** PHP 8.3+ (no third-party runtime dependencies), MySQL 8.4
- **Frontend:** dependency-free single-page app served by nginx under a strict CSP
- **Runtime:** two hardened containers (`app` = PHP-FPM, `web` = unprivileged nginx) + MySQL

## Quick start (Docker)

```sh
cp .env.example .env            # then replace every change-me value (openssl rand -base64 32)
set -a; . ./.env; set +a        # export the variables for deploy.sh
scripts/deploy.sh               # pull APP_VERSION images, start DB, migrate, start app/web, verify /readyz
scripts/deploy.sh --build       # alternative: build the images from this checkout instead of pulling

# Create the first administrator (prompted password must meet the policy):
docker compose -f docker-compose.prod.yml exec app php scripts/create-admin.php \
  --username=jdoe --email=jdoe@example.com --name="Jane Doe"
```

Inside the production image `shell_exec` is disabled, so the hidden password prompt falls back to
echoing input; prefer `read -rs HIREPULSE_ADMIN_PASSWORD; export HIREPULSE_ADMIN_PASSWORD` and pass it
with `exec -e HIREPULSE_ADMIN_PASSWORD app php scripts/create-admin.php ...`.

By default `deploy.sh` pulls `ghcr.io/fultonq/hirepulse-app` and `hirepulse-web` at the release tag in
`APP_VERSION` (e.g. `v1.0.0`; there is deliberately no `latest` tag). To upgrade, change `APP_VERSION`
and run it again: migrations are applied before the new containers start. Override `APP_IMAGE` /
`WEB_IMAGE` to deploy from another registry.

The UI is published on `HTTP_BIND:HTTP_PORT` (default `127.0.0.1:8080`). Put a TLS-terminating
reverse proxy or load balancer in front of it and set `APP_URL` to the public origin.

Docker Compose reads `.env` automatically, so later commands such as
`docker compose -f docker-compose.prod.yml logs app` work from the project directory.

## Local development without Docker

Requires PHP 8.3+ with `pdo_mysql` and `mbstring`, and a MySQL 8.4 database.

```sh
export APP_ENV=development SESSION_SECURE_COOKIE=false \
       DB_HOST=127.0.0.1 DB_NAME=hirepulse DB_USER=hirepulse DB_PASS=...
php scripts/migrate.php
php scripts/seed-dev.php          # optional demo data: 3 years + year to date (refuses to run in production)
php scripts/create-admin.php --username=dev --email=dev@example.test
php -S 127.0.0.1:8000 -t public public/index.php
```

## Demo data and analytics

`scripts/seed-dev.php` generates fictitious hiring history for development and demos (it refuses to run
unless `APP_ENV` is `development` or `testing`, and never creates user accounts):

```sh
php scripts/seed-dev.php --reset            # 3 full years + this year to date, 6 departments
php scripts/seed-dev.php --reset --years=5  # longer history; --seed=N for a different dataset
# Against the Docker stack:
docker compose -f docker-compose.prod.yml exec -e APP_ENV=development app php scripts/seed-dev.php --reset
```

The simulation follows the pipeline rules and models a growing company: more requisitions and
applicants each year, faster hiring and better offer acceptance over time, seasonal peaks,
department-specific pace, hard-to-fill roles, cancelled requisitions and source quality differences.

The **Analytics** dashboard (the home page for anyone with `reports.read`) shows, for the selected
period and department:

- **KPIs** with change against the comparison period: hires, applications, average time to hire,
  offer acceptance, average time to fill, hires per 100 applications, positions filled, and open positions.
- **Year over year:** cumulative hires and monthly applications, one line per year, plus an annual comparison table.
- **Quarterly trends** in hires and time to hire; **department** and **source** breakdowns; the **stage funnel**;
  and every **position** open during the period with fill progress and time to fill.

The **Time to fill** page answers *which positions, departments and job types are slow, and where the
time goes*:

- positions filled after **90+ days** or still open after 90+ days, with the step that held each one up;
- departments by time to fill (how many of their positions took 90+ days, and whether the average is 90+);
- position types (job titles) whose average time to fill exceeds **30 days**;
- **bottlenecks**: the time-to-hire of the period's hires split into the wait at each step, attributed
  to the owner of the next action, overall and per department; plus candidates **stalled** more than 14
  days in their current stage.

| Wait | Owner |
|---|---|
| Position opened → first application (publishing & distribution) | HRMIS |
| Applied → screening (application review) | HR (recruiters) |
| Screening → interview (shortlist & scheduling) | HR manager / hiring manager |
| Interview → offer (decision & offer approval) | HR manager / hiring manager |
| Offer → hired (offer paperwork, acceptance, onboarding record) | HR (recruiters) |

**Time to fill including open positions (Kaplan–Meier).** Averages over *filled* positions ignore the
ones still open, which biases them towards quick fills. The page therefore also shows a Kaplan–Meier
survival estimate (`App\Services\KaplanMeier`, pure PHP, verified against the published Gehan 6-MP
estimates and R's log-log confidence limits). It covers positions opened in the period, followed until today:

- *event* = filled, at the hire that reached headcount; *censored* = still open (at today) or closed
  without filling (at its last update). Treating cancellations as censored assumes they would otherwise
  have behaved like the rest; they are counted separately so this can be judged.
- Reported: median time to fill with a 95% confidence interval (Greenwood variance, log-log bands), share
  filled by 30/60/90/120 days, days until 75% / 90% are filled, the median you would get by ignoring
  open positions (for comparison), the survival curve, and per-department medians (flagged under 10 positions).
- **Open-position forecasts:** each open position's chance of filling in the next 30 days and its likely
  remaining days, computed from all positions on record: the department's curve when it rests on at least 10
  positions, otherwise all departments. No forecast is given where fewer than 5 positions were ever
  observed open that long, or none filled later, so an empty tail is never reported as "0%".

This attribution is a model of a typical process: edit `TimeToFillController::STAGES` to match yours.
Thresholds can be changed per request (`long_days`, `type_days`, `stall_days` on
`GET /api/reports/time-to-fill`).

Definitions: a hire is dated by its move to *hired*; time to hire runs from application to hire; offer
acceptance is hires ÷ (hires + offers that ended rejected or withdrawn); a position is filled when the
hire that reaches its headcount happens; time to fill runs from the position's creation to that hire.
Partial periods are labelled: year-over-year lines stop at the last complete month and the current
quarter is drawn faded.

## Tests and release gates

```sh
# Disposable test database (the suite DROPS all tables in it):
docker run -d --name hirepulse-test-db -p 127.0.0.1:33061:3306 \
  -e MYSQL_DATABASE=hirepulse_test -e MYSQL_USER=hirepulse -e MYSQL_PASSWORD=test-password \
  -e MYSQL_ROOT_PASSWORD=root-test mysql:8.4

APP_ENV=testing DB_HOST=127.0.0.1 DB_PORT=33061 DB_NAME=hirepulse_test \
  DB_USER=hirepulse DB_PASS=test-password php tests/run.php      # unit + integration
php tests/run.php Validator                                      # filter by Class::method
python3 tests/static_check.py                                    # security-control tripwires
python3 scripts/secret_scan.py                                   # committed-credential scan
```

Integration tests refuse to run unless `APP_ENV=testing` and `DB_NAME` ends in `_test`; without
`DB_NAME` they are skipped and only unit tests run.

CI (`.github/workflows/ci.yml`) runs PHP lint, Python compile, shell syntax, the static checks,
the secret scan and the full test suite against MySQL 8.4; then builds both images, scans them
with Trivy (failing on fixable HIGH/CRITICAL), smoke-tests the read-only containers, and
publishes to GHCR on pushes to `main` and version tags.

## Releasing

```sh
# 1. Add a "## 1.0.2 — YYYY-MM-DD" section to CHANGELOG.md (it becomes the release notes).
scripts/release.sh 1.0.2 --dry-run   # 2. run every check, preview notes, change nothing
scripts/release.sh 1.0.2             # 3. release
```

From an up-to-date, clean `main` (only `CHANGELOG.md` may be modified), the script sets `APP_VERSION`
in `.env.example`, runs the local gates, commits, pushes, tags, waits for the tag's CI run (which scans
and publishes the images), checks the images are publicly pullable, and then creates the GitHub release.
If CI fails, no release is created; fix forward on `main` and release the next patch version.

## Configuration

| Variable | Default | Purpose |
|---|---|---|
| `APP_ENV` | `production` | `production`, `development` or `testing`. Unset means production. |
| `APP_URL` | – | Public origin (e.g. `https://hire.example.com`), accepted for CSRF Origin checks. |
| `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS` | `127.0.0.1` / `3306` / – / – / – | Database connection. |
| `SESSION_IDLE_SECONDS` | `1800` | Idle session expiry (30 min). |
| `SESSION_ABSOLUTE_SECONDS` | `28800` | Absolute session lifetime (8 h). |
| `SESSION_SECURE_COOKIE` | `true` | `__Host-` + `Secure` cookie. Set `false` only for plain-HTTP local dev. |
| `LOGIN_MAX_FAILURES_PER_USER` / `_PER_IP` | `5` / `25` | Failed sign-ins allowed per window. |
| `LOGIN_WINDOW_SECONDS` | `900` | Throttle window. |

Every variable can also be supplied as `NAME_FILE=/path/to/secret` (Docker/Kubernetes secrets).

## Roles

| Permission | viewer | hiring_manager | recruiter | admin |
|---|:-:|:-:|:-:|:-:|
| Read departments, positions, templates, reports | ✓ | ✓ | ✓ | ✓ |
| Read candidates, move candidates between stages | | ✓ (own positions) | ✓ | ✓ |
| Create/edit/delete candidates, positions, templates | | | ✓ | ✓ |
| Manage departments and users, audit log, role requests and approvals | | | | ✓ |

New accounts start as **viewer** with a temporary password that must be changed at first sign-in.
Any other role is a role request that takes effect only after approval by a *different*
administrator who is also not the affected user.

## API overview

All endpoints are JSON under `/api`. Unsafe methods require the `X-CSRF-Token` header (from
`GET /api/session`) and `Content-Type: application/json`. Errors are
`{"error": "...", "code": "...", "details": {...}}`.

| Endpoint | Notes |
|---|---|
| `GET /healthz` | Liveness, dependency-free. |
| `GET /readyz` | Readiness: `SELECT 1`, 503 when the database is unavailable. |
| `GET /api/session`, `POST /api/login`, `POST /api/logout`, `GET /api/me`, `POST /api/me/password` | Authentication. |
| `GET/POST /api/{departments,positions,candidates,templates}`, `GET/PATCH/DELETE …/{id}` | CRUD with `limit`, `offset`, `q` and per-resource filters. |
| `POST /api/candidates/{id}/stage`, `GET /api/candidates/{id}/events` | Pipeline transitions and history. |
| `GET/POST /api/users`, `GET/PATCH /api/users/{id}`, `POST /api/users/{id}/password` | Administration. |
| `GET/POST /api/role-requests`, `POST /api/role-requests/{id}/{approve,reject}` | Four-eyes role changes. |
| `GET /api/reports/analytics?period=ytd\|last12\|all\|year:YYYY&department_id=N` | KPIs vs the comparison period, monthly/yearly trends, funnel, and breakdowns by department, position and source (aggregates only, no PII). |
| `GET /api/reports/time-to-fill?period=…&department_id=N&long_days=90&type_days=30&stall_days=14` | Slow positions, departments and position types; stage bottlenecks attributed to HR, HR manager and HRMIS; stalled candidates. |
| `GET /api/audit`, `GET /api/reports/pipeline`, `GET /api/meta` | Audit trail, current pipeline snapshot, reference data. |

## Project layout

```
app/Core          kernel, router, request/response, sessions, database, migrator, logger
app/Middleware    Security: headers, session expiry, CSRF, authentication, RBAC
app/Services      validation, RBAC matrix, stage machine, audit logging, password hashing, login throttle
app/Controllers   HTTP endpoints (CrudController provides audited CRUD)
app/routes.php    route table with per-route permissions
database/migrations  versioned, idempotent SQL
public/           index.php front controller, static UI (index.html, assets/)
scripts/          migrate, create-admin, seed-dev, deploy, secret_scan
docker/           nginx and PHP-FPM configuration
tests/            dependency-free runner, unit and integration suites, static checks
docs/             production readiness checklist and revision notes
```

See [docs/system.md](docs/system.md) for how the system works (workflows, file-by-file reference, how to make
changes), [SECURITY.md](SECURITY.md) for the security model and
[docs/PRODUCTION_CHECKLIST.md](docs/PRODUCTION_CHECKLIST.md) for the go-live checklist.
