# Changelog — DB Search & Replace

## 0.9.0 — 2026-12-11

Fixes from the audit of December 2026.

Data
- Domain mode in one pass, only where the old host ends: `old.com` → `old.com.au` (or `example.com` → `example.com.local`) no longer gives `old.com.au.au`, and `old.com` no longer touches `old.com.au`, `old.community.org` or `brand.com` (for `brand.co`). Running it twice changes nothing more.
- Domain mode: « Include subdomains » (`--subdomains`); the bare domain of a WordPress multisite (`wp_blogs.domain`, `wp_site.domain`) follows; a path typed in a domain, or a new domain typed with `www.` without « Always www. », is refused with what to do instead.
- A search never matches inside a JSON escape (`/blog` in `\/blog`, `2019` in `\u2019`, `news` in `\news`), in JSON and in text.
- A replacement holding a quote, a backslash or a line break is now applied to JSON documents, escaped as the document escapes.
- WordPress block attributes (`\u002d\u002d`, `\u0026`…) are searched: punycode domains and Text searches holding `& < > -- "`.
- A rewrite that would merge two keys of one object or array is not made: the value is left and listed (« key-collision »). With « Rewrite keys too », a property's `\0Class\0` prefix is never rewritten, and an empty property name is refused.
- JSON PHP refuses for another reason than its syntax (too deep, a lone surrogate) is left and listed, never rewritten as text; a byte order mark is kept; a key starting with `\u0000` is read; a JSON string holding a serialized value (`json_encode(serialize(…))`) keeps right lengths; non-UTF-8 bytes in JSON no longer let a number be changed.
- latin1 columns that an application filled through a UTF-8 connection: their serialized values are rewritten as the application reads them, instead of being listed as unreadable.
- The connection's character set is checked: `SET NAMES utf8mb4` for PDO too, and a session that stays in another set is refused (no emoji turned into `?`).
- A table with neither a primary key nor a NOT NULL unique key is now rewritten value by value: every row holding exactly a value takes the same new one (`UPDATE … WHERE` the column is that value, byte for byte), duplicate rows included, a row changed meanwhile left alone. Only with a replacement that holds its search, or regular expressions, is such a table left, its rows counted (now with regular expressions too).

Page and security
- The page reaches only a database server on its own machine unless `SRDB_ALLOWED_HOSTS` (top of `index.php`, or of the single file) names others; `*` is refused on a PHP whose MySQL client has known flaws.
- `LOAD DATA LOCAL INFILE` switched off on every mysqli connection; a server's answer awaited 90 s at most on the page (3600 s on the command line); `p:` persistent hosts refused; credentials' lengths capped; an open transaction rolled back on close.
- Regular expressions compiled only after a successful connection; at most 100 pairs, 64 KB per text, 2 KB per pattern. The page shows PHP's major.minor version only.
- TLS: « Encrypt the connection (TLS) » and an optional CA file on the page, `--tls` and `--tls-ca` on the command line; a server that requires TLS says so.
- The web cursor carries key values in base64: a binary key (a UUID in `BINARY(16)`) no longer skips or repeats rows; a key that does not move on stops the run.
- The end of a real run no longer opens a window: a banner gives the counts and a « Delete this tool » button, and the browser asks before you leave the page while the tool is still there.
- A web run stays on the connection it started on; an interrupted real run is kept in the browser (no password) through a reload or a closed tab, with « Resume », « Dry run from here » and « Forget this run ».
- Behind a CDN or optimizer that rewrites scripts, the page says that its script did not start (`no-transform`, `data-cfasync`).
- « Delete this tool » also removes the other copies of the tool beside it (the folder and the single file, `dist/`), and names a development copy to delete by hand.
- Hosts that disable `set_time_limit()`, `ignore_user_abort()` or `ini_set()`: the page and the command line still work on PHP 8.

Release
- The single file, built and ready to upload, is kept in the repository: `build/db-search-replace.php` (and in source archives). `php build/build.php` writes it there.

Tests
- `tests/e2e.php`: the engine end to end over `tests/fake_connector.php`, without MySQL; regression tests for each fix in `tests/unit.php` and `tests/e2e.php`.

## 0.8.0 — 2026-12-07

The first public version, built from the search-and-replace engine of Astral360's WHM Toolbox.

- Web page (`index.php`, CSS and JS inside) and command line (`sr-cli.php`); a single-file build (`build/build.php`).
- mysqli or pdo_mysql, chosen automatically; PHP 7.4 to 8.5.
- Serialized values read and written as text: objects rewritten without ever being instantiated; keys kept (and reported) unless asked.
- JSON rewritten byte for byte; nested values followed.
- Dry run; Domain mode (six URL forms, force HTTPS, www); regular expressions.
- Tables paged by primary key, or by a NOT NULL unique key; an exact SQL filter reads only the rows holding a search.
- Too-long values refused and reported (already in the dry run), never cut short; strict SQL mode for the session.
- AJAX slices of a few seconds with Stop and Resume; « Delete this tool ».
