#!/bin/bash
# Creates a new Ed25519 release key pair OUTSIDE the repository.
# Usage: tools/keygen.sh DIRECTORY
set -euo pipefail
OUT=${1:?usage: tools/keygen.sh DIRECTORY}
REPO=$(cd "$(dirname "$0")/.." && pwd)
mkdir -p "$OUT"; OUT=$(cd "$OUT" && pwd)
case "$OUT/" in "$REPO"/*) echo "ERROR: choose a directory outside the repository, so the private key is never published." >&2; exit 1 ;; esac
[ ! -e "$OUT/radiusadmin-release.key" ] || { echo "ERROR: $OUT/radiusadmin-release.key already exists." >&2; exit 1; }
umask 077
openssl genpkey -algorithm ed25519 -out "$OUT/radiusadmin-release.key"
openssl pkey -in "$OUT/radiusadmin-release.key" -pubout -out "$OUT/radiusadmin-release.pub"
cp "$OUT/radiusadmin-release.pub" "$REPO/keys/release.pub"; chmod 644 "$REPO/keys/release.pub"
echo "Private key: $OUT/radiusadmin-release.key   (keep offline, never commit)"
echo "Public key:  keys/release.pub was replaced in the repository"
echo "Next: tools/build-release.sh --new-key KEY NOTE NOTE. Servers with the old key must then move by hand once: ./install.sh --upgrade"
