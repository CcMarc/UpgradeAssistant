# Upgrade Assistant Changelog

File headers (`@version` / `@updated`) record the release that last modified
each file, not the current release.

## v1.0.0 (2026-12-05)

First release.

- Standalone app for any Zen Cart version. Runs on the new server, reads
  the old store, never changes it.
- Old store by SFTP (password or key file) or FTP, on the same server
  (found automatically), or from a zip. A temporary helper packs the store
  and reads the database, then removes itself.
- Gets the matching official Zen Cart release, or asks for it.
- Database read live, or from a backup (.sql, .gz or .zip).
- Finds edited Zen Cart files, template overrides, added files, backup
  copies and runtime data, and groups added files into features by
  installed plugin, own folder and shared names.
- Shows when each feature was last changed, how many rows its tables hold
  and whether it is switched on. The owner can mark a feature as no longer
  needed: nothing is deleted, its files stay for reference and kept code
  that still refers to it is listed.
- Package with START_HERE.md, a prompt that sorts features first, looks for
  current Zen Cart and plugin replacements, and rebuilds only as
  encapsulated plugins with no core edits, STORE_MAP.md with a feature
  index, store-map.json, core edits beside their originals and the
  database findings.
- Secret screen masks passwords, keys, database logins, access words,
  personal details and IP addresses, by logic and in every file, and
  lists each masked spot by file, line and kind. Configure files are never
  packaged.
- Encoded add-ons are named, not packed.
- Diagnostic file with counts and masked name patterns, in the package and
  on the result screen, safe to share for support.
- One browser per install, 24 hour limit, Remove the assistant on every
  screen deletes everything it saved and itself.
- All text in language files.
