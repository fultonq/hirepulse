# Changelog

## 1.0.1 — 2026-11-29

### Changed
- `scripts/deploy.sh` now pulls the published images (`ghcr.io/fultonq/hirepulse-app` and
  `hirepulse-web`) at `APP_VERSION` instead of building on the server. Use `--build` to build
  from the checkout instead. Deploying without `APP_VERSION`, or with `latest`, is refused.
- `docker-compose.prod.yml` image names default to GHCR; `.env.example` sets `APP_VERSION`.

## 1.0.0 — 2026-11-29

First complete production release. See `docs/REVISION_NOTES.md` for the mapping from the
final-revision requirements to the implementation and the defects corrected.
