# WordPress backups

Nightly backups of WordPress sites over SFTP, without a plugin on the site.
Every backup is a full, encrypted snapshot on a Hetzner Storage Box (or any
SFTP server), and every backup is scanned for changed and suspicious files.

## How a backup runs

1. **Database.** OpenMSP uploads a small PHP script with a random name and a
   one-time token over SFTP, calls it over HTTPS, and receives a gzipped SQL
   dump as a stream. The script reads the database login from `wp-config.php`
   itself and deletes itself afterwards (and stops answering after two hours
   if that delete ever fails). With **SSH** as the method, `mysqldump` runs on
   the server instead; the database password travels over stdin.
2. **Hash list.** The same script (or `md5sum` over SSH) returns the md5 of
   every code file on the server. A file whose content changed while its size
   and date stayed the same is fetched again.
3. **Files.** `rclone sync` brings the local mirror up to date and downloads
   only files with a different size or modification time. The first run
   downloads everything.
4. **Snapshot.** `restic` stores the mirror, the dump, `RESTORE.txt` and a
   manifest as one snapshot in the site's own repository on the Storage Box.
   Each snapshot is a complete backup of that day; only new data blocks are
   uploaded, so six months of daily backups cost little more than the site
   itself.
5. **Retention.** Snapshots older than the site's retention (at least 183
   days) are forgotten and pruned. The newest snapshot always stays.
6. **Scan.** See below. New critical or high findings, and failed runs, are
   mailed to admins and managers.

During the file download the log shows rclone's progress every minute.

Everything runs on the `backups` queue with its own worker (`backup-worker`
in both compose files), one site at a time. `backups:dispatch` runs every
minute and queues each site at its own time (default 03:00, in
`APP_TIMEZONE`). A server that was down at that time catches up when it is
back. A site added during the day gets its first backup within a minute,
unless a backup already succeeded that day.

## Setup

**Catalog → Backup storage**

| Field | Hetzner Storage Box |
|-------|---------------------|
| Host | `u123456.your-storagebox.de` |
| Port | `23` (SSH; enable SSH support on the box or sub-account) |
| Username | the sub-account, e.g. `u123456-sub1` |
| Password | the sub-account password |
| Folder | `backups` (each site gets `backups/<site-slug>`) |

Then:

1. **Test connection.** Pins the box's host key and creates the folder.
2. **Generate SSH key**, then **Install key on Storage Box**. After that
   the password can be removed.
3. **Recovery password.** Shown on request; store it in your password
   manager. It is a second key on every repository: with it you can open
   any backup with plain restic, without OpenMSP.
4. Optional: a free **Wordfence Intelligence API key** (wordfence.com →
   Account → Integrations) for the vulnerability check.

Turn on the Storage Box's own snapshots in the Hetzner console as well. The
OpenMSP sub-account cannot delete those, so they protect the backups even if
the OpenMSP server itself is compromised.

**Backups → New** asks for the site address, the SFTP login and the
WordPress folder. **Test connection and find WordPress** pins the server's
host key, finds the folder, reads `wp-config.php` and checks that the
database can be reached.

### SFTP, FTPS or FTP

Choose the **Protocol** per site. SFTP is the default and the only one
that supports key login and the SSH database method. **FTPS** (explicit
TLS on port 21, implicit TLS on port 990) is for hosts without SFTP. Shared
servers often present a certificate for their own name; connect with that
name, or as a last resort turn off **Check the TLS certificate**. Plain
**FTP** sends the password and files unencrypted; use it only when nothing
else is offered. With FTP or FTPS the database always comes through the
temporary PHP script. rclone keeps to four connections, because FTP
servers limit connections per account.

### Logging in with a key (DirectAdmin and other panels)

Choose **Log in with → Private key** and click **Generate key pair**
(ed25519, or RSA 4096 for older panels). OpenMSP keeps the private key,
encrypted, and shows the public key. In DirectAdmin go to **Account Manager
→ SSH Keys → Paste key** and paste it; other panels have a similar page, or
add the line to `~/.ssh/authorized_keys`. Then **Test connection and find
WordPress** and save. The public key stays visible on the site page.

The same key is used for SFTP and, with the **SSH** database method, for
`mysqldump`. SSH needs shell access on the account (in DirectAdmin the
package or user must have SSH enabled); SFTP works with the key without it.
Each site gets its own key, so removing one site's key from a panel does
not affect any other site. You can also paste a key of your own instead.

The SSH method uses `mysqldump`/`mysql`, or `mariadb-dump`/`mariadb` on
servers that only have the MariaDB names.

## Exclusions

One pattern per line in rclone's glob syntax, relative to the WordPress
folder: `*` is anything but `/`, `**` is anything, a leading `/` anchors at
the top, a trailing `/` means the whole folder. The default list skips
caches, the archives of other backup plugins and logs.

## The scan

| Check | Source |
|-------|--------|
| WordPress core changed, missing or extra files | md5 sums from `api.wordpress.org/core/checksums` |
| Plugin files changed or added | `downloads.wordpress.org/plugin-checksums/<slug>/<version>.json` |
| Code changed since the previous backup | the manifest of the previous run (for code not verified above) |
| PHP in `wp-content/uploads`, known malware file names, hidden code files | built-in rules |
| Web shells, request data fed to `eval` or a shell, obfuscation, injected JS | built-in patterns (`App\Backups\Scan\Signatures`) |
| `.htaccess` / `.user.ini` that prepend PHP or run uploads as PHP | built-in rules; Wordfence, AIOS, MalCare and similar firewalls are allowed |
| Known vulnerabilities in core, plugins and themes | Wordfence Intelligence feed (API v3, free key) |

Files that match WordPress.org exactly are not pattern-scanned, and the
patterns ignore PHP comments. Premium plugins have no public checksums; for
them the change against the previous backup and the pattern rules apply.
Empty or comment-only `index.php` files in uploads (Astra, Elementor, MainWP,
WP-Optimize) are not reported.

A WordPress installed in a subfolder of the site (an old copy, a staging
site) is found and checked the same way: core checksums, plugins and
vulnerabilities.

Known vulnerabilities are grouped: one finding per plugin, theme or
WordPress install, with the version that fixes them all and every issue in
the details. The severity is the CVSS score when Wordfence gives one,
otherwise it follows from the title: what an attacker gets (code execution,
the database, an admin account, a script in a page) and who can do it
(anyone, any account, a writer, an editor or administrator). Issues that
affect every version and have no fix are listed as information and hidden
by default. The **Updates** column on the backup list counts the
components that need an update.

**Mark as OK** keeps a finding quiet in later scans as long as the file's
content or the version does not change. **OK for all sites** (admins and
managers) does the same on every site.

Vulnerability data provided by Wordfence Intelligence.

## Download and restore

**Download** on a backup builds a zip (files and database) or the database
dump alone in the background and sends a notification with a signed link
that works for 24 hours. Admins and managers only.

The zip contains `public_html/`, `database.sql.gz` and `RESTORE.txt` with
the steps to restore by hand (upload over SFTP, import with phpMyAdmin or
`wp db import`).

**Restore** (admins and managers, confirm by typing the site name):

1. A fresh backup is made first, so the restore can be undone.
2. The snapshot is unpacked locally.
3. Files are synced to the server. Files that are replaced, or that are not
   in the snapshot, are moved to `openmsp-quarantine/<date>` next to the web
   root instead of being deleted. Files with the same size and date but
   different content are uploaded again.
4. The database dump is loaded table by table.

## Opening a repository without OpenMSP

```sh
restic -r sftp:u123456-sub1@u123456.your-storagebox.de:backups/<site-slug> \
  -o sftp.args="-p 23" snapshots
restic -r … restore latest --target ./restore
```

Use the recovery password, or the site's own repository password (site page
→ **Repository password**).

## Security notes

- restic encrypts with AES-256 before anything leaves OpenMSP; the box only
  stores ciphertext. Repository passwords are stored encrypted with
  `APP_KEY`.
- SFTP and database passwords never appear on a command line: rclone gets
  them from environment variables, sshpass from `SSHPASS`, mysql from
  stdin.
- Host keys are pinned on first contact. A changed key stops the backup.
- The temporary script only answers POST requests with the token, answers
  404 to anything else, and is matched by the default exclusion
  `openmsp-*.php` so it never ends up in a backup.
- Backups contain `wp-config.php` and personal data. Downloads are limited
  to admins and managers, through signed links that expire.

## Commands

| Command | |
|---------|--|
| `backups:dispatch` | Queue due sites (every minute) |
| `backups:run <id\|slug>` | Back up one site now, in the foreground |
| `backups:wordfence-update` | Refresh the vulnerability feed (02:30) |
| `backups:prune-downloads` | Remove downloads older than 24 hours (hourly) |

## Disk space

The OpenMSP server keeps one mirror per site under
`storage/app/backups/sites/<id>`, about the size of the site, plus room for
downloads and a restore being unpacked. Size the `storage` volume for that.
