#!/usr/bin/env python3
"""Fail if likely credentials are committed. High-signal patterns only, to keep the gate trustworthy.

Usage: python3 scripts/secret_scan.py [path ...]   (defaults to the repository root)
"""
from __future__ import annotations

import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SKIP_DIRS = {".git", "node_modules", "vendor", "__pycache__"}
SKIP_FILES = {"scripts/secret_scan.py"}

PATTERNS = {
    "private key": re.compile(r"-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----"),
    "AWS access key": re.compile(r"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b"),
    "GitHub token": re.compile(r"\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{36,}\b|\bgithub_pat_[A-Za-z0-9_]{60,}\b"),
    "Slack token": re.compile(r"\bxox[abprs]-[A-Za-z0-9-]{10,}\b"),
    "Stripe live key": re.compile(r"\b[sr]k_live_[A-Za-z0-9]{20,}\b"),
    "Google API key": re.compile(r"\bAIza[0-9A-Za-z_\-]{35}\b"),
    "Anthropic API key": re.compile(r"\bsk-ant-[A-Za-z0-9_\-]{20,}\b"),
    "OpenAI API key": re.compile(r"\bsk-(?:proj-)?[A-Za-z0-9]{32,}\b"),
    "credential in URL": re.compile(r"\b[a-z][a-z0-9+.-]*://[^\s:/@]+:[^\s@/]{6,}@[^\s]+", re.I),
}


def candidate_files(roots: list[Path]) -> list[Path]:
    """Files that would be committed: tracked or untracked-but-not-ignored when inside a git
    work tree (so a local, gitignored .env is fine); every file otherwise."""
    try:
        out = subprocess.run(
            ["git", "-C", str(ROOT), "ls-files", "-z", "--cached", "--others", "--exclude-standard"],
            check=True, capture_output=True,
        ).stdout.decode()
        tracked = {(ROOT / f).resolve() for f in out.split("\0") if f}
    except (OSError, subprocess.CalledProcessError):
        tracked = None
    files: list[Path] = []
    for root in roots:
        for path in sorted(root.rglob("*") if root.is_dir() else [root]):
            if path.is_file() and (tracked is None or path.resolve() in tracked):
                files.append(path)
    return files


def main(args: list[str]) -> int:
    roots = [Path(a).resolve() for a in args] or [ROOT]
    findings: list[str] = []
    for path in candidate_files(roots):
        if not path.is_file() or any(part in SKIP_DIRS for part in path.parts):
            continue
        rel = path.relative_to(ROOT).as_posix() if path.is_relative_to(ROOT) else str(path)
        if rel in SKIP_FILES:
            continue
        if path.name == ".env" or (path.name.startswith(".env.") and path.name != ".env.example"):
            findings.append(f"{rel}: environment file must not be committed")
            continue
        try:
            text = path.read_text(encoding="utf-8")
        except (UnicodeDecodeError, OSError):
            continue
        for lineno, line in enumerate(text.splitlines(), 1):
            for label, pattern in PATTERNS.items():
                if pattern.search(line):
                    findings.append(f"{rel}:{lineno}: possible {label}")
    if findings:
        print("Secret scan FAILED:", *findings, sep="\n  ")
        return 1
    print("Secret scan passed.")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
