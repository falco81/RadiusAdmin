#!/bin/bash
#
# RadiusAdmin installer for AlmaLinux 9 and compatible systems.
# See docs/INSTALL.md. Run "./install.sh --help" for options.
#
set -Eeuo pipefail

ROOT=/opt/radiusadmin
OLD=/opt/radiusdeck   # the name of this product up to version 1.0.0
ETC=/etc/radiusadmin
STATE=/var/lib/radiusadmin
HTTPD=/etc/httpd/conf/httpd.conf
CONFD=/etc/httpd/conf.d
UNITS=/etc/systemd/system
SRC=$(cd "$(dirname "$(readlink -f "$0")")" && pwd)
KEEP=3
MODE=install YES=0 ARG=

say()  { printf '%s\n' "$*"; }
step() { printf '\n== %s\n' "$*"; }
die()  { printf 'ERROR: %s\n' "$*" >&2; if declare -F failed >/dev/null; then failed; fi; exit 1; }
confirm() { [ $YES = 1 ] && return 0; local a; read -rp "$1 [y/N] " a; [[ $a =~ ^[Yy]$ ]]; }
setup() { php "$1/app/bin/setup.php" "${@:2}"; }

usage() {
  cat <<U
RadiusAdmin $(cat "$SRC/VERSION" 2>/dev/null)

  ./install.sh                      install and replace the current web interface
  ./install.sh --upgrade            upgrade to the version in this package, offline;
                                    also takes over an installed RadiusDeck
  ./install.sh --rollback           return to the previously installed version
  ./install.sh --uninstall          remove RadiusAdmin, restore the previous web interface
  ./install.sh --reset-password U   set a new password for operator U
  ./install.sh --restore FILE       restore the database from a RadiusAdmin backup

  --yes                             do not ask for confirmation

install.sh does not check the package signature, so a manual upgrade always
works, even with a new release key. Only online updates from the web interface
check it.
U
}

while [ $# -gt 0 ]; do
  case $1 in
    --upgrade|--rollback|--uninstall) MODE=${1#--} ;;
    --reset-password|--restore) MODE=${1#--}; ARG=${2:-}; [ -n "$ARG" ] || die "$1 needs a value"; shift ;;
    --yes|-y) YES=1 ;;
    --help|-h) usage; exit 0 ;;
    *) usage >&2; die "unknown option $1" ;;
  esac
  shift
done

[ "$(id -u)" = 0 ] || die "run this script as root"
VERSION=$(tr -d '[:space:]' < "$SRC/VERSION") || die "VERSION is missing, the package is incomplete"
exec 9>/run/radiusadmin-install.lock
flock -n 9 || die "another installation is running"

# ---- building blocks -------------------------------------------------------

packages() {
  local need=() p
  for p in httpd mod_ssl php-cli php-fpm php-pdo php-mysqlnd php-mbstring openssl curl tar freeradius freeradius-mysql freeradius-utils; do
    rpm -q "$p" >/dev/null 2>&1 || need+=("$p")
  done
  command -v curl >/dev/null && need=("${need[@]/#curl/}")
  need=($(printf '%s\n' "${need[@]}" | sed '/^$/d'))
  [ ${#need[@]} = 0 ] || { say "Installing: ${need[*]}"; dnf install -y "${need[@]}"; }
  php -r 'exit(PHP_VERSION_ID >= 80100 && extension_loaded("pdo_mysql") && extension_loaded("mbstring") && extension_loaded("openssl") ? 0 : 1);' \
    || die "PHP 8.1 or newer with pdo_mysql, mbstring and openssl is required"
  if command -v getenforce >/dev/null && [ "$(getenforce)" = Enforcing ]; then
    say "NOTE: SELinux is enforcing. RadiusAdmin was tested with SELinux disabled; see docs/INSTALL.md."
  fi
}

trust_key() { # the key in this package decides which online updates are accepted next
  if [ -f "$ETC/release.pub" ] && [ "$(cat "$SRC/keys/release.pub")" != "$(cat "$ETC/release.pub")" ]; then
    say "The release key on this server is replaced by the one in this package."
  fi
  install -m 644 "$SRC/keys/release.pub" "$ETC/release.pub"
}

copy_release() {
  NEW=$ROOT/releases/$VERSION-$(date +%Y%m%d%H%M%S)
  mkdir -p "$NEW"
  tar -C "$SRC" --exclude=./release --exclude=./.git --exclude='./*.key' -cf - . | tar -C "$NEW" --no-same-owner -xf -
  chown -R root:root "$NEW"
  find "$NEW" -type d -exec chmod 755 {} +
  find "$NEW" -type f -exec chmod 644 {} +
  chmod 755 "$NEW/install.sh"
}

switch_to() { ln -sfn "$1" "$ROOT/current.new"; mv -Tf "$ROOT/current.new" "$ROOT/current"; }

directories() {
  install -d -m 755 "$ROOT" "$ROOT/releases" "$ETC" "$STATE"
  install -d -m 700 "$STATE/backups"
  install -d -m 750 -o apache -g apache "$STATE/cache"
}

deploy() { # deploy TREE: units, web server and FreeRADIUS files of that release
  install -m 644 "$1"/deploy/systemd/radiusadmin-* "$UNITS/"
  systemctl daemon-reload
  systemctl enable --now radiusadmin-helper.socket radiusadmin-nightly.timer >/dev/null 2>&1
  systemctl restart radiusadmin-helper.socket
  if ! grep -q 'DocumentRoot "/opt/radiusadmin/current/app/public"' "$HTTPD"; then
    [ -f "$STATE/httpd.conf.before" ] || cp -p "$HTTPD" "$STATE/httpd.conf.before"
    sed -i 's#^DocumentRoot .*#DocumentRoot "/opt/radiusadmin/current/app/public"#' "$HTTPD"
  fi
  if [ -f "$CONFD/daloradius.conf" ]; then mv "$CONFD/daloradius.conf" "$CONFD/daloradius.conf.disabled"; fi
  install -m 644 "$1/deploy/httpd/radiusadmin.conf" "$CONFD/radiusadmin.conf"
  httpd -t 2>/dev/null || { httpd -t; return 1; }
  systemctl reload-or-restart php-fpm httpd
  setup "$1" radius-apply
}

healthy() { # healthy VERSION
  local i out=
  for i in 1 2 3 4 5 6 7 8; do
    out=$(curl -sk --max-time 5 https://127.0.0.1/api/me || true)
    [[ $out == *"\"version\":\"$1\""* ]] && return 0
    sleep 1
  done
  say "The web interface did not answer as expected: ${out:0:300}" >&2
  return 1
}

prune() {
  local cur; cur=$(readlink -f "$ROOT/current")
  ls -1dt "$ROOT"/releases/*/ 2>/dev/null | sed 's#/$##' | grep -vxF "$cur" | tail -n +$KEEP | while read -r d; do rm -rf -- "$d"; done
}

database() {
  setup "$1" db-config
  if ! setup "$1" db-check >/dev/null 2>&1; then
    say "The FreeRADIUS database account may not create tables. The MariaDB root password is needed once."
    [ $YES = 0 ] || die "run the installer without --yes to enter the password"
    setup "$1" db-grant | mariadb -u root -p
    setup "$1" db-check
  fi
  setup "$1" migrate
}

undo_web() {
  if [ -f "$STATE/httpd.conf.before" ]; then
    local r; r=$(grep -m1 '^DocumentRoot ' "$STATE/httpd.conf.before")
    sed -i "s#^DocumentRoot .*#$r#" "$HTTPD"; rm -f "$STATE/httpd.conf.before"
  fi
  rm -f "$CONFD/radiusadmin.conf"
  if [ -f "$CONFD/daloradius.conf.disabled" ]; then mv "$CONFD/daloradius.conf.disabled" "$CONFD/daloradius.conf"; fi
  systemctl reload-or-restart php-fpm httpd || true
}

undo_units() {
  systemctl disable --now radiusadmin-helper.socket radiusadmin-nightly.timer >/dev/null 2>&1 || true
  rm -f "$UNITS"/radiusadmin-*; systemctl daemon-reload
}

# ---- actions ---------------------------------------------------------------

do_install() {
  [ ! -e "$ROOT/current" ] || die "RadiusAdmin is already installed. Use --upgrade."
  [ ! -e "$OLD/current" ] || die "RadiusDeck, the former name of RadiusAdmin, is installed. Use --upgrade to take it over."
  say "RadiusAdmin $VERSION replaces the web interface on this server."
  say "Users, groups, access points and accounting stay in the existing database."
  say "FreeRADIUS restarts once."
  confirm "Continue?" || exit 1
  step "Packages"; packages
  directories
  failed() { trap - ERR; say; say "Installation failed, restoring the previous state." >&2; undo_web; undo_units; [ -e "$ROOT/current" ] && setup "$ROOT/current" radius-revert 2>/dev/null; rm -rf "$ROOT"; exit 1; }
  trap failed ERR
  step "Database"; database "$SRC"
  step "Files"; copy_release; trust_key; switch_to "$NEW"; say "$NEW"
  step "Services"; deploy "$NEW"
  step "Check"; healthy "$VERSION"
  trap - ERR
  say "RadiusAdmin $VERSION is running at https://$(hostname -f 2>/dev/null || hostname)/"
  say "Sign in with your existing operator name and password."
}

# RadiusDeck 1.0.0 -> RadiusAdmin: same database, new names of directories,
# services and FreeRADIUS files. On failure RadiusDeck is put back.
do_takeover() {
  say "RadiusDeck $(cat "$OLD/current/VERSION") becomes RadiusAdmin $VERSION."
  say "Settings, operators, history and backups are kept. FreeRADIUS restarts twice."
  confirm "Continue?" || exit 1
  [ ! -e "$ETC" ] && [ ! -e "$STATE" ] || die "$ETC or $STATE already exists. Move it away first."
  step "Packages"; packages
  failed() {
    trap - ERR
    say; say "Upgrade failed, restoring RadiusDeck." >&2
    undo_units
    rm -f "$CONFD/radiusadmin.conf"
    if [ -e /etc/raddb/sites-available/radiusadmin-clients ]; then setup "$SRC" radius-revert || true; fi
    if [ -d "$ETC" ]; then mv "$ETC" /etc/radiusdeck; fi
    if [ -d "$STATE" ]; then mv "$STATE" /var/lib/radiusdeck; fi
    if [ -f /etc/radiusdeck/release.pub.radiusdeck ]; then mv -f /etc/radiusdeck/release.pub.radiusdeck /etc/radiusdeck/release.pub; fi
    sed -i "s#^DocumentRoot .*#DocumentRoot \"$OLD/current/app/public\"#" "$HTTPD"
    rm -rf "$ROOT"
    bash "$OLD/current/install.sh" --upgrade --yes
    exit 1
  }
  trap failed ERR
  step "RadiusDeck"
  systemctl disable --now radiusdeck-helper.socket radiusdeck-nightly.timer >/dev/null 2>&1 || true
  setup "$OLD/current" radius-revert
  rm -f "$UNITS"/radiusdeck-* "$CONFD/radiusdeck.conf"; systemctl daemon-reload
  mv /etc/radiusdeck "$ETC"; mv /var/lib/radiusdeck "$STATE"; rm -f "$STATE/previous"
  cp -p "$ETC/release.pub" "$ETC/release.pub.radiusdeck"
  directories
  step "Database"; database "$SRC"
  step "Files"; copy_release; trust_key; switch_to "$NEW"; say "$NEW"
  step "Services"; deploy "$NEW"
  step "Check"; healthy "$VERSION"
  trap - ERR
  rm -f "$ETC/release.pub.radiusdeck"; rm -rf "$OLD"
  say "RadiusAdmin $VERSION is running. RadiusDeck was removed."
}

do_upgrade() {
  if [ ! -e "$ROOT/current" ] && [ -e "$OLD/current" ]; then do_takeover; return; fi
  [ -e "$ROOT/current" ] || die "RadiusAdmin is not installed. Run ./install.sh without options."
  local old oldver; old=$(readlink -f "$ROOT/current"); oldver=$(cat "$old/VERSION")
  say "Upgrading RadiusAdmin $oldver to $VERSION"
  if [ "$(printf '%s\n%s\n' "$oldver" "$VERSION" | sort -V | tail -1)" != "$VERSION" ]; then
    confirm "The package is OLDER than the installed version. Continue?" || exit 1
  fi
  step "Packages"; packages
  directories
  local oldkey; oldkey=$(mktemp); cp "$ETC/release.pub" "$oldkey" 2>/dev/null || true
  failed() { trap - ERR; say; say "Upgrade failed, returning to version $oldver." >&2; switch_to "$old"; [ -s "$oldkey" ] && install -m 644 "$oldkey" "$ETC/release.pub"; deploy "$old" || true; [ -n "${NEW:-}" ] && rm -rf "$NEW"; exit 1; }
  trap failed ERR
  step "Database"; database "$SRC"
  step "Files"; copy_release; trust_key; switch_to "$NEW"; say "$NEW"
  step "Services"; deploy "$NEW"
  step "Check"; healthy "$VERSION"
  trap - ERR
  rm -f "$oldkey"; echo "$old" > "$STATE/previous"; prune
  say "RadiusAdmin $VERSION is running."
}

do_rollback() {
  local prev; prev=$(cat "$STATE/previous" 2>/dev/null || true)
  [ -n "$prev" ] && [ -d "$prev" ] || die "there is no previous version to return to"
  local cur; cur=$(readlink -f "$ROOT/current")
  confirm "Return from $(cat "$cur/VERSION") to $(cat "$prev/VERSION")?" || exit 1
  switch_to "$prev"; deploy "$prev"; healthy "$(cat "$prev/VERSION")"
  echo "$cur" > "$STATE/previous"
  say "RadiusAdmin $(cat "$prev/VERSION") is running."
}

do_uninstall() {
  [ -e "$ROOT/current" ] || die "RadiusAdmin is not installed"
  confirm "Remove RadiusAdmin and restore the previous web interface?" || exit 1
  setup "$ROOT/current" radius-revert
  undo_web; undo_units
  rm -rf "$ROOT"
  say "Removed. Kept: the database (tables starting with rd_ can be dropped), $ETC and $STATE with backups."
}

case $MODE in
  install) do_install ;;
  upgrade) do_upgrade ;;
  rollback) do_rollback ;;
  uninstall) do_uninstall ;;
  reset-password) setup "$SRC" reset-password "$ARG" ;;
  restore) [ -f "$ARG" ] || die "file $ARG not found"; confirm "Replace the current database with $ARG? FreeRADIUS stops during the import." || exit 1; setup "$SRC" restore "$ARG" ;;
esac
