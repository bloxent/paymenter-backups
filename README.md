# Backups for Paymenter

The whole shop in one encrypted file, and a way back that was really tried. By Bloxent, part of Zrzur.

<!-- cover -->
![Backups for Paymenter: the whole shop in one file that can be read](art/cover.png)
<!-- /cover -->

- **Everything in one file.** The database as it is at one moment, uploads, bills, keys, settings, and your extensions and themes. No other program is needed.
- **Encrypted before it touches the disk.** Only your key opens it. No thief can, no storage can, and we cannot either.
- **Read back after every backup.** Each file is opened to its end and every row is counted. A backup that cannot be read is not one.
- **Sent away.** To S3 storage, WebDAV such as Nextcloud, or a server of your own over SFTP. As many places as you like, and a silent one is asked again every hour.
- **Back with one command.** Your shop changes in one step at the very end. If something breaks before that, it is as it was.
- **Old ones go by themselves.** You choose how many of the newest stay, and of how many months the last one.
- **You hear it** when one does not work.

<!-- pictures -->
## In pictures

### The whole shop in one file

Database and files, encrypted. Every backup is read to its end before it counts as good.

![The list of backups with size, rows and files](art/page.webp)

### Keep a copy somewhere else

Another folder, a server by SFTP, or any storage that speaks S3.

![The dialog for a new place](art/places.webp)

<!-- /pictures -->

## Put it in

<!-- way -->
The short way is one press on our page [Bloxent](https://github.com/bloxent/paymenter-bloxent), or `blx shop install backups` on the command line. By hand:
<!-- /way -->

1. Unpack the file into `extensions/Others/BloxentBackups`, and turn on **BloxentBackups** in the admin menu under *Extensions*.
2. Open *Backups*, press **Write down the key** and keep it outside of this machine. Without it nobody can open the backups if the machine is gone.
3. Press **Make one now**. From then on it happens every day at 4, or as you set it.
4. Add a place somewhere else under *Places*, and press *Try it*.

It needs the cron job of Paymenter, which every shop has anyway, and MariaDB or MySQL. Tried with Paymenter 1.6.3 and MariaDB 11.4.

## The way back

In the folder of Paymenter, as the user of the web server:

```
php artisan bloxent:restore /path/to/shop-2026-12-31-040000-abcde.bxb
```

It reads the file to its end, saves the present state, puts the files back, and reads the database into new tables beside those in use. Then both change places in one step.

- `--code` also brings back extensions and themes.
- `--only-files` and `--only-database` do half of it.
- On a new machine: put in Paymenter and this extension, copy the file there, run the command with `--code`, and type the key you wrote down. `APP_KEY` in `.env` becomes the one of your old shop, everything else in `.env` stays as the new machine needs it.

Everything that happened after the backup is lost with it. Compare orders and payments of that time with your payment service.

## Without Paymenter

`tools/open.php` opens a file with nothing but PHP, and makes a normal `tar.gz` with the database as SQL inside:

```
php open.php shop.bxb shop.tar.gz
```

## Good to know

- Sessions, the cache and waiting jobs are not saved: people sign in again.
- An upload to S3 takes at most 5 GB in one piece. Use WebDAV or SFTP above that.
- Turning the extension off keeps everything. Taking it out deletes the key from the shop, so write it down before.
- Customers who were deleted are still in older backups until those go. After a way back, delete them again.

## Test it

`tests/run.sh <container>` runs all checks in a local Paymenter. It makes four tables of its own, takes them away again, and undoes the rest. Never on a shop with customers.
