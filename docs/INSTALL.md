# Installation and upgrades

Run everything as root. Take a VM snapshot first.

## Install

```
tar xzf radiusadmin-X.Y.Z.tar.gz
cd radiusadmin-X.Y.Z
./install.sh
```

The installer:

1. installs missing packages with `dnf`,
2. reads the database connection from FreeRADIUS and adds its own tables (`rd_*`) and a few columns; existing data is kept,
3. copies the application to `/opt/radiusadmin` and points Apache to it,
4. connects FreeRADIUS and restarts it once,
5. checks that everything answers. If any step fails, the previous state is restored.

If the FreeRADIUS database account may not create tables, the installer asks
once for the MariaDB root password.

Sign in with an existing operator. The account
`administrator` can change everything, other daloRADIUS operators start
read-only. If there is no `administrator`, all of them get full access. Change
roles in Settings > Operators. If you do not remember the password, use
`--reset-password`.

The installation directory can be deleted afterwards. The installed copy of
the script is `/opt/radiusadmin/current/install.sh`.

## Upgrade

### Online

Settings > Updates > Check for updates shows the versions newer than the
installed one. Choose one and confirm; the page reloads when it is done.
Online updates are installed only if they are signed by the key in
`/etc/radiusadmin/release.pub`. The server needs HTTPS access to
`raw.githubusercontent.com` and `api.github.com`. If it has to use a proxy, add
to `/etc/radiusadmin/config.json`:

```
"proxy": "http://proxy.example.net:3128"
```

### Offline

Unpack the new package and run:

```
./install.sh --upgrade
```

This never checks signatures, so it also works after the release key was
replaced; the key in the package becomes the key for the next online updates.
Only run packages you got from a source you trust.

A failed upgrade, online or offline, returns to the installed version by itself.

### From RadiusDeck

RadiusAdmin was called RadiusDeck up to version 1.0.0. Its online update cannot
do this step. Unpack the RadiusAdmin package and run `./install.sh --upgrade`
once. Settings, operators, history and backups are kept, `/etc/radiusdeck` and
`/var/lib/radiusdeck` are renamed, and FreeRADIUS restarts twice. If anything
fails, RadiusDeck is put back.

## Other actions

| Command | Purpose |
|---|---|
| `install.sh --rollback` | return to the previous version |
| `install.sh --uninstall` | remove RadiusAdmin and bring back the previous web interface |
| `install.sh --reset-password NAME` | set a new password for an operator, also turns off two-factor sign-in |
| `install.sh --restore FILE` | restore the database from a backup |

Add `--yes` to skip questions.

A rollback changes the application, not the database. Migrations only add
tables and columns, so the previous version keeps working.

After `--uninstall` the database, `/etc/radiusadmin` and `/var/lib/radiusadmin`
(with backups) stay. Tables starting with `rd_` can be dropped.

## SELinux

RadiusAdmin was developed for a server with SELinux disabled and ships no
policy. In enforcing mode, the web server will probably be denied access to
the helper socket. Test in permissive mode and build a local module from the
denials (`ausearch -m avc -ts recent | audit2allow -M radiusadmin`).

## Troubleshooting

| Problem | Look at |
|---|---|
| The page does not open | `journalctl -u httpd -u php-fpm`, `/var/log/httpd/error_log` |
| "The system helper does not answer" | `systemctl status radiusadmin-helper.socket`, `journalctl -u 'radiusadmin-helper@*'` |
| An access point is ignored | Access points lists unknown senders; compare the shared secret |
| FreeRADIUS does not start | `radiusd -XC` |
| Nightly job | `journalctl -u radiusadmin-nightly` |
