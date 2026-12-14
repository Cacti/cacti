#!/usr/bin/env bash
# Run only against a disposable, installed Cacti test database.
#
# Serves the checkout with the PHP built-in server and checks the security
# headers and cookie flags a browser receives over direct HTTP, direct HTTPS
# and TLS terminated at a trusted proxy. HTTPS is described to PHP by
# tests/tools/security_headers_router.php. include/config.php gets a proxy
# block for the run and is restored on exit, as are the settings and the
# admin password changed by tests/tools/security_headers_fixture.php.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
php_bin=${PHP_BIN:-php}
config="$root/include/config.php"
tmp=$(mktemp -d)
server_pid=
failures=0

trusted_proxy=192.0.2.10
untrusted_peer=198.51.100.7

cleanup() {
    [[ -n "$server_pid" ]] && kill "$server_pid" 2>/dev/null || true
    [[ -f "$tmp/config.php.orig" ]] && cat "$tmp/config.php.orig" > "$config"
    [[ -f "$tmp/state.json" ]] && "$php_bin" "$root/tests/tools/security_headers_fixture.php" teardown "$tmp/state.json" || true
    rm -rf "$tmp"
}
trap cleanup EXIT

check() {
    local description=$1
    shift
    if "$@"; then
        echo "PASS: $description"
    else
        echo "FAIL: $description"
        failures=$((failures + 1))
    fi
}

[[ -f "$config" ]] || { echo "Missing $config" >&2; exit 1; }
cp "$config" "$tmp/config.php.orig"
cat >> "$config" <<EOF

/* check_security_headers.sh: removed when the harness exits */
\$proxy_headers   = array('HTTP_X_FORWARDED_FOR');
\$trusted_proxies = array('$trusted_proxy');
EOF

password=$(openssl rand -hex 20)
graph_id=$(printf '%s' "$password" | "$php_bin" "$root/tests/tools/security_headers_fixture.php" setup "$tmp/state.json")
[[ "$graph_id" =~ ^[0-9]+$ ]] || { echo "Fixture setup failed: $graph_id" >&2; exit 1; }
setting() { "$php_bin" "$root/tests/tools/security_headers_fixture.php" set "$1" "$2"; }

# shellcheck disable=SC2016 # PHP variables must reach the interpreter literally.
port=$("$php_bin" -r '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false); echo substr(strrchr($n, ":"), 1);')
"$php_bin" -d display_errors=0 -d log_errors=1 -d "error_log=$tmp/php.err" \
    -S "127.0.0.1:$port" -t "$root" "$root/tests/tools/security_headers_router.php" > "$tmp/server.log" 2>&1 &
server_pid=$!
base="http://127.0.0.1:$port/cacti"

for _ in $(seq 1 50); do
    curl -fs -o /dev/null "$base/index.php" && break
    sleep 0.2
done

# Connection descriptions, as curl arguments.
direct_http=()
direct_https=(-H 'X-Cacti-Test-Https: on')
https_empty=(-H 'X-Cacti-Test-Https: empty')
trusted_tls=(-H "X-Cacti-Test-Peer: $trusted_proxy" -H 'X-Forwarded-Proto: https')
untrusted_tls=(-H "X-Cacti-Test-Peer: $untrusted_peer" -H 'X-Forwarded-Proto: https')

# fetch <name> <url> [curl args]: saves headers and body under $tmp/<name>.
# Cookies are passed by hand because curl will not send a Secure cookie
# back over the plain-HTTP connection the harness really uses.
fetch() {
    local name=$1 url=$2
    shift 2
    : > "$tmp/$name.h"
    curl -sS --max-time 60 -D "$tmp/$name.h" -o "$tmp/$name.b" "$@" "$url" || echo "request failed: $url" >&2
    tr -d '\r' < "$tmp/$name.h" > "$tmp/$name.hdr"
}
header() { grep -i "^$2:" "$tmp/$1.hdr" | head -1 | cut -d: -f2- | sed 's/^ *//' || true; }
has_header() { grep -qi "^$2:" "$tmp/$1.hdr"; }
lacks_header() { ! has_header "$@"; }
cookie_line() { grep -i "^set-cookie: $2=" "$tmp/$1.hdr" | grep -vi "^set-cookie: $2=deleted" | tail -1 || true; }
cookie_secure() { grep -qiE ';[[:space:]]*secure([;[:space:]]|$)' <<< "$(cookie_line "$1" "$2")"; }
cookie_plain() { local line; line=$(cookie_line "$1" "$2"); [[ -n "$line" ]] && ! grep -qiE ';[[:space:]]*secure([;[:space:]]|$)' <<< "$line"; }
session_of() { cookie_line "$1" Cacti | sed -n 's/^[Ss]et-[Cc]ookie: \(Cacti=[^;]*\).*/\1/p'; }
csp_directive() { tr ';' '\n' <<< "$1" | sed 's/^ *//; s/ *$//' | grep "^$2\( \|$\)" || true; }

# login <name> <remember:on|off> [curl args]: signs in as admin.
login() {
    local name=$1 remember=$2 token sid
    shift 2
    fetch "$name-form" "$base/index.php" "$@"
    sid=$(session_of "$name-form")
    token=$(sed -n "s/.*name='__csrf_magic' value=\"\([^\"]*\)\".*/\1/p" "$tmp/$name-form.b" | head -1)
    local remember_args=()
    [[ "$remember" == on ]] && remember_args=(--data-urlencode 'remember_me=on')
    printf '%s' "$password" > "$tmp/password"
    fetch "$name" "$base/index.php" "$@" -H "Cookie: $sid" \
        --data-urlencode "__csrf_magic=$token" --data-urlencode 'action=login' \
        --data-urlencode 'login_username=admin' --data-urlencode "login_password@$tmp/password" \
        --data-urlencode 'realm=0' "${remember_args[@]}"
    rm -f "$tmp/password"
    local new_sid
    new_sid=$(session_of "$name")
    echo "${new_sid:-$sid}" > "$tmp/$name.sid"
}
signed_in() { grep -qi '^location: .*index\.php' "$tmp/$1.hdr" && ! grep -qi "name='login_password'" "$tmp/$1.b"; }

# Session cookie and HSTS for each kind of connection.
fetch http "$base/index.php" "${direct_http[@]}"
check 'direct HTTP: session cookie is not Secure' cookie_plain http Cacti
check 'direct HTTP: no HSTS' lacks_header http strict-transport-security

fetch https "$base/index.php" "${direct_https[@]}"
check 'direct HTTPS: session cookie is Secure' cookie_secure https Cacti
check 'direct HTTPS: HSTS sent' has_header https strict-transport-security

fetch empty "$base/index.php" "${https_empty[@]}"
check "HTTPS='': session cookie is not Secure" cookie_plain empty Cacti
check "HTTPS='': no HSTS" lacks_header empty strict-transport-security

fetch trusted "$base/index.php" "${trusted_tls[@]}"
check 'trusted proxy TLS: session cookie is Secure' cookie_secure trusted Cacti
check 'trusted proxy TLS: HSTS sent' has_header trusted strict-transport-security

fetch untrusted "$base/index.php" "${untrusted_tls[@]}"
check 'untrusted X-Forwarded-Proto: session cookie is not Secure' cookie_plain untrusted Cacti
check 'untrusted X-Forwarded-Proto: no HSTS' lacks_header untrusted strict-transport-security

# Remember-me cookie, and that signing in still works.
login login-http on "${direct_http[@]}"
check 'direct HTTP: remember-me sign-in succeeds' signed_in login-http
check 'direct HTTP: remember-me cookie is not Secure' cookie_plain login-http cacti_remembers

login login-https on "${direct_https[@]}"
check 'direct HTTPS: remember-me sign-in succeeds' signed_in login-https
check 'direct HTTPS: remember-me cookie is Secure' cookie_secure login-https cacti_remembers

login login-trusted on "${trusted_tls[@]}"
check 'trusted proxy TLS: remember-me sign-in succeeds' signed_in login-trusted
check 'trusted proxy TLS: remember-me cookie is Secure' cookie_secure login-trusted cacti_remembers

login login-untrusted on "${untrusted_tls[@]}"
check 'untrusted X-Forwarded-Proto: remember-me sign-in succeeds' signed_in login-untrusted
check 'untrusted X-Forwarded-Proto: remember-me cookie is not Secure' cookie_plain login-untrusted cacti_remembers

# Graph responses must not be stored by shared caches, and must still render.
sid=$(cat "$tmp/login-http.sid")
shared_cache_safe() {
    local value
    value=$(header "$1" cache-control)
    grep -qiE '(^|[ ,])(private|no-store)([ ,]|$)' <<< "$value"
}
fetch graph-image "$base/graph_image.php?local_graph_id=$graph_id&rra_id=0" -H "Cookie: $sid"
check 'graph_image.php: renders an image' grep -qi '^content-type: image/' "$tmp/graph-image.hdr"
check 'graph_image.php: Cache-Control keeps shared caches out' shared_cache_safe graph-image

fetch graph-json "$base/graph_json.php?local_graph_id=$graph_id&rra_id=0" -H "Cookie: $sid"
check 'graph_json.php: returns the graph image' grep -q '"image"' "$tmp/graph-json.b"
check 'graph_json.php: Cache-Control keeps shared caches out' shared_cache_safe graph-json

fetch graph-xport "$base/graph_xport.php?local_graph_id=$graph_id&rra_id=0" -H "Cookie: $sid"
check 'graph_xport.php: returns an export' grep -q '^HTTP/[0-9.]* 200' "$tmp/graph-xport.hdr"
check 'graph_xport.php: Cache-Control keeps shared caches out' shared_cache_safe graph-xport

# CSP per mode. The default policy must stay as it is.
fetch csp-default "$base/index.php"
csp=$(header csp-default content-security-policy)
check 'default mode: enforcing CSP sent' test -n "$csp"
check 'default mode: script-src allows inline scripts' grep -q "'unsafe-inline'" <<< "$(csp_directive "$csp" script-src)"
check "default mode: connect-src is 'self'" test "$(csp_directive "$csp" connect-src)" = "connect-src 'self'"
check 'default mode: no report-only policy' lacks_header csp-default content-security-policy-report-only

setting content_security_alternate_sources 'https://cdn.example.test'
fetch csp-alternates "$base/index.php"
csp=$(header csp-alternates content-security-policy)
check 'alternate sources: still allowed for images' grep -q 'cdn.example.test' <<< "$(csp_directive "$csp" img-src)"
# 1.2.x lets alternate sources frame Cacti (#7591)
check 'alternate sources: frame-ancestors keeps self and the alternates' test "$(csp_directive "$csp" frame-ancestors)" = "frame-ancestors 'self' https://cdn.example.test"
setting content_security_alternate_sources ''

setting content_security_policy_script nonce-report
fetch csp-report "$base/index.php"
report_only=$(header csp-report content-security-policy-report-only)
enforcing=$(header csp-report content-security-policy)
check 'nonce-report mode: report-only policy carries the nonce' grep -q "'nonce-" <<< "$report_only"
check 'nonce-report mode: the default policy is still enforced' test -n "$enforcing"
check "nonce-report mode: enforced connect-src is 'self'" test "$(csp_directive "$enforcing" connect-src)" = "connect-src 'self'"
check 'nonce-report mode: enforced script-src allows inline scripts' grep -q "'unsafe-inline'" <<< "$(csp_directive "$enforcing" script-src)"
check 'nonce-report mode: enforced script-src allows eval like the nonce policy' grep -q "'unsafe-eval'" <<< "$(csp_directive "$enforcing" script-src)"
setting content_security_policy_script ''

if [[ -s "$tmp/php.err" ]]; then
    echo 'PHP errors from the server:'
    cat "$tmp/php.err"
fi

if (( failures > 0 )); then
    echo "$failures check(s) failed"
    exit 1
fi

echo 'ALL PASS'
