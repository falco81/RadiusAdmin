# RadiusAdmin

A web interface for a FreeRADIUS server that guards an 802.1X network,
primarily Wi-Fi. It works on top of the standard FreeRADIUS SQL schema and
replaces daloRADIUS without moving any data.

## What it does

- **Wi-Fi accounting:** who is online, on which access point, when devices roamed, how much they transferred.
- **Sign-ins:** every attempt with device, method and the reason of a rejection.
- **Live access points:** adding, changing or removing a RADIUS client applies at once, without a restart.
- **Users and groups:** certificate or password sign-in, blocking, expiry, VLAN.
- **Server:** status, log, certificates, configuration files with validation, sign-in test, backups.
- **UniFi (optional):** device names, signal, band and channel from the controller.
- English and Czech, dark and light theme, phone and desktop.

## Requirements

AlmaLinux 9 or compatible, FreeRADIUS 3.0 with the SQL module on MariaDB,
Apache with HTTPS, PHP 8.1 or newer.

## Install

Download the newest `radiusadmin-X.Y.Z.tar.gz` from [release/](release/) and run as root:

```
tar xzf radiusadmin-X.Y.Z.tar.gz
cd radiusadmin-X.Y.Z
./install.sh
```

Later versions are offered in Settings > Updates, or install a package offline
with `./install.sh --upgrade`. `./install.sh --help` lists all options.

Sign in with your existing daloRADIUS operator name and password.

## Documentation

- [docs/INSTALL.md](docs/INSTALL.md): installation, upgrade, rollback, removal, troubleshooting
- [docs/ADMIN.md](docs/ADMIN.md): daily use, UniFi, backups
- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md): how it works, what it changes, security model
- [docs/RELEASING.md](docs/RELEASING.md): building, signing and publishing releases, replacing the key

## License

MIT, see [LICENSE](LICENSE). Fonts: SIL Open Font License 1.1.
