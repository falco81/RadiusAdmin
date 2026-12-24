# Administrator guide

## Access points

Access points > Add access point. The change applies immediately. An address
may be a single IP or an IPv4 range such as `192.168.40.0/24`; the most
specific entry wins. Clients written in `clients.conf` still work and keep
their priority.

Turn on "Require Message-Authenticator" if the access point supports it
(UniFi does). It protects against the BlastRADIUS attack.

## Users

- **Certificate (EAP-TLS):** the user name must equal the name the device sends. A device with a valid certificate from your CA is accepted even if no user exists here. To keep it out, create the user and block it, do not just delete it.
- **Password (PEAP):** the password is stored readable, as MSCHAPv2 requires. Showing it is recorded in the change history.
- **VLAN:** number or name. The access point must have RADIUS-assigned VLANs turned on for the network (UniFi: "RADIUS Assigned VLAN Support" in the RADIUS profile).

Changes apply at the next sign-in. To apply a block at once, disconnect the
device in Wi-Fi sessions.

RADIUS server > Test sign-in tries a name and a password. It says why a user is
refused, or which VLAN and other attributes an accepted user gets.

## Certificates

RADIUS server > Certificates shows two independent things:

- **Server certificate:** proves the server to devices, for certificate and password sign-ins alike. Replacing it does not change who may connect, but devices must trust the new one.
- **Authority of the devices:** every device with a valid certificate issued by it gets on the Wi-Fi, even without an entry in Users. Password sign-ins are not affected.

To change the authority without cutting devices off, choose Change authority >
Add another, give devices new certificates, then remove the old authority. Use
your own private authority, never a public one.

## Accounting

Access points must send RADIUS accounting, ideally with interim updates.
Sessions are shown as:

- **Online:** the access point reported recently.
- **No recent news:** no report for longer than the limit in Settings > General.
- **Abandoned:** the device has since opened a newer session, so the end was lost.

Abandoned sessions are closed every night at the time of their last report.
You can turn this off in Settings > Data and backups.

Sessions without recent news stay open, because the device may still be
connected. **Close all in this list** in Wi-Fi sessions ends them together with
the abandoned ones, also at the time of their last report.

## UniFi

1. In UniFi Network open Settings > Control Plane > Integrations (in older versions Settings > Integrations) and create an API key.
2. In RadiusAdmin open Settings > UniFi, enter the address, for example `https://wlc.example.net`, the key and the site (usually `default`).
3. Choose how to check the controller certificate: trusted by the server, your own CA, or not at all.

RadiusAdmin reads clients and access points and sends one command, disconnect
a client. Without UniFi everything except radio details keeps working, and
disconnecting uses RADIUS Disconnect-Request on port 3799.

## Backups

Every night at about 02:17 RadiusAdmin stores the database, `/etc/raddb` and
the EAP certificates in `/var/lib/radiusadmin/backups` and keeps the last 14.
The files contain passwords and private keys. Copy them to another machine and
protect them.

`install.sh --restore FILE` restores the database. Configuration files are in
`config.tar` inside the backup and are restored by hand.

## Configuration files

The editor checks the complete FreeRADIUS configuration before saving. An
invalid file is not saved and the server keeps running. Previous versions are
in `/var/lib/radiusadmin/file-history`. Saving restarts FreeRADIUS.
