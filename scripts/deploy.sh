#!/usr/bin/env sh
# Deploy (or upgrade) the production stack: pull images, migrate, (re)start, verify.
#
#   scripts/deploy.sh            pull the published images for APP_VERSION (default)
#   scripts/deploy.sh --build    build images from this checkout instead (no registry needed)
#
# Required environment (e.g. `set -a; . ./.env; set +a`, or from a secret manager):
#   DB_NAME DB_USER DB_PASS MYSQL_ROOT_PASSWORD
#   APP_VERSION   release tag to deploy, e.g. v1.0.0 (CI publishes no "latest" tag)
# Optional: APP_IMAGE / WEB_IMAGE to use another registry, HTTP_BIND, HTTP_PORT, APP_URL.
set -eu

cd "$(dirname "$0")/.."

mode=pull
case "${1:-}" in
  "") ;;
  --build) mode=build ;;
  -h|--help) sed -n '2,11p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
  *) echo "Unknown option: $1 (use --build or --help)" >&2; exit 2 ;;
esac

: "${DB_NAME:?DB_NAME is required}"
: "${DB_USER:?DB_USER is required}"
: "${DB_PASS:?DB_PASS is required}"
: "${MYSQL_ROOT_PASSWORD:?MYSQL_ROOT_PASSWORD is required}"

if [ "${#DB_PASS}" -lt 16 ] || [ "${#MYSQL_ROOT_PASSWORD}" -lt 16 ]; then
  echo "Refusing to deploy: DB_PASS and MYSQL_ROOT_PASSWORD must be at least 16 characters." >&2
  exit 1
fi

if [ "$mode" = pull ]; then
  : "${APP_VERSION:?APP_VERSION is required, e.g. APP_VERSION=v1.0.0 (see GitHub releases)}"
  if [ "$APP_VERSION" = latest ]; then
    echo "Refusing to deploy 'latest': set APP_VERSION to a release tag such as v1.0.0." >&2
    exit 1
  fi
else
  # Never tag a local build with a release version: it would shadow the published image.
  export APP_VERSION=local
fi

COMPOSE="docker compose -f docker-compose.prod.yml"

if [ "$mode" = pull ]; then
  echo "==> Pulling images for ${APP_VERSION}"
  $COMPOSE pull db app web
else
  echo "==> Building images from source (${APP_VERSION})"
  $COMPOSE build --pull
  $COMPOSE pull db
fi

echo "==> Starting database"
$COMPOSE up -d --wait --no-build db

echo "==> Applying migrations"
$COMPOSE run --rm --no-deps app php scripts/migrate.php

echo "==> Starting application"
$COMPOSE up -d --wait --no-build app web

echo "==> Verifying readiness"
i=0
until $COMPOSE exec -T web wget -q -O /dev/null "http://127.0.0.1:8080/readyz"; do
  i=$((i + 1))
  if [ "$i" -ge 30 ]; then
    echo "Application did not become ready; recent logs:" >&2
    $COMPOSE logs --tail=50 app web >&2
    exit 1
  fi
  sleep 2
done

$COMPOSE ps
echo "==> Deployed ${APP_VERSION}. Listening on ${HTTP_BIND:-127.0.0.1}:${HTTP_PORT:-8080} (put a TLS-terminating proxy in front)."
