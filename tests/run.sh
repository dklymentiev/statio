#!/bin/sh
# The PHP tests on a throwaway Postgres. Everything is removed at the end.
#   tests/run.sh [phpunit arguments], for example: tests/run.sh --testsuite unit
# Needs docker and the image of the app: docker compose build
set -eu
cd "$(dirname "$0")/.."
mkdir -p logs # a fresh clone has none, and the code is mounted read-only below
DOCKER=${DOCKER:-docker}; IMAGE=${IMAGE:-statio:latest}; N=statio-test-$$
trap '$DOCKER rm -fv $N-db >/dev/null 2>&1; $DOCKER network rm $N >/dev/null 2>&1' EXIT
ME="$(id -u):$(id -g)"
[ -x vendor/bin/phpunit ] || $DOCKER run --rm -u "$ME" -e COMPOSER_HOME=/tmp -v "$PWD":/work -w /work --entrypoint composer "$IMAGE" install --no-interaction --prefer-dist
$DOCKER network create $N >/dev/null
$DOCKER run -d --name $N-db --network $N -e POSTGRES_USER=statio -e POSTGRES_PASSWORD=t -e POSTGRES_DB=statio postgres:16-alpine >/dev/null
for i in $(seq 60); do $DOCKER exec $N-db pg_isready -h 127.0.0.1 -U statio >/dev/null 2>&1 && break; sleep 0.5; done
$DOCKER run --rm --network $N -v "$PWD":/work:ro --tmpfs /work/logs -w /work \
  -e DB_HOST=$N-db -e DB_NAME=statio -e DB_USER=statio -e DB_PASS=t -e STATIO_TEST_DB=1 \
  -e APP_KEY=$(printf 'a%.0s' $(seq 64)) -e APP_URL=http://127.0.0.1:8199 --entrypoint sh "$IMAGE" \
  -c 'php scripts/migrate.php >/dev/null && php scripts/ensure-partitions.php >/dev/null && exec php vendor/bin/phpunit --do-not-cache-result --colors=never "$@"' sh "$@"
