#!/bin/bash
# Throwaway Postgres and app, then the browser tests. Everything is removed at the end.
#   tests/e2e/run.sh [playwright arguments]
set -eu
DOCKER=${DOCKER:-docker}; IMAGE=${IMAGE:-statio:latest}
cd "$(dirname "$0")"; SRC=${SRC:-$(cd ../.. && pwd)}; N=statio-e2e-$$
trap '$DOCKER rm -fv $N-app $N-db >/dev/null 2>&1; $DOCKER network rm $N >/dev/null 2>&1' EXIT
mkdir -p "$SRC/logs" # a fresh clone has none, and the code is mounted read-only below
[ -d node_modules ] || npm install --no-audit --no-fund --silent
$DOCKER network create $N >/dev/null
$DOCKER run -d --name $N-db --network $N -e POSTGRES_USER=statio -e POSTGRES_PASSWORD=t -e POSTGRES_DB=statio postgres:16-alpine >/dev/null
for i in $(seq 60); do $DOCKER exec $N-db pg_isready -h 127.0.0.1 -U statio >/dev/null 2>&1 && break; sleep 0.5; done
$DOCKER run -d --name $N-app --network $N -p 127.0.0.1::8080 -v "$SRC":/work:ro --tmpfs /work/logs -w /work \
  -e DB_HOST=$N-db -e DB_NAME=statio -e DB_USER=statio -e DB_PASS=t -e APP_KEY=$(printf 'a%.0s' $(seq 64)) -e APP_URL=http://127.0.0.1 -e PHP_CLI_SERVER_WORKERS=4 \
  --entrypoint sh $IMAGE -c 'php scripts/migrate.php && php scripts/ensure-partitions.php && exec php -S 0.0.0.0:8080 -t public public/index.php' >/dev/null
export DOCKER APP=http://$($DOCKER port $N-app 8080 | head -1) DB_CONTAINER=$N-db
for i in $(seq 60); do curl -sf "$APP/healthz" >/dev/null && break; sleep 0.5; done
curl -sf "$APP/healthz" >/dev/null || { $DOCKER logs $N-app | tail -20; exit 1; }
$DOCKER exec -i $N-db psql -q -v ON_ERROR_STOP=1 -U statio -d statio <<SQL
INSERT INTO statio.users (email) VALUES ('chain@example.com');
INSERT INTO statio.sites (id, guid, domain, owner_id) SELECT 'chain', '${SITE_GUID:-chain-guid}', 'shop.test', id FROM statio.users;
SQL
npx playwright test "$@"
