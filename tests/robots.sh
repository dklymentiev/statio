#!/bin/bash
# Which addresses nginx keeps out of search engines. PHP is not started: a 502 carries the header too.
#   tests/robots.sh <image>
set -eu; N=statio-robots-$$; D=${DOCKER:-docker}
trap '$D rm -f $N >/dev/null 2>&1' EXIT
$D run -d --name $N -p 127.0.0.1::8080 --entrypoint nginx "$1" -g 'daemon off;' >/dev/null
A=http://$($D port $N 8080 | head -1); for i in $(seq 40); do curl -s -o /dev/null "$A/robots.txt" && break; sleep 0.25; done
bad=0
check() { got=closed; curl -s -o /dev/null -D - "$A$2" | grep -qi '^x-robots-tag: *noindex' || got=open; echo "$got $2"; [ $got = $1 ] || { echo "  must be $1"; bad=1; }; }
for p in / '/?utm_source=x' /getting-started '/getting-started?a=1'; do check open "$p"; done
for p in /login /auth/2fa /app /dashboard /invite/abc /api/collect /getting-started/x '/login?next=/getting-started' /index.php; do check closed "$p"; done
exit $bad
