# Phase 0 — Project Inventory

- Timestamp (UTC): `2026-12-01T15:16:27.882673+00:00`
- Root: `C:\MY_ERP`
- Operating system: Windows / PowerShell
- Total files inventoried: **12385**
- Total bytes: **709,150,460**
- Binary/non-text files: **268**

## Git status classification

- ignored: 10096
- tracked: 894
- unknown: 1271
- untracked: 124

## File classification

- generated-or-third-party: 10082
- git-metadata: 1168
- project-owned: 1132
- release-artifact: 3

## Top-level distribution

- `vendor`: 9289
- `.git`: 1168
- `node_modules`: 781
- `app`: 357
- `resources`: 200
- `release`: 133
- `database`: 69
- `<root>`: 52
- `tests`: 51
- `AUDIT`: 43
- `videos`: 37
- `screenshots`: 34
- `documentation`: 32
- `config`: 28
- `docs`: 24
- `public`: 18
- `storage`: 18
- `.github`: 13
- `integrations`: 11
- `docker`: 9
- `license-server`: 7
- `bootstrap`: 5
- `routes`: 4
- `scripts`: 2

## Top extensions

- `.php`: 9131
- `<none>`: 1414
- `.md`: 452
- `.js`: 304
- `.json`: 213
- `.ts`: 120
- `.stub`: 90
- `.map`: 78
- `.mjs`: 65
- `.mts`: 57
- `.xsd`: 38
- `.sample`: 28
- `.cts`: 28
- `.png`: 28
- `.txt`: 27
- `.svg`: 27
- `.css`: 25
- `.dist`: 18
- `.yml`: 16
- `.cjs`: 15
- `.srt`: 15
- `.afm`: 14
- `.ttf`: 12
- `.ufm`: 12
- `.py`: 11

## Tracked environment-like files

- `.env.example`
- `docker/.env.docker`
- `license-server/.env.example`
- `release/shopify-connector/.env.example`

## Ignored sensitive files (paths only; contents not read)

- `.env`
- `.env.bak-20261124-134721`
- `.env.bak-20261124-161055`
- `.env.bak-20261124-222259`
- `.env.bak-20261124-223820`
- `.env.bak-20261124-224120`
- `.env.bak-20261125-151536`
- `database/database.sqlite`

## Scanned paths

All files under the repository root were enumerated, including `.git`, `vendor`, `node_modules`, `dist`, `public/build`, `release`, `screenshots`, and `videos`.

## Exclusions from content-level inspection

- `.git/`: internal Git objects; inventoried by path/size/hash only. History secret scanning is reported separately.
- `vendor/`, `node_modules/`, `dist/`, `public/build/`: generated or third-party content; inventoried and dependency manifests/lockfiles are audited. Generated files are not hand-edited.
- `release/*.zip`, `screenshots/`, `videos/`: binary artifacts; inventoried with type/size/hash only.
- Ignored `.env` and `.env.bak-*` files: paths confirmed ignored; contents deliberately not read or printed.

## Complete machine-readable inventory

`AUDIT/00_INVENTORY_ALL_FILES.csv` contains every inventoried file with Git status, classification, size, SHA-256, magic bytes, detected type, and modification time. Files over 2 MiB are inventoried but not hashed; `hash_note` records this.

## Notes

This inventory is evidence of discovery coverage. It does not by itself prove functionality or security; those results are recorded in the baseline, 103-check matrix, and test evidence files.
