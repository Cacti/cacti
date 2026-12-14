#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Drive the OpenID Connect Login Provider through a real authorization code +
# PKCE sign-in against a containerised OpenID Connect provider. The driver runs
# in the e2e Cacti image, which carries the PHP extensions Composer checks for.
# The IdP sits on a private Docker network, so the provider reaches it through
# cacti_http() only with its Private Network setting on. The IdP serves a
# certificate made here for its host name, which the driver trusts.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"
# Hyphens only: the IdP host name is sent as a TLS server name.
PROJECT="${COMPOSE_PROJECT:-cacti-oidc-e2e-$$}"
PROJECT="${PROJECT//_/-}"
NETWORK="${PROJECT}-net"
IDP="${PROJECT}-idp"
IDP_IMAGE='ghcr.io/navikt/mock-oauth2-server@sha256:65d4ed47ce094cc3849e41e03499bfb32372d69c726ec22b3d5a19eba9bc787e' # 2.1.10
CACTI_IMAGE="${CACTI_E2E_IMAGE:-${PROJECT}-cacti}"
ISSUER="https://${IDP}:8443/cacti"
CERTS="$(mktemp -d "${TMPDIR:-/tmp}/cacti-oidc-certs.XXXXXX")"

cleanup() {
	docker rm -f "$IDP" >/dev/null 2>&1 || true
	rm -f "$CERTS"/idp.key "$CERTS"/idp.pem "$CERTS"/idp.p12
	rmdir "$CERTS" 2>/dev/null || true
	docker network rm "$NETWORK" >/dev/null 2>&1 || true
	if [[ -z "${CACTI_E2E_IMAGE:-}" ]]; then
		docker image rm "$CACTI_IMAGE" >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

if [[ -z "${CACTI_E2E_IMAGE:-}" ]]; then
	echo "[oidc-e2e] building the Cacti image"
	docker build -q --target runtime -t "$CACTI_IMAGE" -f "$SCRIPT_DIR/Dockerfile" "$REPO_DIR" >/dev/null
fi

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=${IDP}" -addext "subjectAltName=DNS:${IDP}" \
	-keyout "$CERTS/idp.key" -out "$CERTS/idp.pem" 2>/dev/null
openssl pkcs12 -export -in "$CERTS/idp.pem" -inkey "$CERTS/idp.key" -out "$CERTS/idp.p12" -passout pass:e2e-keystore
chmod 755 "$CERTS"
chmod 644 "$CERTS/idp.p12" "$CERTS/idp.pem"

docker network create "$NETWORK" >/dev/null
docker run -d --name "$IDP" --network "$NETWORK" -e SERVER_PORT=8443 -v "$CERTS:/certs:ro" \
	-e JSON_CONFIG="$(cat "$SCRIPT_DIR/oidc/mock-oauth2.json")" "$IDP_IMAGE" >/dev/null

echo "[oidc-e2e] waiting for the IdP at $ISSUER"
ready=0
for _ in $(seq 1 60); do
	if docker run --rm --network "$NETWORK" --entrypoint php "$CACTI_IMAGE" -r \
		'$c = stream_context_create(["ssl" => ["verify_peer" => false, "verify_peer_name" => false]]); exit(@file_get_contents($argv[1], false, $c) === false ? 1 : 0);' \
		"$ISSUER/.well-known/openid-configuration" >/dev/null 2>&1; then
		ready=1
		break
	fi
	sleep 2
done
if [[ "$ready" -ne 1 ]]; then
	echo "[oidc-e2e] the IdP never became ready" >&2
	docker logs "$IDP" >&2 || true
	exit 1
fi

docker run --rm --network "$NETWORK" -v "$CERTS/idp.pem:/certs/idp.pem:ro" --entrypoint php "$CACTI_IMAGE" \
	-d error_reporting='E_ALL & ~E_DEPRECATED' -d curl.cainfo=/certs/idp.pem tests/e2e/oidc/oidc_flow.php "$ISSUER"
