# Changelog — DB Search & Replace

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
