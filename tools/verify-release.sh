#!/bin/bash
# Checks release/ with the public key: every signature, every hash, nothing extra.
# Usage: tools/verify-release.sh [PUBLIC_KEY]     (default keys/release.pub)
set -euo pipefail
cd "$(dirname "$0")/.."
PUB=${1:-keys/release.pub}
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
die() { echo "ERROR: $*" >&2; exit 1; }
check() { base64 -d "$1.sig" > "$T/sig" && openssl pkeyutl -verify -pubin -inkey "$PUB" -rawin -in "$1" -sigfile "$T/sig" >/dev/null 2>&1 || die "the signature of $1 is not valid"; }
check release/releases.json
known=" releases.json releases.json.sig "
while read -r version file sha; do
  F=release/$file; [ -f "$F" ] || die "$F is missing"
  check "$F"
  [ "$(sha256sum "$F" | cut -d' ' -f1)" = "$sha" ] || die "$F does not match releases.json"
  rm -rf "$T/x"; mkdir "$T/x"; tar -xzf "$F" -C "$T/x"
  D=$T/x/radiusadmin-$version; check "$D/MANIFEST"
  (cd "$D" && sha256sum --quiet -c MANIFEST) || die "$F contains a changed file"
  [ "$(find "$D" -type f ! -path "$D/MANIFEST" ! -path "$D/MANIFEST.sig" | wc -l)" = "$(wc -l < "$D/MANIFEST")" ] || die "$F contains an unsigned file"
  known+="$file $file.sig "
  echo "OK  $file"
done < <(php -r 'foreach (json_decode(file_get_contents("release/releases.json"), true)["releases"] as $r) echo "$r[version] $r[file] $r[sha256]\n";')
for f in release/*; do case "$known" in *" ${f#release/} "*) ;; *) die "$f is not a part of any release" ;; esac; done
