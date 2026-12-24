# RadiusAdmin

Web interface for FreeRADIUS (AlmaLinux 9, PHP 8.1+, MariaDB, no frameworks, no build step).
Start with `docs/ARCHITECTURE.md` and `docs/RELEASING.md`. Formerly RadiusDeck; database tables keep the prefix `rd_`.

## Rules

- Push directly to `main`.
- Every change of the application is a new version: raise `VERSION`, add a `CHANGELOG.md` section, build and sign with `tools/build-release.sh`, run `tools/verify-release.sh`, commit code and `release/` together. Never change a published package.
- The private release key never gets into the repository, a package, a log or CI. The owner provides it for signing; keep it outside the repository. Run `git config core.hooksPath tools` in every clone.
- Signatures are checked only by online updates (`app/src/Update.php`). `install.sh` must never check them, so that a manual `--upgrade` always works, even with a new release key.
- Application CLI, code and documentation are in English. The UI is English and Czech: every text goes to `app/public/assets/i18n.js` in both languages.
- Migrations only add; `--rollback` must keep working.
- Test installation and upgrades in an `almalinux/9-init` container (`freeradius-mysql` is in the `crb` repository).
