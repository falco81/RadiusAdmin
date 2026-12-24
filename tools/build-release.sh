#!/bin/bash
# Builds and signs a release package.
# Usage: tools/build-release.sh [--new-key] PRIVATE_KEY "English note" "Czech note"
# Result in release/: radiusadmin-VERSION.tar.gz, releases.json and a .sig for each.
# --new-key starts a new list after the key was replaced and removes older packages.
set -euo pipefail
usage='usage: tools/build-release.sh [--new-key] PRIVATE_KEY "English note" "Czech note"'
NEWKEY=0; [ "${1:-}" != --new-key ] || { NEWKEY=1; shift; }
KEY=$(readlink -f "${1:?$usage}") NOTE_EN=${2:?$usage} NOTE_CS=${3:?$usage}
die() { echo "ERROR: $*" >&2; exit 1; }
umask 022
cd "$(dirname "$0")/.."
REPO=$PWD LIST=release/releases.json
case "$KEY" in "$REPO"/*) die "the private key must not be inside the repository." ;; esac
VERSION=$(tr -d '[:space:]' < VERSION)
[[ $VERSION =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "VERSION must look like 1.2.3"
grep -qF "## $VERSION " CHANGELOG.md || die "CHANGELOG.md has no section for $VERSION"
cmp -s <(openssl pkey -in "$KEY" -pubout) keys/release.pub || die "keys/release.pub does not belong to this private key."
if [ $NEWKEY = 1 ]; then rm -f release/*
elif [ -f $LIST ]; then
  # Never sign entries that were not signed before.
  tools/verify-release.sh >/dev/null || die "release/ does not verify with the current key. After replacing the key use --new-key."
  LAST=$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["releases"][0]["version"];' $LIST)
  [ "$LAST" != "$VERSION" ] && [ "$(printf '%s\n%s\n' "$LAST" "$VERSION" | sort -V | tail -1)" = "$VERSION" ] || die "version $LAST is already published, raise VERSION."
fi

T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
P=$T/radiusadmin-$VERSION; mkdir "$P"
PARTS=(VERSION README.md CHANGELOG.md LICENSE install.sh app deploy docs keys tools)
# Only files known to git are packed, so nothing gets in by accident.
NEWFILES=$(git ls-files --others -- "${PARTS[@]}"); [ -z "$NEWFILES" ] || die "not in git (git add or remove them first): $NEWFILES"
git ls-files -z -- "${PARTS[@]}" | xargs -0 cp --parents -t "$P"
[ "$(ls "$P/keys")" = release.pub ] || die "keys/ may contain only release.pub"
no_secret() { # also finds the key without its PEM header
  ! grep -rlE -- '-----BEGIN ([A-Z]+ )*PRIVATE KEY-----' "$1" >&2 && ! grep -rlFf <(grep -v -- '-----' "$KEY") "$1" >&2 || die "the files above contain a private key. Nothing was published."
}
no_secret "$P"
find "$P" -type l | grep . && die "symbolic links are not allowed in a package."
find "$P" -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
bash -n "$P/install.sh"

sign() { openssl pkeyutl -sign -inkey "$KEY" -rawin -in "$1" -out "$T/sig" && base64 -w0 "$T/sig" > "$1.sig" && echo >> "$1.sig"; }
(cd "$P" && find . -type f ! -name MANIFEST ! -name MANIFEST.sig -printf '%P\0' | LC_ALL=C sort -z | xargs -0 sha256sum > MANIFEST)
sign "$P/MANIFEST"
mkdir -p release
F=release/radiusadmin-$VERSION.tar.gz
tar -C "$T" --sort=name --owner=0 --group=0 --numeric-owner --mode='u=rwX,go=rX' -czf "$F" "radiusadmin-$VERSION"
sign "$F"
F=$F V=$VERSION EN=$NOTE_EN CS=$NOTE_CS php -r '
  $l = is_file($argv[1]) ? json_decode(file_get_contents($argv[1]), true)["releases"] : [];
  $f = getenv("F");
  array_unshift($l, ["version" => getenv("V"), "released" => date("Y-m-d"), "file" => basename($f), "size" => filesize($f), "sha256" => hash_file("sha256", $f), "notes" => ["en" => getenv("EN"), "cs" => getenv("CS")]]);
  echo json_encode(["product" => "radiusadmin", "releases" => $l], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";' $LIST > "$T/releases.json"
cp "$T/releases.json" $LIST
sign $LIST
no_secret release
tools/verify-release.sh
