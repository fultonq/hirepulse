# Production readiness checklist

Items the code cannot do for you. Complete and sign off each before go-live.

## Infrastructure
- [ ] TLS terminated at a reverse proxy / load balancer (TLS 1.2+); HTTP redirected to HTTPS.
- [ ] `APP_URL` set to the public origin; `SESSION_SECURE_COOKIE=true` (default).
- [ ] `DB_PASS` and `MYSQL_ROOT_PASSWORD` are long random values from a managed secret store
      (use `*_FILE` variables with Docker/Kubernetes secrets where possible). `.env` is never committed.
- [ ] Base images pinned by digest in the Dockerfile/CI; scanner versions reviewed.
- [ ] If not running under Docker's embedded DNS (e.g. Kubernetes), update the `resolver` in
      `docker/nginx/default.conf` to the cluster DNS service.
- [ ] Least-privilege database account: the application user needs `SELECT, INSERT, UPDATE, DELETE`
      on application tables (only `SELECT, INSERT` on `audit_log`); run migrations with a separate DDL-capable account.

## Operations
- [ ] Container logs (JSON lines on stderr) shipped to centralised logging, with retention policy.
- [ ] Alerts on: `/readyz` failures, HTTP 5xx rate, `rate_limited` and `auth.login_failed` spikes,
      `database_unavailable` errors, container restarts.
- [ ] Automated, encrypted MySQL backups; **a restore has been tested** and the recovery time recorded.
- [ ] Runbook for rotating the database password and for revoking a compromised account
      (deactivate the user: all sessions end immediately).

## Security and compliance
- [ ] First administrator created with `scripts/create-admin.php`; at least two administrators exist
      (role approvals require a second administrator).
- [ ] Access-control tests reviewed for your role assignments (`tests/Integration/CrudAndRbacTest.php`).
- [ ] Privacy review: lawful basis, candidate data retention period, erasure procedure
      (delete the candidate record), privacy notice for applicants.
- [ ] Independent penetration test completed and findings resolved.
- [ ] `scripts/seed-dev.php` is never run against production (it refuses unless `APP_ENV` is development/testing).
- [ ] CI pipeline green: lint, static checks, secret scan, tests, image scan.
