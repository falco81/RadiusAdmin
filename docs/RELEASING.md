# Releasing

## The keys

- `keys/release.pub`: public, part of the repository and of every package.
- `radiusadmin-release.key`: **private**. Whoever has it can run code as root on every server that uses online updates. Keep it offline, encrypted, outside the repository. Never commit it, send it or upload it, including to CI secrets.

`tools/build-release.sh` refuses to run if the key is inside the repository or
if the package would contain any private key. Turn on the commit check once
per clone:

```
git config core.hooksPath tools
```

## Publish a version

Every change of the application gets a new version.

1. Raise `VERSION` and describe the change in `CHANGELOG.md`.
2. `git add` new files; only files known to git are packed.
3. On the machine with the key:

   ```
   tools/build-release.sh /secure/radiusadmin-release.key "What is new" "Co je nového"
   ```

   Servers show these notes in English and Czech.
4. Commit and push everything to `main` together, including `release/`.

`release/` then contains, all signed:

| File | Content |
|---|---|
| `radiusadmin-X.Y.Z.tar.gz`, `.sig` | package; a signed `MANIFEST` inside covers every file |
| `releases.json`, `.sig` | list of all versions |

`tools/verify-release.sh` checks the folder with the public key. Published
packages are never changed. A mistake is fixed by a higher version.

Servers read `https://raw.githubusercontent.com/falco81/RadiusAdmin/main/release/`.
The repository must be public. A fork is set in Settings > Updates.

Database migrations go to `app/migrations/NNN_name.sql`, are applied once in
order and must only add things, so that a rollback keeps working.

## Replace the key

Do this if the key may have leaked, or once at the start to have a key nobody
else has ever seen:

```
tools/keygen.sh /secure/new-keys
```

Raise `VERSION`, update `CHANGELOG.md` and build with `--new-key`, which starts
a new list and removes the packages signed by the old key:

```
tools/build-release.sh --new-key /secure/new-keys/radiusadmin-release.key "What is new" "Co je nového"
```

Servers with the old key refuse the new packages online. Upgrade each of them
by hand once with `./install.sh --upgrade`; this stores the new public key and
online updates work again.

If the key leaked, first clear the repository name in Settings > Updates on
every server.

## Test an update without GitHub

Serve the `release` directory over HTTP and add to `/etc/radiusadmin/config.json`:

```
"update_base_url": "http://192.0.2.10:8000"
```

Signatures are checked all the same. Remove the line afterwards.
