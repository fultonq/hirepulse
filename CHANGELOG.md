# Changelog

## Unreleased

### Added
- **Hiring analytics dashboard** (new home page) with period (year to date, last 12 months, a calendar
  year, all time) and department filters. It has KPI tiles with change against the comparison period;
  year-over-year cumulative hires and monthly applications; an annual comparison table; quarterly hires and
  time-to-hire trends; department and source breakdowns; the stage funnel; and a positions table with fill
  progress. Every chart has hover and keyboard tooltips and a data table, and uses a colour-blind-safe
  palette validated for light and dark mode.
- `GET /api/reports/analytics` (permission `reports.read`; aggregates only, no candidate PII).
- **Time to fill & bottlenecks page** and `GET /api/reports/time-to-fill`. It covers:
  - positions filled after 90+ days or still open after 90+ days;
  - departments by time to fill, with how many positions took 90+ days;
  - position types averaging more than 30 days;
  - time-to-hire split into step waits attributed to HR, HR manager and HRMIS (overall and per department);
  - candidates stalled in a stage.
  Thresholds are configurable per request.
- **Kaplan–Meier time to fill** (pure PHP `App\Services\KaplanMeier`, Greenwood variance, log-log 95% CIs).
  It counts still-open and cancelled positions as censored instead of dropping them. Adds the median time to
  fill with its confidence interval, the share filled by 30/60/90/120 days, a survival curve, per-department
  medians, and each open position's chance of filling in the next 30 days. Verified against the published
  Gehan 6-MP estimates.
- Migration `002_analytics_indexes`.

### Changed
- `scripts/seed-dev.php` now generates realistic multi-year history (`--years`, `--reset`, `--seed`):
  6 departments, about 8,000 applicants and 200+ hires over 3 years plus the current year to date,
  with department-specific bottlenecks, requisition posting delays and hard-to-fill roles.
- The migrator treats "duplicate key/column name" errors as already applied, so `ALTER TABLE ... ADD INDEX`
  migrations can be re-run safely after a partial failure.

### Fixed
- `scripts/deploy.sh --build` tagged local builds with the release version from `APP_VERSION`, shadowing
  the published images locally; local builds are now tagged `local`.

## 1.0.1 — 2026-11-29

### Changed
- `scripts/deploy.sh` now pulls the published images (`ghcr.io/fultonq/hirepulse-app` and
  `hirepulse-web`) at `APP_VERSION` instead of building on the server. Use `--build` to build
  from the checkout instead. Deploying without `APP_VERSION`, or with `latest`, is refused.
- `docker-compose.prod.yml` image names default to GHCR; `.env.example` sets `APP_VERSION`.

## 1.0.0 — 2026-11-29

First complete production release. See `docs/REVISION_NOTES.md` for the mapping from the
final-revision requirements to the implementation and the defects corrected.
