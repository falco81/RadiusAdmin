# Changelog

## 1.5.0 (2026-12-24)

- Certificates: the page says clearly what the server certificate is for and that the authority decides whose certificates get on the Wi-Fi
- Certificates: the server certificate and the authority are changed separately, with a warning about devices that would lose access
- Certificates: all accepted authorities are listed; another one can be added for a gradual change and the old one removed later
- A device certificate or an expired one is refused as an authority

## 1.4.0 (2026-12-24)

- Test sign-in explains a refusal (blocked user or group, ended access, wrong password, unknown user, unmet conditions) and what to do about it
- Test sign-in lists what an accepted user gets: VLAN, session length, groups and all other attributes; it warns about an incomplete VLAN
- Sign-ins: a wrong password is no longer shown as "User has no password here"

## 1.3.0 (2026-12-24)

- Wi-Fi sessions: "Close all in this list" closes all sessions without a current report at once, not only abandoned ones

## 1.2.0 (2026-12-24)

- New passwords of operators, RADIUS users and of your own account are entered twice and compared
- Overview: signal and time of the connected devices line up in columns

## 1.1.1 (2026-12-24)

- The tabs of Wi-Fi sessions and RADIUS server no longer show a small scroll bar on the right
- The update repository is filled in also on servers where an empty or a RadiusDeck repository was saved before

## 1.1.0 (2026-12-24)

- RadiusDeck is now called RadiusAdmin. `./install.sh --upgrade` takes over an installed RadiusDeck with all data
- Online updates come from https://github.com/falco81/RadiusAdmin and are ready to use without any setup
- Settings > Updates offers every newer version with its description, not only the latest one
- Every package has its own signature, checked before the package is unpacked
- The release list and its signature are always read from the same commit, so a check right after a release works
- An interrupted update is reported instead of waiting forever
- Manual installation and `--upgrade` no longer look at signatures
- Online updates can use a proxy (`proxy` in `/etc/radiusadmin/config.json`)

## 1.0.0 (2026-12-24)

First release, under the name RadiusDeck.

- Overview, live Wi-Fi sessions, timeline, history with CSV export and usage from 802.1X accounting
- Devices and sign-in log with the reason of every rejection
- Users, groups and access points; access point changes apply without a RADIUS restart
- VLAN and other reply attributes also reach EAP clients
- RADIUS server status, log, certificates, configuration editor with validation and sign-in test
- Optional UniFi integration: device names, signal, band, channel, live traffic, disconnect
- Nightly backups, change history, administrator and read-only roles, two-factor sign-in
- English and Czech, switched instantly; dark (default) and light theme
- Signed packages, `--upgrade`, `--rollback`, `--uninstall`, signed online updates from GitHub
