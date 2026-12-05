# Upgrade Assistant for Zen Cart

![UpgradeAssistant](https://socialify.git.ci/CcMarc/UpgradeAssistant/image?custom_description=Map+every+change+made+to+an+old+Zen+Cart+store+and+package+it+for+the+upgrade&description=1&font=Inter&forks=1&issues=1&language=1&name=1&owner=0&pattern=Signal&pulls=1&stargazers=1&theme=Auto)

[![Version](https://badgen.net/badge/version/v1.0.0/0e8a16)](https://github.com/CcMarc/UpgradeAssistant/blob/main/CHANGELOG.md) [![PHP](https://badgen.net/badge/php/8.3%2B/777BB4)](https://www.php.net/)
[![Zen Cart](https://badgen.net/badge/zen%20cart/any%20version/F6851F)](https://www.zen-cart.com/)
[![License](https://badgen.net/badge/license/GPL-2.0/blue)](https://www.zen-cart.com/license/2_0.txt)
[![Last Commit](https://badgen.net/github/last-commit/CcMarc/UpgradeAssistant/main)](https://github.com/CcMarc/UpgradeAssistant/commits/main)
[![Release](https://badgen.net/github/release/CcMarc/UpgradeAssistant)](https://github.com/CcMarc/UpgradeAssistant/releases/latest)

Finds every change made to an older Zen Cart store and packs it up so an
AI assistant or a developer can carry the store to the current Zen Cart.

Years of add-ons and small edits are hard to remember. The assistant
compares the old store with the official Zen Cart release it was built
from, groups what it finds into features, reads which database tables and
settings were added, and builds one package with a ready-made prompt.

It runs on your new server, not on the old store, and works with any Zen
Cart version. It only reads the old store. It never changes it.

## How it works

1. Upload the `upgrade_assistant` folder to your new server and open it in
   a browser.
2. Tell it where the old store is: another server (SFTP or FTP login), this
   server, or a zip of the site files.
3. It collects the files, gets the matching official Zen Cart release,
   reads the database layout and compares everything.
4. You see your store at a glance: the custom features, the edited Zen
   Cart files and the extra database tables. Each feature shows when it was
   last changed. Mark anything you know you no longer need. Nothing is
   deleted: the AI gets the files for reference but won't rebuild them.
5. Download the package and give it to an AI or a developer. The prompt to
   paste is on the screen.
6. Click **Remove the assistant** (on every screen) when you are done. Your
   login details, the copies of your files and the assistant itself are
   deleted.

When something can't be done automatically, the page asks for the one
thing it needs and says how to get it.

![Where is your old store](images/connect.png)

![What the assistant found](images/result.png)

![Hand off](images/handoff.png)

## Requirements

- A server with PHP 8.3 or later and the zip extension. The new server
  you are moving to is the natural place.
- For an old store on another server: its SFTP or FTP login. FTP needs the
  `ftp` extension. SFTP is built in, with a password or a key file.
- For reading the database directly: the `mysqli` extension. Otherwise the
  page asks for a database backup.

The old store needs nothing. Any Zen Cart version and any PHP version
works there.

## Install

1. Upload the `upgrade_assistant` folder to your new server, anywhere the
   web can reach, for example `https://newsite.com/upgrade_assistant/`.
2. Open that address in your browser.

The first browser to open it claims it. Any other browser is refused. It
stops working 24 hours after first use.

## Finding the old store

- **On another server.** Enter the SFTP or FTP login from your hosting
  account. The assistant finds the store, places a small temporary helper
  in it, and has the helper pack the store's code files and read the
  database layout. Over SFTP the helper runs as a command on the server.
  Otherwise it is called over the web, only at the server you logged in
  to. The helper has a one-time key, refuses to run after 30 minutes and
  deletes itself when done. When a helper can't run, the files are copied
  one by one instead.
- If the connection fails, check that each server allows the other. Some
  hosts only accept FTP or SFTP from approved addresses, and some block
  the new server from connecting out.
- **On this server.** The assistant looks for Zen Cart stores in the same
  hosting account and lists them. You can also type the folder.
- **A zip of the site.** Drop it on the page. Large files are sent in
  small pieces, so the server's upload limit does not matter.

Images, cache, logs, archives, library tests and docs, and data a program
wrote while it ran are skipped.

## The database

The assistant reads table, column and setting names, how many rows each
table holds, and the values of on/off and installed-module settings, so it
can tell what is still in use. It never reads other setting values or any
customer data.

- For a store on this server, or reached through the helper, it reads the
  database with the store's own settings.
- Otherwise it asks for a backup. In the old store's admin, open Tools,
  then Backup MySQL (or the backup tool you use), and drop the file on the
  page. `.sql`, `.sql.gz` and `.zip` are read. The file is deleted once
  read.
- You can skip this. The package then covers files only and says so.

Settings and tables that come with Zen Cart itself, including those of
older versions and of Zen Cart's own payment and shipping modules, are not
reported.

## The official release

The assistant downloads the Zen Cart release that matches your store from
the [Zen Cart repository](https://github.com/zencart/zencart/releases),
where every release from 1.5.0 on is published. When the download is not
possible, or the store is older than 1.5.0, the page gives the link and
asks you to drop the zip.

## What is in the package

```
START_HERE.md        how to use the package, and the prompt to paste
STORE_MAP.md         the summary, opening with a one-row-per-feature index
store-map.json       the same, for tools
features/<name>/     each custom feature's files, laid out like the store
core-edits/          each edited Zen Cart file beside its .ORIGINAL
not-used/            features marked as no longer needed, for reference only
database/schema.md   extra tables, columns, settings, admin pages, row counts
                     and which modules are switched on
details/             what was left out, every masked spot by file, line and
                     kind (never the value), and the diagnostic file
reference/           Zen Cart's sample configure files
```

- Files are grouped into features by installed plugin, by the folders an
  add-on created and by the names they share across folders. Database
  tables and settings join the feature they belong to. The grouping is a
  guess and is labeled as one.
- To help tell what is still in use, each feature shows when its code was
  last changed, how many rows its tables hold and whether its on/off
  setting is on. Only on/off and installed-module settings are read, never
  other setting values or row data.
- Encoded add-ons (ionCube and the like) cannot be read, so each such file
  is replaced by a one-line note saying the add-on must be replaced.
- Library tests, examples and docs, temp and session files, and data a
  program wrote while it ran are skipped.
- Features marked as no longer needed go in `not-used/`, for reference
  only, with their tables and settings listed for removal from the new
  store. Every place where kept code still refers to them (a function, a
  class, a constant, a file name or a table) is listed, so nothing breaks
  without a warning.
- The prompt has the AI read old add-ons only to learn what they do for
  the store, then look for that job in current Zen Cart and current
  plugins before rebuilding anything as a new plugin. Old add-on code is
  not carried over.
- The prompt keeps Zen Cart's own files untouched: changes go into
  observers, template overrides and encapsulated plugins. If a core edit
  truly cannot be avoided, the AI must explain why first and list it in
  CORE_EDITS.md so it can be redone after each Zen Cart update.
- Template files that replace a Zen Cart file come with that file beside
  them as `.ORIGINAL`.
- The admin folder is always written as `admin/`.

Left out on purpose, and counted in `STORE_MAP.md` with the full lists in
`details/left-out.md`:

- `configure.php` files.
- Backup copies such as `orders.php.bak`, `copy of tpl_header.php` or
  `functions_general_2019-03-01.php`.
- Template files that are exact copies of Zen Cart files.
- Images, cache, logs and archives.

## Privacy and security

- The SFTP or FTP login is kept encrypted, with the key only in your
  browser. It is erased as soon as the files are collected.
- `configure.php` is read only for the database settings, as text. It is
  never run, never shown and never packaged.
- Files are screened for things that look like secrets, such as a
  password, a token or a key, a database login written straight into
  code, a password checked in a web address, and personal details (email,
  phone, street, postal code, name) in sample data left in add-ons. The
  screen works by how code behaves, not by file names, so it fits any
  store. A value masked in one file is masked in every file, public IP
  addresses are masked and the renamed admin folder is written as admin.
- Masked values are replaced by `****`, and `details/masked.md` lists
  each spot by file, line and kind, never the value, so the AI knows to
  ask you for it when rebuilt code needs it. This is a screen, not a
  guarantee. Look at the package before you share it.
- The working folder sits beside the web root when the server allows it.
  Otherwise it sits inside the assistant's folder under a random name,
  with a deny file.
- When you are done, click **Remove the assistant** (on every screen). The
  working folder belongs to the web server, so FTP often cannot delete it.
  The assistant removes it and itself. Anything left is your own upload,
  which you can delete by FTP.
- Nothing is sent anywhere except your own servers and the Zen Cart
  release download.
- A problem report is only ever sent by you, from your own browser. It
  holds the step that failed, the file type and size and the first 16
  bytes of the file. You see all of it first.

## What it does not do

- It does not upgrade your store, merge files or change the old store.
- It does not move your data. Customers, orders and products are moved
  with Zen Cart's own upgrade steps.
- It does not judge whether a feature is still needed. The prompt has the
  AI ask you.

## Compatibility

| Old store | Status |
| --------- | ------ |
| 1.5.0 to 2.2.x | Tested against official releases 1.5.1, 1.5.5f and 2.2.2, with no false findings on clean stores |
| Before 1.5.0 | Should work. The release zip has to be dropped on the page |

The helper is written for PHP 5.3 to 8.x. It has run on a real 1.5.5f
store over SFTP, and the assistant on a real 2.2.2 store with 53 plugins.

## Translations

All page text lives in `upgrade_assistant/lang/en.php`, and the package
text in `upgrade_assistant/lang/en/`. To translate, copy them, translate
the values and keep the keys. Contributed translations are welcome as pull
requests.

## Problems

Every screen that stops says what to do next. Formats the assistant does
not recognize offer a **Report this** button, which opens a prefilled
GitHub issue or copies the report so you can paste it where you ask for
help.

If something looks wrong, download the **diagnostic file** from the result
page or the report panel and add it to an issue. It is one short page of
counts, file types and masked name patterns (`*.php.bak-9-99-9999`). It has
no file names, paths, addresses, logins, table names or settings, so it is
safe to share. Open it first to see for yourself.

## Support

This tool is provided as is, on a best effort basis. There is no
guaranteed support or response time.

- Questions and general help:
  [Zen Cart forum support thread](https://www.zen-cart.com/threads/207546).
- Bug reports:
  [GitHub issues](https://github.com/CcMarc/UpgradeAssistant/issues).

## Disclaimer

This is an independent tool. It is not affiliated with or endorsed by the
Zen Cart team. Zen Cart® is a registered trademark of Zen Ventures, LLC.

Provided as is, without warranty of any kind, under the GPL (see the
license link below). The assistant only reads your old store, but an
upgrade built from its package is still yours to test. Upgrade on a
development or staging copy first. You are responsible for your own store,
its data and its backups.

## License

GNU General Public License v2.0, see [LICENSE.md](LICENSE.md) and
https://www.zen-cart.com/license/2_0.txt

The bundled Atkinson Hyperlegible Next font is under the SIL Open Font
License 1.1, see `upgrade_assistant/assets/fonts/OFL.txt`. SFTP uses
phpseclib and paragonie/constant_time_encoding, both under the MIT
license, see `upgrade_assistant/vendor/`.
