#!/usr/bin/env sh
# Build, migrate and (re)start the production stack.
#   DB_NAME=... DB_USER=... DB_PASS=... MYSQL_ROOT_PASSWORD=... scripts/deploy.sh
# Prefer exporting secrets from a secret manager over typing them on the command line.
set -eu

cd "$(dirname "$0")/.."

: "${DB_NAME:?DB_NAME is required}"
: "${DB_USER:?DB_USER is required}"
: "${DB_PASS:?DB_PASS is required}"
: "${MYSQL_ROOT_PASSWORD:?MYSQL_ROOT_PASSWORD is required}"

if [ "${#DB_PASS}" -lt 16 ] || [ "${#MYSQL_ROOT_PASSWORD}" -lt 16 ]; then
  echo "Refusing to deploy: DB_PASS and MYSQL_ROOT_PASSWORD must be at least 16 characters." >&2
  exit 1
fi

COMPOSE="docker compose -f docker-compose.prod.yml"

echo "==> Building images"
$COMPOSE build --pull

echo "==> Starting database"
$COMPOSE up -d --wait db

echo "==> Applying migrations"
$COMPOSE run --rm --no-deps app php scripts/migrate.php

echo "==> Starting application"
$COMPOSE up -d --wait app web

echo "==> Verifying readiness"
port="${HTTP_PORT:-8080}"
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
echo "==> Deployed. Listening on ${HTTP_BIND:-127.0.0.1}:${port} (put a TLS-terminating proxy in front)."
