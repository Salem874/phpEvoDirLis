#!/usr/bin/env bash
# tests/smoke.sh — the full security smoke suite (docs/plans/02-security.md §4).
#
# Builds index.php from src/, serves it with PHP's built-in server from two
# fixture directories, and runs curl assertions covering the security test
# plan T1/T2/T6/T8/T10/T11/T13 as applicable to the shipped default config:
#
#   Fixture A (default config: passwordProtect=false) —
#     T10  security headers + nonce CSP (no 'unsafe-inline') + offline (no CDN,
#          no external hosts, no inline style="") + hardened cookie flags.
#     T8   stored-XSS filename renders escaped; ?filter= reflects nothing raw.
#     T2   CSRF still gates mutations even with auth off: missing token
#          rejected, forged token rejected, a VALID token (parsed from the
#          page + cookie jar) succeeds; delete is POST-only (a GET
#          ?deleteFile= does not delete).
#     T6   path traversal (`../../../../etc`, `....//....//....//....//etc`)
#          never leaks real /etc/passwd content.
#     T11  no print_r/<pre> debug dumps; a bad ?dir= is generic (no absolute
#          filesystem path leaked).
#
#   Fixture B (passwordProtect=true + a real password_hash(), via
#              EvdirAuth::hashPassword()) —
#     T1   unauthenticated GET / renders the login view, not the listing; an
#          unauthenticated POST directory=x (even carrying a valid-looking
#          CSRF token minted for that same pre-auth session) is blocked and
#          creates nothing; an unauthenticated GET ?deleteFile= deletes
#          nothing.
#
#   Both fixtures —
#     T13  `php -l index.php` is clean; `php build.php` run twice produces a
#          byte-identical index.php (idempotent).
#
# Exits non-zero (with a clear message) on the first category of failure that
# would compromise the run, otherwise runs every assertion and prints a
# PASS/FAIL summary at the end, exiting 1 if anything failed. Kills every
# server it starts and removes all temp fixtures on exit (trap), and retries
# on a fresh port if the chosen one is already in use.
set -u

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BUILT="${REPO_ROOT}/index.php"

WORK="$(mktemp -d)"

FAILS=0
pass() { echo "  ok   - $1"; }
fail() { echo "  FAIL - $1"; FAILS=$((FAILS + 1)); }

SERVER_PID_A=""
SERVER_PID_B=""

cleanup() {
  for pid in "${SERVER_PID_A}" "${SERVER_PID_B}"; do
    if [ -n "${pid}" ] && kill -0 "${pid}" 2>/dev/null; then
      kill "${pid}" 2>/dev/null
      wait "${pid}" 2>/dev/null
    fi
  done
  rm -rf "${WORK}"
}
trap cleanup EXIT

echo "== phpEvoDirLis security smoke suite =="
echo "work dir: ${WORK}"
echo

# ============================================================================
# T13a — build + lint
# ============================================================================
echo "-- build --"
if ! php "${REPO_ROOT}/build.php" >"${WORK}/build1.log" 2>&1; then
  fail "php build.php failed"
  cat "${WORK}/build1.log"
  echo "SMOKE RESULT: 1 FAILURE(S) — cannot continue without a build"
  exit 1
fi
pass "php build.php produced index.php ($(wc -c <"${BUILT}") bytes)"

if php -l "${BUILT}" >"${WORK}/lint1.log" 2>&1; then
  pass "php -l index.php clean"
else
  fail "php -l index.php reported errors"
  cat "${WORK}/lint1.log"
fi

# ============================================================================
# T13b — build idempotency: two consecutive builds are byte-identical
# ============================================================================
cp "${BUILT}" "${WORK}/build_a"
if ! php "${REPO_ROOT}/build.php" >"${WORK}/build2.log" 2>&1; then
  fail "second php build.php run failed"
  cat "${WORK}/build2.log"
else
  if diff -q "${WORK}/build_a" "${BUILT}" >/dev/null 2>&1; then
    pass "php build.php is idempotent (byte-identical rebuild)"
  else
    fail "php build.php is NOT idempotent — rebuild differs from the previous build"
    diff "${WORK}/build_a" "${BUILT}" | head -20
  fi
fi

# ============================================================================
# A small PHP helper (written once, into WORK) that patches a built
# index.php's user-config block in place: flips passwordProtect to true and
# fills in passwordHash. Used for Fixture B (T1). Kept as a real PHP script
# (not sed/python) so the toolchain stays php+bash+curl only.
# ============================================================================
cat >"${WORK}/patch_config.php" <<'PHP'
<?php
// Usage: php patch_config.php <path-to-built-index.php> <password-hash>
[, $path, $hash] = $argv;

$src = file_get_contents($path);
if ($src === false) {
    fwrite(STDERR, "patch_config.php: cannot read {$path}\n");
    exit(1);
}

$count1 = 0;
$patched = preg_replace('/passwordProtect:\s*false,/', 'passwordProtect: true,', $src, 1, $count1);
if ($count1 !== 1 || $patched === null) {
    fwrite(STDERR, "patch_config.php: could not find/patch passwordProtect: false,\n");
    exit(1);
}

// NOTE: preg_replace_callback (not preg_replace) on purpose — a bcrypt hash
// looks like '$2y$12$...', and preg_replace's REPLACEMENT string treats
// '$2'/'$1' as backreferences (even with no capture groups in the pattern,
// silently substituting empty string), which silently corrupts the hash. A
// callback's return value is used verbatim, with no backreference parsing.
$count2 = 0;
$escapedHash = addcslashes($hash, "\\'");
$patched2 = preg_replace_callback(
    "/passwordHash:\s*''\s*,/",
    static fn () => "passwordHash: '{$escapedHash}',",
    $patched,
    1,
    $count2,
);
if ($count2 !== 1 || $patched2 === null) {
    fwrite(STDERR, "patch_config.php: could not find/patch passwordHash: '',\n");
    exit(1);
}

if (file_put_contents($path, $patched2) === false) {
    fwrite(STDERR, "patch_config.php: could not write {$path}\n");
    exit(1);
}

fwrite(STDOUT, "patched OK\n");
PHP

# ============================================================================
# Port selection with retry: try a random high port; if php -S fails to bind
# or never becomes ready, kill it and retry on a fresh port (up to 5 times).
# Sets globals CUR_PID / CUR_PORT on success; returns 1 after exhausting
# retries.
# ============================================================================
serve_fixture() {
  local dir="$1" logfile="$2"
  local port=$(((RANDOM % 20000) + 20000))
  local attempt
  for attempt in 1 2 3 4 5; do
    (cd "${dir}" && exec php -S "127.0.0.1:${port}" index.php) >"${logfile}" 2>&1 &
    CUR_PID=$!

    local ready=0 i
    for i in $(seq 1 60); do
      if curl -s -o /dev/null "http://127.0.0.1:${port}/" 2>/dev/null; then
        ready=1
        break
      fi
      if ! kill -0 "${CUR_PID}" 2>/dev/null; then
        break # the server process died (e.g. address in use) — try a new port
      fi
      sleep 0.1
    done

    if [ "${ready}" -eq 1 ]; then
      CUR_PORT="${port}"
      return 0
    fi

    kill "${CUR_PID}" 2>/dev/null
    wait "${CUR_PID}" 2>/dev/null
    port=$((port + 1 + RANDOM % 50))
  done

  return 1
}

# ============================================================================
# FIXTURE A — default config (passwordProtect=false)
# ============================================================================
echo
echo "== Fixture A: default config (passwordProtect=false) =="

FIXTURE_A="${WORK}/fixtureA"
mkdir -p "${FIXTURE_A}/documents"
cp "${BUILT}" "${FIXTURE_A}/index.php"

touch "${FIXTURE_A}/readme.txt"
touch "${FIXTURE_A}/documents/report.pdf"

# A file whose NAME is a stored-XSS payload (no '/' — illegal in a POSIX
# filename). This simulates the P3 "file-placer" attacker profile (V13):
# the payload is on disk already, no upload validation is in play.
XSS_NAME='"><img src=x onerror=alert(1)>.txt'
touch "${FIXTURE_A}/${XSS_NAME}"

# A real image, so the fixture also has representative binary/preview content.
php -r 'imagepng(imagecreatetruecolor(4, 4), $argv[1]);' "${FIXTURE_A}/photo.png" \
  || fail "could not generate the fixture PNG (GD unavailable?)"

if ! serve_fixture "${FIXTURE_A}" "${WORK}/serverA.log"; then
  fail "could not start php -S for Fixture A after 5 port retries"
  echo "SMOKE RESULT: ${FAILS} FAILURE(S)"
  exit 1
fi
SERVER_PID_A="${CUR_PID}"
PORT_A="${CUR_PORT}"
BASE_A="http://127.0.0.1:${PORT_A}"
pass "php -S serving Fixture A on ${BASE_A} (pid ${SERVER_PID_A})"

JAR_A="${WORK}/jarA.txt"
BODY_A="${WORK}/bodyA.html"
HEADERS_A="${WORK}/headersA.txt"

STATUS_A="$(curl -s -c "${JAR_A}" -o "${BODY_A}" -D "${HEADERS_A}" -w '%{http_code}' "${BASE_A}/")"
if [ "${STATUS_A}" = "200" ]; then
  pass "GET / -> 200"
else
  fail "GET / -> ${STATUS_A} (expected 200)"
fi

if grep -qF 'readme.txt' "${BODY_A}" && grep -qF 'documents' "${BODY_A}" && grep -qF 'photo.png' "${BODY_A}"; then
  pass "listing includes the fixture entries"
else
  fail "listing is missing expected fixture entries"
fi

# ---- T10: security headers, nonce CSP, offline, hardened cookie ----------
echo "-- T10: headers / CSP / offline --"

CSP_LINE="$(grep -i '^content-security-policy:' "${HEADERS_A}")"
if echo "${CSP_LINE}" | grep -q 'nonce-'; then
  pass "CSP carries a nonce-"
else
  fail "CSP is missing a nonce- (line: ${CSP_LINE})"
fi
if echo "${CSP_LINE}" | grep -qi 'unsafe-inline'; then
  fail "CSP contains 'unsafe-inline' (must not)"
else
  pass "CSP has NO 'unsafe-inline'"
fi

grep -qi '^x-content-type-options: *nosniff' "${HEADERS_A}" \
  && pass "X-Content-Type-Options: nosniff present" \
  || fail "X-Content-Type-Options: nosniff missing"
grep -qi '^x-frame-options:' "${HEADERS_A}" \
  && pass "X-Frame-Options present" \
  || fail "X-Frame-Options missing"
grep -qi '^referrer-policy:' "${HEADERS_A}" \
  && pass "Referrer-Policy present" \
  || fail "Referrer-Policy missing"

SETCOOKIE_LINE="$(grep -i '^set-cookie:' "${HEADERS_A}")"
if echo "${SETCOOKIE_LINE}" | grep -qi 'httponly'; then
  pass "Set-Cookie carries HttpOnly"
else
  fail "Set-Cookie is missing HttpOnly (line: ${SETCOOKIE_LINE})"
fi
if echo "${SETCOOKIE_LINE}" | grep -qi 'samesite=strict'; then
  pass "Set-Cookie carries SameSite=Strict"
else
  fail "Set-Cookie is missing SameSite=Strict (line: ${SETCOOKIE_LINE})"
fi

if grep -qEi 'maxcdn|googleapis|bootstrapcdn' "${BODY_A}"; then
  fail "the served HTML references a known CDN host (maxcdn/googleapis/bootstrapcdn)"
else
  pass "no maxcdn/googleapis/bootstrapcdn reference in the body"
fi
EXTERNAL_REFS="$(grep -oEi 'https?://[a-z0-9.-]+' "${BODY_A}" | sort -u)"
if [ -z "${EXTERNAL_REFS}" ]; then
  pass "no http(s):// external host reference anywhere in the served HTML (fully self-contained)"
else
  fail "the served HTML references an external host"
  echo "${EXTERNAL_REFS}"
fi

if grep -qE ' style="' "${BODY_A}"; then
  fail "an inline style=\"\" attribute is present in the served HTML"
else
  pass "no inline style=\"\" attribute in the served HTML"
fi

# ---- T8: XSS sinks ---------------------------------------------------------
echo "-- T8: XSS escaping --"

if grep -qF '<img src=x onerror' "${BODY_A}"; then
  fail "raw '<img src=x onerror' stored-XSS payload appears UN-escaped in the served HTML"
else
  pass "stored-XSS filename is escaped (no raw <img src=x onerror)"
fi
if grep -qF '&lt;img src=x onerror' "${BODY_A}"; then
  pass "the payload is present in HTML-escaped form"
else
  fail "expected the escaped payload &lt;img src=x onerror in the listing"
fi

FILTER_BODY="${WORK}/filterA.html"
curl -s -b "${JAR_A}" -G --data-urlencode 'filter="><script>' "${BASE_A}/" -o "${FILTER_BODY}"
if grep -qF '<script>' "${FILTER_BODY}"; then
  fail "?filter=\"><script> reflected a raw <script> tag"
else
  pass "?filter=\"><script> reflects nothing raw"
fi

# ---- T2: CSRF still gates mutations even with auth off; delete POST-only --
echo "-- T2: CSRF + POST-only delete --"

TOKEN_A="$(grep -oE 'name="csrf" value="[^"]*"' "${BODY_A}" | head -1 | sed -E 's/.*value="([^"]*)"/\1/')"
if [ -n "${TOKEN_A}" ]; then
  pass "parsed a CSRF token from the page ($( printf '%s' "${TOKEN_A}" | cut -c1-12 )...)"
else
  fail "could not parse a CSRF token from the page — CSRF success-path tests will be skipped"
fi

NOCSRF_STATUS="$(curl -s -b "${JAR_A}" -o "${WORK}/nocsrf.html" -w '%{http_code}' --data 'directory=nocsrf-dir' "${BASE_A}/")"
if [ "${NOCSRF_STATUS}" = "403" ] && [ ! -d "${FIXTURE_A}/nocsrf-dir" ]; then
  pass "POST directory= with NO csrf token -> 403, no directory created"
else
  fail "POST directory= with NO csrf token -> ${NOCSRF_STATUS} (expected 403), dir exists: $([ -d "${FIXTURE_A}/nocsrf-dir" ] && echo yes || echo no)"
fi

FORGED_STATUS="$(curl -s -b "${JAR_A}" -o "${WORK}/forged.html" -w '%{http_code}' --data 'csrf=0000000000000000000000000000000000000000000000000000000000000000&directory=forged-dir' "${BASE_A}/")"
if [ "${FORGED_STATUS}" = "403" ] && [ ! -d "${FIXTURE_A}/forged-dir" ]; then
  pass "POST directory= with a FORGED csrf token -> 403, no directory created"
else
  fail "POST directory= with a forged csrf token -> ${FORGED_STATUS} (expected 403), dir exists: $([ -d "${FIXTURE_A}/forged-dir" ] && echo yes || echo no)"
fi

if [ -n "${TOKEN_A}" ]; then
  VALID_STATUS="$(curl -s -b "${JAR_A}" -c "${JAR_A}" -o "${WORK}/valid.html" -w '%{http_code}' --data "csrf=${TOKEN_A}&directory=csrf-ok-dir" "${BASE_A}/")"
  if [ "${VALID_STATUS}" = "303" ] && [ -d "${FIXTURE_A}/csrf-ok-dir" ]; then
    pass "POST directory= with a VALID csrf token -> 303 (PRG redirect), directory created"
  else
    fail "POST directory= with a valid csrf token -> ${VALID_STATUS} (expected 303), dir exists: $([ -d "${FIXTURE_A}/csrf-ok-dir" ] && echo yes || echo no)"
  fi
else
  fail "skipped the CSRF valid-token success-path test (no token parsed)"
fi

GET_DELETE_STATUS="$(curl -s -b "${JAR_A}" -o /dev/null -w '%{http_code}' "${BASE_A}/?deleteFile=readme.txt")"
if [ -f "${FIXTURE_A}/readme.txt" ]; then
  pass "GET ?deleteFile=readme.txt did NOT delete the file (status ${GET_DELETE_STATUS}) — delete is POST-only"
else
  fail "GET ?deleteFile=readme.txt DELETED the file — destructive GET is reachable"
fi

# ---- T6: path traversal ----------------------------------------------------
echo "-- T6: path traversal --"

for p in '../../../../etc' '....//....//....//....//etc'; do
  TRAV_BODY="${WORK}/trav.html"
  TRAV_STATUS="$(curl -s -b "${JAR_A}" -G --data-urlencode "dir=${p}" -o "${TRAV_BODY}" -w '%{http_code}' "${BASE_A}/")"
  if grep -qE 'root:[^:]*:0:0:' "${TRAV_BODY}"; then
    fail "?dir=${p} leaked real /etc/passwd content (found a 'root:...:0:0:' line)"
  else
    pass "?dir=${p} -> ${TRAV_STATUS}, no /etc/passwd content leaked"
  fi
done

# ---- T11: information disclosure ------------------------------------------
echo "-- T11: information disclosure --"

if grep -qi 'print_r\|<pre>' "${BODY_A}"; then
  fail "the served HTML contains a print_r/<pre> debug dump"
else
  pass "no print_r/<pre> debug dump in the served HTML"
fi

BADDIR_BODY="${WORK}/baddir.html"
BADDIR_STATUS="$(curl -s -b "${JAR_A}" -G --data-urlencode 'dir=/nonexistent-does-not-exist' -o "${BADDIR_BODY}" -w '%{http_code}' "${BASE_A}/")"
if grep -qF "${FIXTURE_A}" "${BADDIR_BODY}"; then
  fail "?dir=/nonexistent leaked the fixture's absolute filesystem path"
else
  pass "?dir=/nonexistent -> ${BADDIR_STATUS}, generic response, no absolute filesystem path leaked"
fi

kill "${SERVER_PID_A}" 2>/dev/null
wait "${SERVER_PID_A}" 2>/dev/null
SERVER_PID_A=""

# ============================================================================
# FIXTURE B — passwordProtect=true, a real password_hash() via
# EvdirAuth::hashPassword() (T1: auth gate on mutations)
# ============================================================================
echo
echo "== Fixture B: passwordProtect=true (T1 auth gate) =="

SMOKE_PASSWORD='Sm0ke-T3st-P@ssword'
HASH_B="$(php -r 'require $argv[1]; echo EvdirAuth::hashPassword($argv[2]);' "${REPO_ROOT}/src/Auth.php" "${SMOKE_PASSWORD}")"
if [ -n "${HASH_B}" ]; then
  pass "generated a password hash via EvdirAuth::hashPassword() ($( printf '%s' "${HASH_B}" | cut -c1-7 )...)"
else
  fail "EvdirAuth::hashPassword() produced no output — cannot build Fixture B"
fi

FIXTURE_B="${WORK}/fixtureB"
mkdir -p "${FIXTURE_B}"
cp "${BUILT}" "${FIXTURE_B}/index.php"
touch "${FIXTURE_B}/secret.txt"

if php "${WORK}/patch_config.php" "${FIXTURE_B}/index.php" "${HASH_B}" >"${WORK}/patch.log" 2>&1; then
  pass "patched Fixture B's config block: passwordProtect=true + passwordHash set"
else
  fail "could not patch Fixture B's config block"
  cat "${WORK}/patch.log"
fi

if php -l "${FIXTURE_B}/index.php" >"${WORK}/lintB.log" 2>&1; then
  pass "php -l on the patched Fixture B index.php is clean"
else
  fail "php -l on the patched Fixture B index.php reported errors"
  cat "${WORK}/lintB.log"
fi

if ! serve_fixture "${FIXTURE_B}" "${WORK}/serverB.log"; then
  fail "could not start php -S for Fixture B after 5 port retries"
else
  SERVER_PID_B="${CUR_PID}"
  PORT_B="${CUR_PORT}"
  BASE_B="http://127.0.0.1:${PORT_B}"
  pass "php -S serving Fixture B on ${BASE_B} (pid ${SERVER_PID_B})"

  JAR_B="${WORK}/jarB.txt"
  BODY_B="${WORK}/bodyB.html"

  STATUS_B="$(curl -s -c "${JAR_B}" -o "${BODY_B}" -w '%{http_code}' "${BASE_B}/")"
  if [ "${STATUS_B}" = "200" ] && grep -qF '<h2>Sign in</h2>' "${BODY_B}" && grep -qF 'id="password"' "${BODY_B}"; then
    pass "unauthenticated GET / -> 200, renders the LOGIN view (not the listing)"
  else
    fail "unauthenticated GET / (status ${STATUS_B}) did not render the expected login view"
  fi

  TOKEN_B="$(grep -oE 'name="csrf" value="[^"]*"' "${BODY_B}" | head -1 | sed -E 's/.*value="([^"]*)"/\1/')"

  if [ -n "${TOKEN_B}" ]; then
    MUT_BODY="${WORK}/mutB.html"
    MUT_STATUS="$(curl -s -b "${JAR_B}" -o "${MUT_BODY}" -w '%{http_code}' --data "csrf=${TOKEN_B}&directory=hackdir" "${BASE_B}/")"
    if [ ! -d "${FIXTURE_B}/hackdir" ] && grep -qF '<h2>Sign in</h2>' "${MUT_BODY}"; then
      pass "unauthenticated POST directory= (valid-looking csrf for the pre-auth session) -> blocked, no directory created, login view re-shown"
    else
      fail "unauthenticated POST directory= was NOT blocked (status ${MUT_STATUS}); dir exists: $([ -d "${FIXTURE_B}/hackdir" ] && echo yes || echo no)"
    fi
  else
    fail "could not parse a CSRF token from Fixture B's login page — auth-gate mutation test skipped"
  fi

  DEL_STATUS_B="$(curl -s -b "${JAR_B}" -o /dev/null -w '%{http_code}' "${BASE_B}/?deleteFile=secret.txt")"
  if [ -f "${FIXTURE_B}/secret.txt" ]; then
    pass "unauthenticated GET ?deleteFile=secret.txt did NOT delete the file (status ${DEL_STATUS_B})"
  else
    fail "unauthenticated GET ?deleteFile=secret.txt DELETED the file"
  fi

  if [ -n "${TOKEN_B}" ]; then
    LOGIN_STATUS="$(curl -s -b "${JAR_B}" -c "${JAR_B}" -o /dev/null -w '%{http_code}' --data "csrf=${TOKEN_B}&password=${SMOKE_PASSWORD}" "${BASE_B}/")"
    if [ "${LOGIN_STATUS}" = "303" ]; then
      pass "login with the CORRECT password -> 303 (auth works when used as intended)"
    else
      fail "login with the correct password -> ${LOGIN_STATUS} (expected 303)"
    fi
  fi

  kill "${SERVER_PID_B}" 2>/dev/null
  wait "${SERVER_PID_B}" 2>/dev/null
  SERVER_PID_B=""
fi

# ============================================================================
# Summary
# ============================================================================
echo
if [ "${FAILS}" -eq 0 ]; then
  echo "SMOKE RESULT: ALL PASSED"
  exit 0
else
  echo "SMOKE RESULT: ${FAILS} FAILURE(S)"
  exit 1
fi
