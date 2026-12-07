#!/usr/bin/env bash
# Run only against the disposable, upgraded Cacti CI database.
set -euo pipefail
trap 'echo "HTTP profile check failed at line $LINENO" >&2' ERR
base=${CACTI_TEST_URL:-http://127.0.0.1/cacti}
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
sql() { mysql --batch --skip-column-names cacti -e "$1"; }
[[ $(sql "SELECT value FROM settings WHERE name='ci_upgrade_marker'") == preserved ]]

# Keep the two browser sessions independent. Use a valid form token so guest
# writes are rejected by the account policy rather than by CSRF middleware.
request() {
    local session=$1
    shift
    curl -sS --max-time 30 -b "$tmp/$session.cookies" -c "$tmp/$session.cookies" "$@"
}
token() {
    local value
    value=$(sed -n 's/.*var csrfMagicToken = "\([^"]*\)";.*/\1/p' "$1" | head -1)
    [[ -n "$value" ]] || { echo 'Missing CSRF token in response' >&2; return 1; }
    printf '%s' "$value"
}
save_preference() {
    request "$1" -o "$tmp/save" -w '%{http_code}' --data-urlencode "__csrf_magic=$2" \
        -d 'action=update_data&tab=general&name=show_graph_title&value=on' "$base/auth_profile.php"
}
sql "REPLACE INTO settings (name,value) VALUES ('guest_user','3')"
sql "UPDATE user_auth SET enabled='on' WHERE username='guest'"
# User Profile (realm 20) lets the guest reach the page, so the account policy refuses the write.
sql "INSERT IGNORE INTO user_auth_realm (realm_id,user_id) VALUES (20,3)"
request guest -fL -o "$tmp/graphs" "$base/graph_view.php?action=list&page=1"
if ! grep -q "id='graph_list'" "$tmp/graphs"; then
    echo 'Expected the guest graph list. The server returned:' >&2
    # shellcheck disable=SC2016 # PHP variables must reach the interpreter literally.

    php -r '
        $html = preg_replace("~<(script|style)\\b[^>]*>.*?</\\1>~is", "", file_get_contents($argv[1]));
        echo substr(trim(preg_replace("/\\s+/", " ", strip_tags($html))), 0, 350), PHP_EOL;
    ' "$tmp/graphs" >&2
    exit 1
fi
guest_token=$(token "$tmp/graphs")
[[ $(save_preference guest "$guest_token") == 403 ]]
[[ $(sql "SELECT COUNT(*) FROM settings_user WHERE user_id=3 AND name='show_graph_title'") == 0 ]]

password=$(openssl rand -hex 20)
hash=$(printf '%s' "$password" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);')
sql "UPDATE user_auth SET password='$hash', must_change_password='', password_change='' WHERE username='admin'"
request admin -fL -o "$tmp/login" "$base/index.php"
login_token=$(token "$tmp/login")
request admin -fL -o "$tmp/dashboard" --data-urlencode "__csrf_magic=$login_token" \
    --data-urlencode "login_password=$password" -d 'action=login&login_username=admin&realm=0' "$base/index.php"
request admin -fL -o "$tmp/profile" "$base/auth_profile.php"
admin_token=$(token "$tmp/profile")
[[ $(save_preference admin "$admin_token") == 200 ]]
[[ $(sql "SELECT value FROM settings_user WHERE user_id=1 AND name='show_graph_title'") == on ]]
