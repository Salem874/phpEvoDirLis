#!/usr/bin/env bash
# tests/smoke_chunk8.sh — end-to-end smoke test for the Chunk-8 single-file app.
#
# Builds build/preview.php, serves it with `php -S` from a fixture directory
# that contains a file whose name is a stored-XSS payload, then asserts:
#   - GET / returns 200 and lists the fixture;
#   - the XSS filename is HTML-escaped (no raw <script>alert(1) in the listing);
#   - the response carries the nonce CSP with NO 'unsafe-inline', plus
#     X-Content-Type-Options / X-Frame-Options / Referrer-Policy;
#   - the page references NO external CDN host (fully offline / self-contained);
#   - there is NO inline style="" attribute in the served HTML;
#   - `php -l build/preview.php` is clean.
#
# Exits non-zero on the first failed assertion. Cleans up the server + fixture.
set -u

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PREVIEW="${REPO_ROOT}/build/preview.php"
PORT="${SMOKE_PORT:-8123}"
HOST="127.0.0.1"
BASE="http://${HOST}:${PORT}"

WORK="$(mktemp -d)"
FIXTURE="${WORK}/fixture"
SERVER_LOG="${WORK}/server.log"
BODY="${WORK}/body.html"
HEADERS="${WORK}/headers.txt"
mkdir -p "${FIXTURE}/documents"

FAILS=0
SERVER_PID=""

pass() { echo "  ok   - $1"; }
fail() { echo "  FAIL - $1"; FAILS=$((FAILS + 1)); }

cleanup() {
  if [ -n "${SERVER_PID}" ] && kill -0 "${SERVER_PID}" 2>/dev/null; then
    kill "${SERVER_PID}" 2>/dev/null
    wait "${SERVER_PID}" 2>/dev/null
  fi
  rm -rf "${WORK}"
}
trap cleanup EXIT

echo "== Chunk-8 smoke test =="

# 1. Build.
echo "-- building --"
if ! php "${REPO_ROOT}/build.php" >/dev/null 2>"${SERVER_LOG}"; then
  fail "php build.php failed"; cat "${SERVER_LOG}"; exit 1
fi
pass "php build.php produced build/preview.php ($(wc -c <"${PREVIEW}") bytes)"

# 2. php -l on the built file.
if php -l "${PREVIEW}" >/dev/null 2>&1; then
  pass "php -l build/preview.php clean"
else
  fail "php -l build/preview.php reported errors"; php -l "${PREVIEW}"
fi

# 3. Fixture with a stored-XSS filename (no '/' — illegal in a POSIX filename —
#    so we use an unclosed <script> tag; the discriminator is the raw token
#    '<script>alert(1)', which must never appear un-escaped in the listing).
XSS_NAME='"><script>alert(1).txt'
touch "${FIXTURE}/${XSS_NAME}"
touch "${FIXTURE}/normal-file.txt"
touch "${FIXTURE}/documents/report.pdf"

# 4. Serve preview.php with CWD = fixture (startDirectory '.' → realpath('.')).
echo "-- serving --"
( cd "${FIXTURE}" && exec php -S "${HOST}:${PORT}" "${PREVIEW}" ) >"${SERVER_LOG}" 2>&1 &
SERVER_PID=$!

# Wait for readiness.
READY=0
for _ in $(seq 1 40); do
  if curl -s -o /dev/null "${BASE}/" 2>/dev/null; then READY=1; break; fi
  sleep 0.25
done
if [ "${READY}" -ne 1 ]; then
  fail "server did not become ready"; echo "--- server log ---"; cat "${SERVER_LOG}"; exit 1
fi
pass "php -S is serving on ${BASE}"

# 5. GET / — status + body.
STATUS="$(curl -s -o "${BODY}" -w '%{http_code}' "${BASE}/")"
if [ "${STATUS}" = "200" ]; then
  pass "GET / → 200"
else
  fail "GET / → ${STATUS} (expected 200)"; echo "--- server log ---"; cat "${SERVER_LOG}"
fi

# 6. Body lists the fixture.
if grep -qF 'normal-file.txt' "${BODY}" && grep -qF 'documents' "${BODY}"; then
  pass "listing includes the fixture entries"
else
  fail "listing is missing expected fixture entries"
fi

# 7. XSS filename is ESCAPED (raw payload must not appear).
if grep -qF '<script>alert(1)' "${BODY}"; then
  fail "raw <script>alert(1) payload appears UN-escaped in the served HTML"
else
  pass "stored-XSS filename is escaped (no raw <script>alert(1))"
fi
if grep -qF '&lt;script&gt;alert(1)' "${BODY}"; then
  pass "the payload is present in HTML-escaped form"
else
  fail "expected the escaped payload &lt;script&gt;alert(1) in the listing"
fi

# 8. No inline style="" attribute anywhere in the served HTML.
if grep -qE ' style="' "${BODY}"; then
  fail "an inline style=\"\" attribute is present in the served HTML"
else
  pass "no inline style=\"\" attribute in the served HTML"
fi

# 9. No external CDN host (fully offline / self-contained).
if grep -qEi 'maxcdn|googleapis|cloudflare|jsdelivr|unpkg|https?://(ajax|maxcdn|fonts|cdn)' "${BODY}"; then
  fail "the served HTML references an external CDN host"
  grep -oEi 'maxcdn|googleapis|cloudflare|jsdelivr|unpkg|https?://[a-z0-9.-]+' "${BODY}" | sort -u | head
else
  pass "no external CDN host referenced (self-contained)"
fi

# 10. Response headers: nonce CSP (no 'unsafe-inline') + the hardening set.
curl -s -D "${HEADERS}" -o /dev/null "${BASE}/"
echo "-- response headers --"
grep -iE '^(HTTP/|Content-Security-Policy|X-Content-Type-Options|X-Frame-Options|Referrer-Policy|Cross-Origin-|Permissions-Policy):' "${HEADERS}" | sed 's/^/    /'

CSP_LINE="$(grep -i '^Content-Security-Policy:' "${HEADERS}")"
if echo "${CSP_LINE}" | grep -q "nonce-"; then
  pass "CSP carries a nonce-"
else
  fail "CSP is missing a nonce-"
fi
if echo "${CSP_LINE}" | grep -qi "unsafe-inline"; then
  fail "CSP contains 'unsafe-inline' (must not)"
else
  pass "CSP has NO 'unsafe-inline'"
fi
if echo "${CSP_LINE}" | grep -q "frame-ancestors 'none'"; then
  pass "CSP frame-ancestors 'none' present"
else
  fail "CSP frame-ancestors 'none' missing"
fi
grep -qi '^X-Content-Type-Options: nosniff' "${HEADERS}" && pass "X-Content-Type-Options: nosniff" || fail "X-Content-Type-Options missing"
grep -qi '^X-Frame-Options: DENY' "${HEADERS}" && pass "X-Frame-Options: DENY" || fail "X-Frame-Options missing"
grep -qi '^Referrer-Policy: no-referrer' "${HEADERS}" && pass "Referrer-Policy: no-referrer" || fail "Referrer-Policy missing"

# 11. Destructive action must be POST-only: a GET delete does nothing.
GET_DELETE_STATUS="$(curl -s -o /dev/null -w '%{http_code}' "${BASE}/?deleteFile=normal-file.txt")"
if [ -f "${FIXTURE}/normal-file.txt" ]; then
  pass "GET ?deleteFile= did not delete the file (status ${GET_DELETE_STATUS})"
else
  fail "GET ?deleteFile= DELETED the file — destructive GET is reachable"
fi

echo
if [ "${FAILS}" -eq 0 ]; then
  echo "SMOKE RESULT: ALL PASSED"
  exit 0
else
  echo "SMOKE RESULT: ${FAILS} FAILURE(S)"
  echo "--- server log ---"; cat "${SERVER_LOG}"
  exit 1
fi
