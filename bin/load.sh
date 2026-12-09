#!/usr/bin/env bash
# Levanta un servidor aparte (puertos 8290/8643/8644) y corre tests/load.mjs contra él.
set -euo pipefail
cd "$(dirname "$0")/.."
export WS_VAR_DIR="$PWD/var/load" APP_PORT=8290 WS_PORT=8643 WS_INTERNAL_PORT=8644 PHP_WORKERS=16

rm -f var/load/state.json
mkdir -p var/load
bin/start.sh >var/load/server.log 2>&1 &
SERVER=$!
trap 'pkill -P $SERVER 2>/dev/null || true; kill $SERVER 2>/dev/null || true' EXIT
for _ in $(seq 50); do curl -fs "http://127.0.0.1:$WS_INTERNAL_PORT/health" >/dev/null 2>&1 && break; sleep 0.2; done

NODE_EXTRA_CA_CERTS="$WS_VAR_DIR/tls/cert.pem" node tests/load.mjs "$@"
