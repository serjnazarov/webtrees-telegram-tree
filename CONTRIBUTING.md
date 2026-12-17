# Contributing and release process

## What counts as a release

A release is a fixed point, not just code in `main`:

- `module/module.php` (`CUSTOM_VERSION`) and the repository-root `VERSION` contain the same version;
- `CHANGELOG.md` has a dated section for that version (for example `## 0.6.0 — 2027-01-15`);
- a git tag `vX.Y.Z` points to that commit;
- GitHub Releases has an entry for the tag with short notes.

`main` is development. Changes that are merged but not released stay under `## Unreleased` in `CHANGELOG.md`. Do not move an existing release tag; ship fixes in a new patch version instead.

## Versioning (SemVer)

- `MAJOR` — breaking changes (after 1.0): settings keys/DB layout, module API, incompatible webtrees versions.
- `MINOR` — new features without breaking existing installations: new command, language, privacy mode, update check.
- `PATCH` — bug fixes and small improvements without new features.
- Before `1.0.0`, breaking changes are allowed in `0.x` minor releases, but they must be called out in the changelog. `0.x` is a public beta; `1.0.0` means the first stable release and compatibility promises.

## Release checklist

1. Make sure tests pass and check the module on a clean webtrees installation when preparing a new minor/major release.
2. Move the `Unreleased` section in `CHANGELOG.md` to `## X.Y.Z — YYYY-MM-DD`; leave a fresh empty `Unreleased` section above it.
3. Bump `CUSTOM_VERSION` in `module/module.php` and the root `VERSION` file; they must match.
4. Commit, then tag the commit: `git tag -a vX.Y.Z -m "X.Y.Z"` and `git push origin main --tags`.
5. Create a GitHub Release for the tag with the changelog summary and update notes.
6. Mention whether the installation is a folder replacement and whether settings/DB keys changed.

## Installation / upgrade

There is no auto-installer. Users replace the `modules_v4/telegram-tree/` folder with the new `module/` contents. Settings live in the webtrees database under the module key `_telegram-tree_` and are kept across upgrades; restart the background poller from the admin page if that delivery mode is used.
