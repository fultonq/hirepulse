# Security policy

## Reporting a vulnerability

Report vulnerabilities privately to the deployment's security contact, not in public issues.
Never include candidate PII in tickets, logs or screenshots. Only the latest deployed release is supported.

## Security model

Authentication, RBAC, CSRF protection, audit logging, session expiry and role approvals are
**server-side controls** and must stay that way. The UI hides actions a user cannot perform only as
a convenience; every request is authorised again by the server.

| Control | Implementation |
|---|---|
| Passwords | Argon2id (`PasswordHasher`), rehash on login. Policy: 14–128 characters (Unicode-aware), upper-case + lower-case + digit, no 5+ repeated characters, must not contain username/email (`Validator::password`). Enforced on admin provisioning, admin reset, self-service change and CLI bootstrap. |
| Sign-in | Generic error for unknown user / wrong password / inactive account; dummy-hash verification equalises timing; database-backed throttling per account (5) and per IP (25) per 15 minutes; failures are audited. |
| Sessions | Stored in MySQL as SHA-256 hashes of the identifier; `__Host-` cookie, `Secure`, `HttpOnly`, `SameSite=Strict`, strict mode. ID regenerated on login and password change. Expire after 30 minutes idle or 8 hours absolute; `last_seen` refreshed every request. `session_version` revokes all sessions on password change, admin reset and deactivation. |
| CSRF | Per-session synchronizer token in `X-CSRF-Token`, compared with `hash_equals`; Origin must match the host or `APP_URL`; unsafe requests with a body must be `application/json`. Login is CSRF-protected too. |
| Authorisation | Per-route permission (every non-public route declares one; a unit test enforces this). The user is reloaded from the database on every request, so deactivation and role changes apply immediately. Hiring managers are restricted to candidates of positions they manage. Viewers cannot read candidate PII. |
| Role changes | Requested by one administrator, approved by another who is neither the requester nor the affected user; one pending request per user (database-enforced); the last active administrator cannot be demoted or deactivated. |
| Audit | Every successful create/update/delete, stage change, role request/approval/rejection, user change, password change/reset and sign-in/out is written to `audit_log` in the same transaction as the change. Metadata holds identifiers, field names and transitions, never PII values. |
| Input/output | Strict validation with unknown-field rejection; native prepared statements; LIKE wildcards escaped; JSON responses with `nosniff`; UI built without `innerHTML`. |
| Headers | API: `default-src 'none'` CSP, `X-Frame-Options: DENY`, `no-store`, HSTS in production. UI: `script-src 'self'; style-src 'self'`, no inline code. |
| Containers | Non-root, read-only root filesystem, `cap_drop: ALL`, `no-new-privileges`, database on an internal network; PHP hardening (`expose_php=Off`, dangerous functions disabled, no `allow_url_fopen`); nginx exposes only the front controller and static assets. |
| Supply chain | No third-party runtime dependencies; CI secret scan and Trivy image scan block publishing. |

## Data protection

- Candidate records can be permanently deleted (stage history cascades) to honour erasure requests;
  the audit trail keeps only the candidate ID.
- Access logs omit query strings because search terms can contain names or email addresses.
- Database errors are logged by SQLSTATE and driver code only, because messages may echo values.

## Known limitations

- `scripts/create-admin.php` is a break-glass path for operators with shell access to the app container.
- PHP sessions stored in the database are not locked; concurrent requests from one browser can
  overwrite each other's session writes (the only frequently written value is `last_seen`).
- The audit log is append-only by convention. For tamper resistance, grant the application's
  database user only `INSERT, SELECT` on `audit_log` and ship the table to an external log store.
