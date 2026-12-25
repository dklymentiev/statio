#!/bin/sh
#
# Fetch the DB-IP City Lite and ASN Lite databases into data/geo/.
#
# DB-IP publishes a fresh file at the start of every month at a predictable URL
# and asks for no registration and no licence key. That is the whole reason it
# was chosen over MaxMind GeoLite2, which is more accurate but would make every
# self-hosted Statio user create an account and carry a licence key before
# `docker compose up` could work.
#
#   Licence: CC-BY-4.0. Attribution is required and is carried in README.md and
#   in the dashboard footer. If you fork this, keep it there.
#
# The city file is ~62 MB compressed and ~125 MB on disk (the network file ~5 and
# ~10), which is why they are fetched into the data/ volume at runtime instead of being baked into the image.
#
# POSIX sh, not bash: the runtime image is alpine and has no bash. For the same
# reason the month arithmetic below is done by hand rather than with
# `date -d "-1 month"`, which is GNU coreutils and not busybox.
#
# Run monthly. Safe to run repeatedly: an already-current file is left alone.
#
#   ./scripts/geo-update-db.sh            # into ./data/geo
#   GEO_DIR=/srv/geo ./scripts/geo-update-db.sh
#   ./scripts/geo-update-db.sh --force    # re-download even if current
#
set -eu

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
GEO_DIR="${GEO_DIR:-${SCRIPT_DIR}/../data/geo}"
MAX_AGE_DAYS="${GEO_MAX_AGE_DAYS:-25}"
FORCE=0
[ "${1:-}" = "--force" ] && FORCE=1

log() { printf '[geo-update] %s\n' "$*"; }
die() { printf '[geo-update] ERROR: %s\n' "$*" >&2; exit 1; }

mkdir -p "$GEO_DIR"

tmp=$(mktemp -d "${TMPDIR:-/tmp}/geoupd.XXXXXX")
# shellcheck disable=SC2064
trap "rm -rf '$tmp'" EXIT INT TERM

# fetch NAME SMALLEST_PLAUSIBLE_SIZE
fetch() {
name=$1
TARGET="$GEO_DIR/$name.mmdb"
if [ "$FORCE" -eq 0 ] && [ -f "$TARGET" ]; then
    age_days=$(( ( $(date +%s) - $(stat -c %Y "$TARGET") ) / 86400 ))
    if [ "$age_days" -lt "$MAX_AGE_DAYS" ]; then
        log "$name is ${age_days}d old (< ${MAX_AGE_DAYS}d), nothing to do"
        return 0
    fi
    log "$name is ${age_days}d old, refreshing"
fi

# DB-IP cuts the new month's file on the 1st, but not always at 00:00 UTC, and
# a node that updates early would otherwise fail on a 404. Try this month, then
# fall back to last month, which is always published.
year=$(date -u +%Y)
mon=$(date -u +%m)
mon=${mon#0}

fetched=""
for offset in 0 1; do
    m=$((mon - offset))
    y=$year
    if [ "$m" -lt 1 ]; then
        m=$((m + 12))
        y=$((y - 1))
    fi
    month=$(printf '%04d-%02d' "$y" "$m")
    url="https://download.db-ip.com/free/${name}-${month}.mmdb.gz"
    log "trying $url"
    if curl -fsSL --max-time 600 -o "$tmp/db.mmdb.gz" "$url"; then
        fetched="$month"
        break
    fi
    log "not available for ${month}"
done

[ -n "$fetched" ] || die "could not download a database for this month or last"

gunzip -c "$tmp/db.mmdb.gz" > "$tmp/db.mmdb" || die "downloaded file is not valid gzip"

# Check the thing, not the exit code. Every MMDB ends with a metadata section
# introduced by this marker; a truncated or HTML-error-page download will not
# have it, and would otherwise be moved into place looking perfectly fine.
#
# LC_ALL=C and -F are both load-bearing: the marker's first three bytes are not
# valid UTF-8, so in a UTF-8 locale grep silently fails to match them and this
# check rejects every good download instead of every bad one.
marker=$(printf '\253\315\357MaxMind.com')
if ! tail -c 131072 "$tmp/db.mmdb" | LC_ALL=C grep -qaF "$marker"; then
    die "downloaded file has no MMDB metadata marker -- refusing to install it"
fi

size=$(stat -c %s "$tmp/db.mmdb")
[ "$size" -gt "$2" ] || die "downloaded file is only ${size} bytes, expected over $2"

# Same filesystem as the target, so this is atomic: readers either see the old
# file or the new one, never a half-written one.
mv -f "$tmp/db.mmdb" "$TARGET"
chmod 0644 "$TARGET"

log "installed ${fetched} database: $TARGET ($(( size / 1048576 )) MB)"
}

fetch dbip-city-lite 50000000
fetch dbip-asn-lite 5000000
