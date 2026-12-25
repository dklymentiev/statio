#!/usr/bin/env bash
#
# spec-crosscheck.sh
#
# Compares the public HTTP routes declared in public/index.php with the ones named in
# docs/api-reference.md. Exits non-zero when either side has one the other does not; CI runs it.
#
# Scope: only public-API routes (/api/*, /mcp, /healthz). UI routes
# (/app, /sites/*, /login, /account/*, /admin/*, /invite/*) are
# documented through the dashboard itself and are out of scope here.

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
INDEX_PHP="$ROOT/public/index.php"
APIREF_MD="$ROOT/docs/api-reference.md"

if [[ ! -f "$INDEX_PHP" || ! -f "$APIREF_MD" ]]; then
    echo "spec-crosscheck: missing one of the source files" >&2
    echo "  expected: $INDEX_PHP" >&2
    echo "            $APIREF_MD" >&2
    exit 2
fi

# ---------- 1) Extract public-API routes from public/index.php ----------
# Match: $router->post('/path', ...)
# Capture: method + path
# Filter: paths that start with /api, /mcp, /healthz
mapfile -t CODE_ROUTES < <(
    grep -oE '\$router->(get|post|put|delete)\([[:space:]]*['"'"'"][^'"'"'"]+' "$INDEX_PHP" \
        | sed -E "s/.*->([a-z]+)\([[:space:]]*['\"]([^'\"]+).*/\1 \2/" \
        | awk '$2 ~ /^\/(api|mcp|healthz)/ { print toupper($1) " " $2 }' \
        | sort -u
)

# ---------- 2) Extract route mentions from docs ----------
# Routes appear in tables and prose; we just need to know if they're
# referenced. Strip path params {x} -> a stable comparable form.
canonicalize() {
    # Replace path params: {id}, {site_id}, …      → {}
    # Replace example site IDs (docs use site_abc123 etc.)  → {}
    # Replace example pixel GUIDs (st_xxxxxxxxxxxx)         → {}
    sed -E 's/\{[a-z_][a-z0-9_]*\}/{}/g; s/site_[a-zA-Z0-9_]{6,}/{}/g; s/st_[a-zA-Z0-9_]{8,}/{}/g'
}

mapfile -t DOC_PATHS < <(
    cat "$APIREF_MD" \
        | grep -oE '/(api|mcp|healthz)[A-Za-z0-9/_{}.-]*' \
        | canonicalize \
        | grep -vE '^/api/?$' \
        | grep -vE '^/api/v[0-9]+/?$' \
        | sort -u
)

# ---------- 3) Compare ----------
MISSING_IN_DOCS=0
ORPHANED_IN_DOCS=0
EXIT_CODE=0

echo "== Routes in public/index.php (public API only): ${#CODE_ROUTES[@]}"
echo "== Path mentions in api-reference.md (canonicalized): ${#DOC_PATHS[@]}"
echo

# 3a) Routes in code, missing in docs
echo "-- Routes in code, missing from docs --"
for route in "${CODE_ROUTES[@]}"; do
    method="${route%% *}"
    path="${route#* }"
    canon=$(printf '%s' "$path" | canonicalize)

    found=0
    for doc_path in "${DOC_PATHS[@]}"; do
        if [[ "$doc_path" == "$canon" ]]; then
            found=1
            break
        fi
    done

    if [[ "$found" -eq 0 ]]; then
        echo "  [MISSING] $method $path"
        MISSING_IN_DOCS=$((MISSING_IN_DOCS + 1))
    fi
done
[[ "$MISSING_IN_DOCS" -eq 0 ]] && echo "  (none)"
echo

# 3b) Paths in docs, missing in code
echo "-- Paths mentioned in docs, missing from code --"
mapfile -t CODE_PATHS_CANON < <(
    printf '%s\n' "${CODE_ROUTES[@]}" | awk '{print $2}' | canonicalize | sort -u
)

for doc_path in "${DOC_PATHS[@]}"; do
    found=0
    for code_path in "${CODE_PATHS_CANON[@]}"; do
        if [[ "$doc_path" == "$code_path" ]]; then
            found=1
            break
        fi
    done

    if [[ "$found" -eq 0 ]]; then
        echo "  [ORPHANED] $doc_path"
        ORPHANED_IN_DOCS=$((ORPHANED_IN_DOCS + 1))
    fi
done
[[ "$ORPHANED_IN_DOCS" -eq 0 ]] && echo "  (none)"
echo

# ---------- 4) Summary ----------
echo "== Summary =="
echo "  Code routes missing from docs : $MISSING_IN_DOCS"
echo "  Doc routes orphaned (no code) : $ORPHANED_IN_DOCS"

if [[ "$MISSING_IN_DOCS" -gt 0 || "$ORPHANED_IN_DOCS" -gt 0 ]]; then
    EXIT_CODE=1
    echo
    echo "spec-crosscheck: FAIL — fix above mismatches in docs/api-reference.md / public/index.php"
else
    echo
    echo "spec-crosscheck: OK"
fi

exit "$EXIT_CODE"
