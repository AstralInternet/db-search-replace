# DB Search & Replace

Search and replace in a MySQL or MariaDB database — **serialized PHP and JSON values included** — from a small web page or the command line. Built by [Astral360](https://astral360.com/) as a safer alternative to the old `Search-Replace-DB` script: move a WordPress (or any PHP) site to a new domain, switch it to HTTPS, or rewrite any text without breaking the data that holds it.

**[Documentation](https://docs.astral360.com/db-sr/en/)** · **[Official site](https://astral360.com/db-search-replace/)** · [Releases](https://github.com/AstralInternet/db-search-replace/releases)

> **Delete it from the server when you are done.** Anyone who finds the page can try database passwords through it. The page has a **Delete this tool** button (also in the result of each real run), and the browser asks before you leave the page while the tool is still there.

## What it does

- **Serialized PHP, rewritten safely.** A serialized value is read as text, token by token, and written again with each string's length counted afresh. It is never given to `unserialize()` to be rewritten: **objects are rewritten too, but their class is never loaded and none of their code ever runs** (no `__wakeup`, no `__destruct`, no autoloader). Floats, references and enums are kept byte for byte.
- **JSON, byte for byte.** A JSON document — or a lone JSON string, such as `json_encode(serialize(…))` — is rewritten as text whenever that is safe (every other byte stays: `{}`, big integers, spacing, escapes), and through decoding only when PHP writes it back identically. A search is found in its escaped forms too (`https:\/\/old.com`, `caf\u00e9`, and the `\u002d\u002d` of WordPress block attributes), never inside an escape (`/blog` never matches the `/blog` of `\/blog`), and the replacement is written in the document's own escaping.
- **Nested values.** Serialized inside JSON, JSON inside serialized, serialized inside serialized: each level is rewritten the same way.
- **Never breaks what it cannot rewrite.** A value that cannot be rewritten safely — a serialized value that does not read, a JSON document PHP cannot write back identically, a rewrite that would merge two keys of one object — is **left as it is and listed**, never rewritten as plain text.
- **Dry run first.** A dry run reads everything and shows what would change (before and after, side by side), and writes nothing. The command line is a dry run unless `--run` is given.
- **Domain mode.** Type the old and new domain; the six forms a URL takes in a database (`https://www.`, `http://www.`, `//www.`, `https://`, `http://`, `//`) are replaced in one pass, **only where the old host ends** (`old.com` never touches `old.com.au` or `old.community.org`, and `old.com` → `old.com.au` gives `old.com.au` once, even run twice), with options to force HTTPS, to add or remove `www.`, and to include subdomains (`https://shop.old.com` → `https://shop.new.com`). On a WordPress multisite, the bare domain in `wp_blogs.domain` and `wp_site.domain` follows too.
- **Regular expressions** (PCRE, with `$1` in replacements), applied to decoded strings only.
- **Any table, any size.** Tables are read in pages by their primary key — or, when a table has none, by a `NOT NULL` unique key; a table with neither is rewritten value by value — so memory stays flat on millions of rows. Only the rows holding a search are read (an exact SQL filter), and only the columns that changed are written.
- **No silent truncation.** A new value too long for its column is refused and listed — already in the dry run — instead of being cut short by MySQL (the session runs in strict mode). The row's other columns still go.
- **Other character sets.** A `latin1` (or other non-UTF-8) column is read and written as its own bytes, so serialized lengths stay right; it takes the plain ASCII searches. A `latin1` value whose lengths an application counted in UTF-8 (written through a UTF-8 connection) is read as that application reads it. The connection is checked to be `utf8mb4`, so no emoji ever becomes `?`.
- **No time limit problem.** The page works in slices of a few seconds over AJAX, so `max_execution_time` never stops a run; **Stop** and **Resume** work at any time, and an interrupted real run survives a reload or a closed tab (kept in the browser, without the password): reconnect, then **Resume** it or first **Dry run from here**.
- **mysqli or PDO**, whichever this PHP has (mysqli first). **PHP 7.4 to 8.5.** No extension beyond one of the two, no Composer, no JavaScript library.

## Install and use (web)

1. Take the single file [`build/db-search-replace.php`](build/db-search-replace.php) — the whole tool in one file, ready to upload — or the folder (`index.php`, `sr-cli.php`, `lib/`). Both are in the latest release too. Upload one form only.
2. Upload it **into a folder of its own** on the site, with a name nobody will guess: `public_html/srdb-7f3k2/`. Never upload `index.php` straight into the site's root: it would replace the site's own.
3. Open that folder in a browser, enter the database's credentials (they are sent with each request and never stored on the server), pick what to replace and which tables. The page reaches only a database on the same machine (`localhost`, `127.0.0.1`, `::1`, a local socket); for another host, name it in `SRDB_ALLOWED_HOSTS` at the top of `index.php` (or of the single file), or use the command line. Tick **Encrypt the connection (TLS)** for a server that requires it.
4. **Back the database up** (phpMyAdmin › Export, or `mysqldump`). This tool makes no backup.
5. Click **Dry run**, check the changes, then **Run for real…**.
6. Click **Delete this tool**: it removes this copy and any other copy of the tool beside it (the folder and the single file). If PHP cannot delete the files (they belong to another user), delete them by FTP or the File Manager.

The page, step by step and with screenshots: [Using the page](https://docs.astral360.com/db-sr/en/web-interface/).

## Command line

```
php sr-cli.php --help
```

```
# Domain mode, dry run (nothing is written)
SRDB_PASS='…' php sr-cli.php --name=wp_db --user=wp_user --domain-from=old.com --domain-to=new.com

# The same, written
SRDB_PASS='…' php sr-cli.php --name=wp_db --user=wp_user --domain-from=old.com --domain-to=new.com --run

# Text pairs, applied in their order; only some tables, one column skipped
php sr-cli.php -n wp_db -u wp_user -s 'http://cdn.old.com' -r 'https://cdn.new.com' -s 'Old Name' -r 'New Name' \
    --tables='wp_*' --exclude-columns=wp_posts.guid --run

# A regular expression
php sr-cli.php -n wp_db -u wp_user --regex -s '#https?://(www\.)?old\.com#' -r 'https://new.com'
```

- The password: the `SRDB_PASS` environment variable, or asked on the terminal. `--pass` works too, but other users of the server can see it in the process list.
- `--tls` encrypts the connection, `--tls-ca=PATH` also verifies the server's certificate; `--subdomains` takes the old domain's subdomains along in the Domain mode.
- `--json` prints the report as JSON; `--list-tables` lists the tables and their text columns.
- The single file is the command line too: `php db-search-replace.php --help`.
- The short options of `srdb.cli.php` (`-h -n -u -p -s -r -t -i -x -z`) are understood, but **this tool writes only with `--run`**.
- Exit codes: `0` done, `1` bad arguments, `2` cannot connect, `3` rows refused by MySQL (or that would be, in a dry run), `4` the run was stopped by an error.

Every option, with examples and the JSON output: [Command line](https://docs.astral360.com/db-sr/en/command-line/).

## What is left as it was, and why

The report lists every value that holds a search but was not changed (details in [How it works](https://docs.astral360.com/db-sr/en/how-it-works/)):

| Listed as | Meaning |
|---|---|
| serialized value that does not read back | it is cut short, or its lengths were counted in a character set it is not read in |
| JSON document this PHP cannot rewrite safely | rewriting it would change more than the search, or it is nested deeper than PHP reads |
| rewriting the keys would make two keys the same | an entry would be lost (`http://` and `https://` keys of one URL, with Force HTTPS) |
| a key of a serialized array holds the search | keys are kept by default, as a program looks them up; tick **Rewrite keys too** (`--keys`) to change them |
| neither a primary key nor a NOT NULL unique key | such a table is rewritten value by value (every row holding the same value takes the same new one); only when a replacement holds its search, or with regular expressions, is it left and its rows counted |
| too long for the column | the new value does not fit; it is refused, never cut short |

## Security

- Delete the tool after use (button, or by hand). It has no password of its own: the database's credentials are its only lock, and the page can be used to try them.
- The page reaches only a database server on its own machine unless `SRDB_ALLOWED_HOSTS` names others: whoever finds it cannot use it to reach other machines. `*` allows any host, but not on a PHP older than 8.1.31, 8.2.26 or 8.3.14, whose MySQL client has known flaws (CVE-2022-31626, CVE-2024-8929). The command line has no such limit.
- `LOAD DATA LOCAL INFILE` is switched off on every connection, a persistent connection (`p:host`) is refused, a server's answer is awaited 90 seconds at most on the page, and regular expressions are compiled only once a connection succeeded (100 pairs at most, 2 KB per pattern).
- Every AJAX call must carry an `X-SRDB` header, which another site's page cannot send; the page sends a strict Content-Security-Policy, `X-Frame-Options: DENY` and `noindex`.
- Nothing is written on the server: no session, no log, no temporary file. The credentials come with each request.
- Serialized objects are never instantiated (see above). `lib/` refuses direct web access (`.htaccess`, and each class file exits when loaded alone).
- Prefer HTTPS: on plain HTTP the page warns that the password travels in clear text. Between PHP and a database on another machine, tick **Encrypt the connection (TLS)** (`--tls`).
- Behind a CDN or an optimizer that rewrites scripts (Cloudflare Rocket Loader, PageSpeed), the page says that its script did not start: turn that off for its folder, or use the command line.

## Development

```
index.php                     the page (CSS and JS inside) and its AJAX endpoint
sr-cli.php                    the command line
lib/
  connector.interface.php     what the engine needs from a connection
  mysqli_connector.class.php  …through mysqli
  pdo_connector.class.php     …through pdo_mysql
  database.class.php          connecting, and what a database holds (tables, keys, columns)
  pairs.class.php             the search and replace pairs, literal or regular expressions
  domain_variants.class.php   the Domain mode
  value_replacer.class.php    one value: picks its shape (serialized, JSON, text)
  serialized_value.class.php  the serialized format, read and written without unserialize()
  json_value.class.php        JSON, byte for byte
  search_replace.class.php    the run: tables, pages, slices, the cursor
  report.class.php            what a run found and did
  preview.class.php           the before/after snippets
  web_app.class.php           the page's headers and AJAX answers
  cli.class.php               the command line
build/build.php               builds build/db-search-replace.php, the single file
build/db-search-replace.php   the single file, kept built and ready to upload
tests/unit.php                the tests that need no database
tests/e2e.php                 the engine end to end, over tests/fake_connector.php (no MySQL)
tests/integrity.php           a database's health before and after a run
```

```
php tests/unit.php                        # every supported PHP version: 7.4, 8.3, 8.4, 8.5
php tests/e2e.php                         # the same
php build/build.php                       # build/db-search-replace.php: after any change to lib/ or index.php, commit it too
SRDB_PASS=… php tests/integrity.php HOST PORT USER DATABASE   # before and after a real run: must not change
```

The code is written for PHP 7.4 (no `match`, no union types, no constructor promotion, no `str_contains()`), runs without warnings up to PHP 8.5, and needs no `mbstring`.

## License

MIT — © 2026 Astral Internet inc. (Astral360). See [LICENSE](LICENSE).
