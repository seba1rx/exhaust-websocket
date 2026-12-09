#!/usr/bin/env bash
# Descarga el binario oficial de Centrifugo y verifica su suma SHA-256.
set -euo pipefail
cd "$(dirname "$0")/.."

VERSION=6.10.5
# 6.10.5 o superior: antes allowed_origins no se aplicaba en algunos transportes
SHA256=5b6faa33973807f6f1703295c59d80f5bce728fb4586dcad686103eb10e778b2
FILE="centrifugo_${VERSION}_linux_amd64.tar.gz"

mkdir -p var/bin
curl -fsSL -o "var/bin/$FILE" "https://github.com/centrifugal/centrifugo/releases/download/v${VERSION}/${FILE}"
echo "$SHA256  var/bin/$FILE" | sha256sum -c -
tar -xzf "var/bin/$FILE" -C var/bin centrifugo
var/bin/centrifugo version
