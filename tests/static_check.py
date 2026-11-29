#!/usr/bin/env python3
"""Static release gate: verifies that required security controls are present in the source.

These are tripwires against accidental removal; behaviour is verified by tests/run.php.
Run from anywhere: python3 tests/static_check.py
"""
from __future__ import annotations

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent

REQUIRED: dict[str, list[str]] = {
    "app/routes.php": ["'/healthz'", "'/readyz'"],
    "app/Core/App.php": ["Security::requireCsrf", "Security::enforceSessionPolicy", "Security::requireAuth", "Security::requirePermission"],
    "app/Middleware/Security.php": ["Content-Security-Policy", "hash_equals", "SESSION_IDLE_SECONDS', 1800", "SESSION_ABSOLUTE_SECONDS', 28800", "'last_seen'"],
    "app/Controllers/AdminController.php": ["->regenerate()", "'authenticated_at'", "'last_seen'", "LoginThrottle::check"],
    "app/Controllers/HealthController.php": ["SELECT 1", "503"],
    "app/Controllers/CrudController.php": ["'.create'", "'.update'", "'.delete'", "AuditLogger::record"],
    "app/Controllers/RoleApprovalController.php": ["four_eyes_required", "AuditLogger::record"],
    "app/Controllers/UserController.php": ["Validator::password", "AuditLogger::record"],
    "app/Core/NativeSession.php": ["__Host-", "'httponly' => true", "'samesite' => 'Strict'", "session.use_strict_mode"],
    "docker-compose.prod.yml": ["read_only: true", "no-new-privileges:true", "cap_drop:", "internal: true"],
    "scripts/migrate.php": ["Migrator"],
    "app/Core/Migrator.php": ["schema_migrations", "GET_LOCK", "checksum"],
    "docker/php/php.ini": ["expose_php = Off", "display_errors = Off"],
    "docker/nginx/security-headers.conf": ["Content-Security-Policy", "frame-ancestors 'none'"],
    ".github/workflows/ci.yml": ["php tests/run.php", "static_check.py", "secret_scan.py", "trivy"],
}

# Patterns that must never appear in shipped application code.
FORBIDDEN: list[tuple[str, str, str]] = [
    ("public/assets", r"\.innerHTML\s*=|insertAdjacentHTML|document\.write\(|\beval\(", "unsafe DOM sink"),
    ("app", r"\$_(GET|POST|REQUEST|COOKIE)\[", "superglobal access outside Request/NativeSession"),
    ("app", r"\b(var_dump|print_r|phpinfo)\s*\(", "debug output"),
    ("app", r"->query\([^)]*\$(?!this|db)\w+", "possible SQL built from a variable in query()"),
]
FORBIDDEN_ALLOW = {"app/Core/NativeSession.php", "app/Core/Request.php"}


def main() -> int:
    failures: list[str] = []
    for rel, needles in REQUIRED.items():
        path = ROOT / rel
        if not path.is_file():
            failures.append(f"missing file: {rel}")
            continue
        text = path.read_text(encoding="utf-8")
        failures += [f"{rel}: required marker not found: {n!r}" for n in needles if n not in text]

    for base, pattern, label in FORBIDDEN:
        for path in sorted((ROOT / base).rglob("*")):
            rel = path.relative_to(ROOT).as_posix()
            if not path.is_file() or rel in FORBIDDEN_ALLOW or path.suffix not in {".php", ".js"}:
                continue
            for lineno, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
                stripped = line.strip()
                if stripped.startswith(("*", "//", "#", "/*")):
                    continue
                if re.search(pattern, line):
                    failures.append(f"{rel}:{lineno}: {label}")

    if (ROOT / "database" / "seed.sql").exists():
        failures.append("database/seed.sql must not ship; use scripts/seed-dev.php (refuses to run in production)")

    if failures:
        print("Static release checks FAILED:", *failures, sep="\n  ")
        return 1
    print(f"Static release checks passed ({sum(map(len, REQUIRED.values()))} markers, {len(FORBIDDEN)} forbidden patterns).")
    return 0


if __name__ == "__main__":
    sys.exit(main())
