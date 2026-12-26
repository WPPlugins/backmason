=== Backmason ===
Contributors: hookmason
Tags: backup, migration, restore, clone, cloud backup
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up, restore and move your whole site in one file, with no artificial size limit. Also imports .wpress files.

== Description ==

* **One file**: database and wp-content, verified piece by piece (SHA-256), with optional encryption
  (XChaCha20-Poly1305, key derived with Argon2id).
* **Restore with one click**, everything or only the database, plugins, themes, media or other files. URLs, paths and
  table prefix are rewritten, including inside serialized data. Imports .wpress files too.
* **Restore test**: checks every file and loads the database into temporary tables, then removes them. Your site does
  not change.
* **Scheduled backups** (daily, weekly, monthly) with retention, notes and locking, email alerts and a log.
* **Off-site copies**: Google Drive, Amazon S3 and compatible storage, FTP, FTPS, SFTP, or email.
  With SFTP the server key is remembered and checked on every connection.
* Works in short steps, so it copes with hosting time limits and resumes after an interrupted request.

Scheduled tasks use WP-Cron: they start when the site receives visits.

Backmason works on single WordPress sites. It does not work on multisite networks.

== External services ==

Apart from Freemius (below), the plugin contacts no external service on its own. Only if you set up an off-site destination, your backup files are sent to
the server or mailbox you choose (your S3-compatible storage, your FTP/FTPS/SFTP server, or your email address), using the
credentials you enter. The provider's own terms and privacy policy apply. Credentials are stored in a protected file
in wp-content/backmason, never in the database.

**Freemius**: the plugin includes the Freemius SDK, used for an optional opt-in and for the upgrade to Backmason Pro, a separate paid version. After activation you are asked whether to share data: press "Skip" and the plugin works the same. If you press "Allow & Continue", Freemius receives your name and email address, your site address, title and language, the WordPress and PHP versions and, unless you switch that permission off, the list of your plugins and themes. The Upgrade item under Tools opens a pricing and checkout page served with Freemius: opening it contacts Freemius with your site address and the plugin version, and Freemius handles the purchase. The form shown when you deactivate the plugin is optional: if you fill it in, your answer goes to Freemius when you delete the plugin, together with your name, email and site address unless you tick "Anonymous feedback". Your backups and the content of your site are never sent. [Terms](https://freemius.com/terms/), [Privacy](https://freemius.com/privacy/).

**Google Drive** (only if you choose it): the plugin talks to oauth2.googleapis.com to connect your account with a code
you type on a Google page, and to www.googleapis.com to upload, list, download and delete the backup files it created.
It asks only for access to its own files. [Terms](https://policies.google.com/terms),
[Privacy](https://policies.google.com/privacy).

**Amazon S3** (only if you choose it and leave the endpoint empty): the plugin sends the backup files to Amazon S3 in the
bucket and region you enter, using your access keys. [Terms](https://aws.amazon.com/service-terms/),
[Privacy](https://aws.amazon.com/privacy/). With another S3-compatible provider, its own terms and privacy policy apply.

== Frequently Asked Questions ==

= Is there a size limit? =

There is no artificial one, for export or restore: files are read and written in pieces. Disk space and the limits of your hosting still apply.

= Can I move a site from All-in-One WP Migration? =

Yes: upload the .wpress file and import it. Backups encrypted with a password in All-in-One WP Migration work too: type the password when asked.

= What do I need for FTP, FTPS and SFTP copies? =

The server must be able to append to a file, as the common ones do: it is how large uploads resume.

Plain FTP sends your password and your files without encryption: use FTPS or SFTP when your host offers them. FTP uses the "ftp" extension of PHP (most hosting has it; if yours does not, the plugin says so and you can use SFTP instead).

FTPS is the explicit kind (the connection starts in the clear and switches to TLS, usually on port 21); the implicit kind on port 990 is not supported. It uses PHP's own stream wrapper (it needs the "allow_url_fopen" setting and OpenSSL) and checks the server certificate with the certificates bundled with WordPress; the folder starts at the root of the server. If your server has a self-signed certificate you can tick "Accept a self-signed or invalid certificate", which is less safe. The server must answer the SIZE command, which common servers do.

SFTP uses the bundled phpseclib library (MIT) with its paragonie/constant_time_encoding dependency (MIT), loaded only when you use SFTP. The server key is remembered and checked on every connection.

= What is in Backmason Pro? =

Site-to-site transfer, a warning about what you would lose before restoring an older backup, an automatic backup before
updates, anonymized copies, "what changed" between two backups, and import of UpdraftPlus and Duplicator backups. It is
a separate plugin package, offered from the Upgrade item under Tools: everything in this free version works
as it is.

= How do I connect Google Drive? =

In the Cloud tab choose Google Drive and press "Connect account". Backmason shows a code: type it on the Google page that opens and allow access. No API keys are needed. The plugin can only see the files it creates itself, in its own folder.

= Is a backup of a busy shop consistent? =

A backup is taken while the site keeps running, in short steps, so orders or comments saved during the backup may be only partly included. For a busy shop, run the backup when traffic is low.

A table that has no primary key (some plugins create them) is copied to a temporary table first, so its rows are read exactly as they were at one instant: your database needs temporary space as large as that table.

= Does a restore remove files that are not in the backup? =

No. A restore puts the files and tables of the backup in place but does not delete files that are only on the site. If a site was compromised, remove the extra files (or start from a clean WordPress) before restoring.

= Where are the backups? =

In wp-content/backmason/backup-<random>/ (not listable, protected for Apache and IIS). On Nginx deny access to
/wp-content/backmason/.

= Are backups removed when I delete the plugin? =

No. Saved cloud credentials and schedules are removed; the backup files stay until you delete them.

== Screenshots ==

1. Export the whole site (files and database) to a single file, optionally encrypted with a password.
2. Import a Backmason backup, or a file from All-in-One WP Migration, Duplicator or UpdraftPlus.
3. Your backups in one list: download, import, send to the cloud, add a note, lock or delete.
4. Scheduled backups with retention and email alerts.
5. Send backups to Google Drive with one click: connect your account, no API keys needed.

== Changelog ==

= 0.4.1 =
* Upgrade page under Tools: Backmason Pro is now available.

= 0.4.0 =
* Scheduled backups, retention, email alerts and log.
* Selective backup and restore, notes and locked backups, restore test, hosting check.
* Off-site copies: Google Drive, S3 compatible, FTP, FTPS, SFTP, email.

= 0.3.0 =
* The plugin is now called Backmason: remove the old one.

= 0.2.3 =
* Security audit fixes.

= 0.1.0 =
* First version.
