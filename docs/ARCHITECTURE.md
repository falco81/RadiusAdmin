# Architecture and security

```
browser -- HTTPS --> Apache --> PHP-FPM (user apache) --> MariaDB
                                     |
                         /run/radiusadmin/helper.sock
                                     |
                          root helper (systemd socket)
                                     |
                    FreeRADIUS, radmin, certificates, backups, updates
```

## Files

| Path | Content |
|---|---|
| `/opt/radiusadmin/releases/*`, `current` | installed versions and a link to the active one |
| `/etc/radiusadmin/config.json` | database connection |
| `/etc/radiusadmin/release.pub` | public key trusted for online updates |
| `/var/lib/radiusadmin` | backups, file history, UniFi cache |

## Changes outside its own directories

- `httpd.conf`: `DocumentRoot`; `conf.d/daloradius.conf` is renamed to `.disabled`; `conf.d/radiusadmin.conf` is added.
- FreeRADIUS: `sites-available/radiusadmin-clients`, `radiusadmin-control`, `policy.d/radiusadmin`; lines marked `# RadiusAdmin` in `sites-available/default`; `read_clients = no` in `mods-available/sql`.
- systemd: `radiusadmin-helper.socket`, `radiusadmin-helper@.service`, `radiusadmin-nightly.service` and `.timer`.
- Database: tables `rd_*`, column `nas.require_ma`, a wider `operators.password`, one index on accounting.

`--uninstall` reverts everything except the database.

## Live access points

FreeRADIUS normally reads the `nas` table at start. Here it looks a sender up
at the first packet and remembers it for five minutes. When you change an
access point, the helper removes it from memory through `radmin`, so the next
packet uses the new data. Unknown senders get no answer and lookups are
rate-limited. Still, allow UDP 1812 and 1813 in the firewall only from your
management network.

If the database is down, access points that are not in memory cannot
sign anyone in. Put critical ones in `clients.conf`.

## Security

- The web application has no root rights. The helper accepts only a fixed list of operations with checked arguments, from the `apache` group only.
- Operator passwords are stored with bcrypt; older formats are converted at the next sign-in. Repeated failures are slowed down. Two-factor sign-in (TOTP) is optional.
- Cookies are `Secure`, `HttpOnly`, `SameSite=Strict`; every change needs a CSRF token; a strict Content-Security-Policy allows only the application's own files. Nothing is loaded from the internet.
- Every change is recorded in Settings > Change history.
- An administrator can edit FreeRADIUS configuration, which can run programs. Treat administrator accounts like root accounts.

## Online updates

The server reads `release/` of the GitHub repository at one exact commit and
checks, with the Ed25519 public key in `/etc/radiusadmin/release.pub`:

1. the signature of `releases.json`, the list of versions with the SHA-256 of each package,
2. the signature and the SHA-256 of the chosen package, before it is unpacked,
3. the signed `MANIFEST` inside: every file must match and no extra file may exist.

Only a higher version is installed. Any mismatch stops the update before
anything from the package runs. The root helper does all of this; the web
application only passes the chosen version number.

`install.sh` run by hand does not check signatures. Whoever can run it is
already root, and it is the way to move to a new release key.
