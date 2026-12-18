<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 * https://github.com/AstralInternet/db-search-replace
 *
 * Search and replace in a MySQL / MariaDB database, serialized PHP and JSON
 * values included: the page. Upload the folder into a folder of its own on
 * the site (public_html/srdb-something/), open it in a browser, and DELETE IT
 * when you are done: anyone who finds it can try database passwords through
 * it. The « Delete this tool » button does that.
 *
 * Run from the command line, this file is the command line (sr-cli.php).
 */

use Astral360\SearchReplace\Cli;
use Astral360\SearchReplace\WebApp;

/*
 * The database servers this page may reach besides this machine's own
 * (localhost, 127.0.0.1, ::1, a local socket). Whoever finds the page can use
 * it, so it reaches no other machine unless named here, separated by commas:
 *     \define('SRDB_ALLOWED_HOSTS', 'db.example.com, 10.0.0.12');
 * « * » allows any host (refused on a PHP whose MySQL client has known
 * flaws). The command line (sr-cli.php) has no such limit.
 */
\defined('SRDB_ALLOWED_HOSTS') || \define('SRDB_ALLOWED_HOSTS', '');

if (!\defined('ASTRAL360_SRDB_BUNDLE')) {
    require __DIR__ . '/lib/autoload.php';
}

if (\PHP_SAPI === 'cli') {
    exit(Cli::main(isset($argv) && \is_array($argv) ? $argv : []));
}

$srdbApp = new WebApp(__FILE__, \defined('ASTRAL360_SRDB_BUNDLE'));
if (WebApp::isAjax()) {
    $srdbApp->handleAjax();
    exit;
}
$srdbNonce = \htmlspecialchars($srdbApp->pageHeaders(), \ENT_QUOTES, 'UTF-8');
$srdbEnv   = $srdbApp->environment();
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>DB Search &amp; Replace</title>
<style nonce="<?php echo $srdbNonce; ?>">
:root {
  --bg: #f4f6fa; --card: #ffffff; --text: #1d2433; --muted: #5d6779; --line: #dfe3ea; --soft: #f0f2f6;
  --accent: #2459d6; --accent-ink: #ffffff; --accent-soft: #e8eefc;
  --danger: #c62828; --danger-soft: #fdecec; --warn: #a15c00; --warn-soft: #fff5e1; --warn-line: #f0c36d;
  --ok: #1d7a3a; --ok-soft: #e7f6ec; --del: #fbd5d5; --ins: #cdeccf;
  --radius: 10px; --mono: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace;
}
@media (prefers-color-scheme: dark) {
  :root {
    --bg: #11151d; --card: #191f2a; --text: #e6e9ef; --muted: #9aa4b5; --line: #2b3342; --soft: #212836;
    --accent: #6b93f5; --accent-ink: #0d1220; --accent-soft: #1f2a44;
    --danger: #f07070; --danger-soft: #3a1f22; --warn: #f2b45a; --warn-soft: #33281a; --warn-line: #6e5426;
    --ok: #63c987; --ok-soft: #1b3324; --del: #5a2a2d; --ins: #1f4a2c;
  }
}
* { box-sizing: border-box; }
html { -webkit-text-size-adjust: 100%; }
body { margin: 0; background: var(--bg); color: var(--text); font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
[hidden] { display: none !important; }
a { color: var(--accent); }
header.top { position: sticky; top: 0; z-index: 5; display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 12px 24px; background: var(--card); border-bottom: 1px solid var(--line); }
.brand { display: flex; align-items: center; gap: 12px; }
.logo { display: grid; place-items: center; width: 38px; height: 38px; border-radius: 9px; background: var(--accent); color: var(--accent-ink); font-weight: 700; font-size: 18px; }
.brand h1 { margin: 0; font-size: 18px; line-height: 1.2; }
.brand .sub { color: var(--muted); font-size: 12.5px; }
main { max-width: 1040px; margin: 0 auto; padding: 20px 16px 40px; }
.banner { margin: 0 auto 16px; max-width: 1040px; padding: 10px 14px; border-radius: var(--radius); border: 1px solid var(--warn-line); background: var(--warn-soft); color: var(--text); }
.banner.ok { border-color: var(--ok); background: var(--ok-soft); }
.banner.error { border-color: var(--danger); background: var(--danger-soft); }
.banners { padding: 16px 16px 0; }
.card { background: var(--card); border: 1px solid var(--line); border-radius: var(--radius); padding: 18px 20px; margin-bottom: 16px; }
.card h2 { display: flex; align-items: center; gap: 10px; margin: 0 0 14px; font-size: 16.5px; }
.num { display: inline-grid; place-items: center; width: 24px; height: 24px; border-radius: 50%; background: var(--accent-soft); color: var(--accent); font-size: 13px; font-weight: 700; }
fieldset { border: 0; padding: 0; margin: 0; min-width: 0; }
.grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px 14px; }
.field { display: flex; flex-direction: column; gap: 4px; }
.field > span { font-size: 12.5px; font-weight: 600; color: var(--muted); }
input[type=text], input[type=password], input[type=number], input[type=search], select {
  width: 100%; padding: 8px 10px; border: 1px solid var(--line); border-radius: 7px; background: var(--card); color: var(--text); font: inherit;
}
input:focus, select:focus, button:focus-visible, summary:focus-visible { outline: 2px solid var(--accent); outline-offset: 1px; }
input:disabled, select:disabled { opacity: .6; }
.row { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-top: 14px; }
.btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 7px; border: 1px solid var(--line); background: var(--soft); color: var(--text); font: inherit; font-weight: 600; cursor: pointer; }
.btn:hover:not(:disabled) { filter: brightness(.97); }
.btn:disabled { opacity: .55; cursor: not-allowed; }
.btn.primary { background: var(--accent); border-color: var(--accent); color: var(--accent-ink); }
.btn.danger { background: var(--danger); border-color: var(--danger); color: #fff; }
.btn.ghost-danger { background: transparent; border-color: var(--danger); color: var(--danger); }
.btn.small { padding: 4px 10px; font-size: 13px; }
.btn.link { background: none; border: 0; padding: 4px 0; color: var(--accent); }
.icon { width: 34px; height: 34px; flex: none; border: 1px solid var(--line); border-radius: 7px; background: var(--card); color: var(--muted); font-size: 18px; cursor: pointer; }
.status { font-size: 14px; color: var(--muted); }
.status.ok { color: var(--ok); } .status.error { color: var(--danger); } .status.warn { color: var(--warn); }
.muted { color: var(--muted); }
small, .hint { color: var(--muted); font-size: 12.5px; }
.tabs { display: inline-flex; gap: 4px; padding: 4px; background: var(--soft); border-radius: 9px; margin-bottom: 14px; }
.tab { border: 0; background: none; padding: 6px 16px; border-radius: 6px; font: inherit; font-weight: 600; color: var(--muted); cursor: pointer; }
.tab.active { background: var(--card); color: var(--text); box-shadow: 0 1px 2px rgba(0,0,0,.12); }
.pair { display: grid; grid-template-columns: 1fr auto 1fr auto; align-items: center; gap: 8px; margin-bottom: 8px; }
.pair input { font-family: var(--mono); font-size: 13.5px; }
.arrow { color: var(--muted); }
.check { display: flex; align-items: flex-start; gap: 8px; margin-top: 10px; cursor: pointer; }
.check input { margin-top: 4px; }
.radios { display: flex; flex-wrap: wrap; gap: 6px 18px; margin-top: 10px; }
.radios label { display: flex; align-items: center; gap: 6px; cursor: pointer; }
.variants { margin-top: 12px; padding: 10px 12px; background: var(--soft); border-radius: 8px; font-family: var(--mono); font-size: 13px; }
.variants ol { margin: 0; padding-left: 22px; }
.variants .error { font-family: inherit; color: var(--danger); }
.toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 10px; }
.toolbar input[type=search] { max-width: 260px; }
.table-list { max-height: 380px; overflow: auto; border: 1px solid var(--line); border-radius: 8px; }
.trow { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 4px 10px; padding: 7px 12px; border-bottom: 1px solid var(--line); cursor: pointer; }
.trow:last-child { border-bottom: 0; }
.trow:hover { background: var(--soft); }
.trow.disabled { cursor: default; color: var(--muted); }
.tname { font-family: var(--mono); font-size: 13.5px; overflow-wrap: anywhere; }
.tmeta { color: var(--muted); font-size: 12.5px; text-align: right; white-space: nowrap; }
.badges { grid-column: 2 / 4; display: flex; flex-wrap: wrap; gap: 6px; }
.badges:empty { display: none; }
.badge { display: inline-block; padding: 1px 8px; border-radius: 99px; background: var(--soft); color: var(--muted); font-size: 12px; }
.badge.warn { background: var(--warn-soft); color: var(--warn); }
details.advanced { margin-top: 12px; }
details.advanced summary { cursor: pointer; font-weight: 600; color: var(--muted); }
details.advanced .grid { margin-top: 10px; }
.actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
.bar { height: 10px; border-radius: 99px; background: var(--soft); overflow: hidden; margin-top: 16px; }
.fill { height: 100%; width: 0; background: var(--accent); transition: width .3s; }
.fill.indeterminate { width: 30% !important; animation: slide 1.2s ease-in-out infinite; }
@keyframes slide { 0% { margin-left: -30%; } 100% { margin-left: 100%; } }
.progress-line { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-top: 8px; font-size: 14px; }
.pill { display: inline-block; padding: 2px 10px; border-radius: 99px; font-size: 12.5px; font-weight: 600; background: var(--accent-soft); color: var(--accent); }
.pill.real { background: var(--danger-soft); color: var(--danger); }
.summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 14px; }
.stat { padding: 10px 12px; background: var(--soft); border-radius: 8px; }
.stat b { display: block; font-size: 22px; line-height: 1.2; }
.stat span { color: var(--muted); font-size: 12.5px; }
.table-wrap { overflow-x: auto; }
table.results { width: 100%; border-collapse: collapse; font-size: 14px; }
table.results th, table.results td { padding: 7px 10px; border-bottom: 1px solid var(--line); text-align: right; vertical-align: top; }
table.results th:first-child, table.results td:first-child { text-align: left; font-family: var(--mono); font-size: 13px; overflow-wrap: anywhere; }
table.results th { color: var(--muted); font-size: 12.5px; font-weight: 600; }
table.results td.skip { text-align: left; color: var(--muted); }
table.results tr.samples-row td { background: var(--soft); text-align: left; }
.sample { margin: 6px 0 12px; }
.sample-head { font-size: 12.5px; color: var(--muted); margin-bottom: 3px; }
.sample-head code { font-family: var(--mono); color: var(--text); }
pre.snip { margin: 0 0 3px; padding: 6px 8px; border-radius: 6px; background: var(--card); border: 1px solid var(--line); font: 12.5px/1.45 var(--mono); white-space: pre-wrap; word-break: break-all; }
pre.snip::before { display: inline-block; width: 1.4em; color: var(--muted); }
pre.snip.before::before { content: "−"; } pre.snip.after::before { content: "+"; }
mark.del { background: var(--del); color: inherit; border-radius: 3px; }
mark.ins { background: var(--ins); color: inherit; border-radius: 3px; }
.lists h3 { font-size: 14.5px; margin: 18px 0 6px; }
.lists ul { margin: 0; padding-left: 20px; font-size: 13.5px; }
.lists li { margin: 2px 0; }
.lists code { font-family: var(--mono); font-size: 12.5px; }
footer { max-width: 1040px; margin: 0 auto; padding: 0 16px 30px; color: var(--muted); font-size: 12.5px; text-align: center; }
dialog { width: min(560px, calc(100vw - 32px)); border: 1px solid var(--line); border-radius: 12px; padding: 20px 22px; background: var(--card); color: var(--text); }
dialog::backdrop { background: rgba(10, 14, 22, .55); }
dialog h3 { margin: 0 0 10px; font-size: 17px; }
dialog p { margin: 8px 0; }
dialog ul { margin: 6px 0; padding-left: 20px; }
.dlg-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 18px; }
#toast { position: fixed; left: 50%; bottom: 20px; transform: translateX(-50%); max-width: calc(100vw - 32px); padding: 10px 16px; border-radius: 8px; background: var(--text); color: var(--card); font-size: 14px; box-shadow: 0 6px 24px rgba(0,0,0,.2); z-index: 20; }
#toast.error { background: var(--danger); color: #fff; }
@media (max-width: 640px) {
  header.top { padding: 10px 14px; }
  .brand .sub { display: none; }
  .pair { grid-template-columns: 1fr auto; }
  .pair .arrow { display: none; }
  .pair .replace { grid-column: 1; }
  .pair .icon { grid-row: 1 / 3; grid-column: 2; }
}
</style>
</head>
<body>
<header class="top">
  <div class="brand">
    <div class="logo" aria-hidden="true">⇄</div>
    <div>
      <h1>DB Search &amp; Replace</h1>
      <span class="sub" id="sub"></span>
    </div>
  </div>
  <button type="button" class="btn ghost-danger" id="delete-tool">Delete this tool</button>
</header>

<div class="banners">
  <div class="banner error" id="banner-noscript"><strong>This page's script did not start.</strong> A CDN or an optimizer (Cloudflare Rocket Loader, PageSpeed…) may be rewriting it, or the site's own security policy blocks it: turn that off for this folder, or use the command line. Until the script starts, « Delete this tool » does not work either: delete this folder by FTP or the File Manager.</div>
  <div class="banner" id="banner-security"><strong>Delete this tool from the server as soon as you are done.</strong> Anyone who finds this page can try database passwords through it. The « Delete this tool » button removes its files.</div>
  <div class="banner" id="banner-http" hidden>This page is not served over HTTPS: the database password travels in clear text.</div>
  <div class="banner ok" id="banner-deleted" hidden></div>
</div>

<main>
  <section class="card" aria-labelledby="h-db">
    <h2 id="h-db"><span class="num">1</span> Database</h2>
    <form id="db-form" autocomplete="off" novalidate>
      <fieldset id="fs-db">
        <div class="grid">
          <label class="field"><span>Host</span><input type="text" id="db-host" value="localhost" spellcheck="false" autocapitalize="off"></label>
          <label class="field"><span>Port <small>(optional)</small></span><input type="number" id="db-port" min="1" max="65535" placeholder="3306"></label>
          <label class="field"><span>Database name</span><input type="text" id="db-name" spellcheck="false" autocapitalize="off" placeholder="blank: list them"></label>
          <label class="field"><span>User</span><input type="text" id="db-user" spellcheck="false" autocapitalize="off" autocomplete="off"></label>
          <label class="field"><span>Password</span><input type="password" id="db-pass" autocomplete="new-password"></label>
          <label class="field"><span>Driver</span><select id="db-driver"><option value="auto">Automatic</option><option value="mysqli">mysqli</option><option value="pdo">PDO</option></select></label>
        </div>
        <label class="check"><input type="checkbox" id="db-tls"><span>Encrypt the connection (TLS) <small>— some managed servers require it (Azure, PlanetScale)</small></span></label>
        <label class="field" id="db-tlsca-field" hidden><span>CA certificate <small>(optional: a .pem file on this server, to verify the database server)</small></span><input type="text" id="db-tlsca" spellcheck="false" autocapitalize="off" placeholder="/etc/ssl/certs/ca-certificates.crt"></label>
        <div class="row">
          <button type="submit" class="btn primary" id="btn-connect">Connect</button>
          <span class="status" id="db-status" role="status"></span>
        </div>
        <div class="row" id="db-pick" hidden>
          <label class="field"><span>Databases this user can see</span><select id="db-list"></select></label>
          <button type="button" class="btn" id="btn-pick">Use this database</button>
        </div>
      </fieldset>
    </form>
  </section>

  <section class="card" aria-labelledby="h-what">
    <h2 id="h-what"><span class="num">2</span> Search and replace</h2>
    <fieldset id="fs-what">
      <div class="tabs" role="tablist">
        <button type="button" class="tab active" role="tab" data-mode="text" aria-selected="true">Text</button>
        <button type="button" class="tab" role="tab" data-mode="domain" aria-selected="false">Domain</button>
      </div>
      <div id="mode-text">
        <div id="pairs"></div>
        <button type="button" class="btn link" id="add-pair">+ Add a pair</button>
        <span class="hint">Pairs apply in their order: put a longer search before a shorter one it contains.</span>
        <label class="check"><input type="checkbox" id="regex"><span>Regular expressions <small>— PCRE with delimiters, such as <code>/old\.com/i</code>; a replacement may use <code>$1</code>. Every row is read.</small></span></label>
      </div>
      <div id="mode-domain" hidden>
        <div class="grid">
          <label class="field"><span>Old domain</span><input type="text" id="domain-from" placeholder="old.com" spellcheck="false" autocapitalize="off"></label>
          <label class="field"><span>New domain</span><input type="text" id="domain-to" placeholder="new.com" spellcheck="false" autocapitalize="off"></label>
        </div>
        <label class="check"><input type="checkbox" id="https" checked><span>Force HTTPS <small>— http:// links become https://</small></span></label>
        <label class="check"><input type="checkbox" id="subdomains"><span>Include subdomains <small>— https://shop.old.com becomes https://shop.new.com too (a WordPress multisite with subdomains)</small></span></label>
        <div class="radios" role="radiogroup" aria-label="www">
          <label><input type="radio" name="www" value="preserve" checked> Keep www. as it is</label>
          <label><input type="radio" name="www" value="www"> Always www.</label>
          <label><input type="radio" name="www" value="apex"> Never www.</label>
        </div>
        <div class="variants" id="variants"><span class="muted">Type both domains to see the six URL forms replaced.</span></div>
      </div>
    </fieldset>
  </section>

  <section class="card" aria-labelledby="h-tables">
    <h2 id="h-tables"><span class="num">3</span> Tables</h2>
    <p class="muted" id="tables-empty">Connect to a database to list its tables.</p>
    <fieldset id="fs-tables" hidden>
      <div class="toolbar">
        <input type="search" id="table-filter" placeholder="Filter tables" aria-label="Filter tables">
        <button type="button" class="btn small" id="sel-all">All</button>
        <button type="button" class="btn small" id="sel-none">None</button>
        <span class="status" id="sel-count"></span>
      </div>
      <div class="table-list" id="table-list"></div>
      <details class="advanced">
        <summary>Columns and options</summary>
        <div class="grid">
          <label class="field"><span>Skip these columns</span><input type="text" id="exclude-cols" placeholder="guid, wp_users.user_pass" spellcheck="false"></label>
          <label class="field"><span>Only these columns</span><input type="text" id="include-cols" placeholder="blank: every text column" spellcheck="false"></label>
          <label class="field"><span>Rows per request</span><input type="number" id="page-size" min="10" max="10000"></label>
        </div>
        <label class="check"><input type="checkbox" id="keys"><span>Rewrite keys too <small>— the keys of serialized arrays and objects are kept by default, as a program looks them up; a key holding a search is then listed under « Left as they were ».</small></span></label>
        <label class="check"><input type="checkbox" id="binary"><span>Search binary and BLOB columns too <small>— off by default: a binary value (an image) whose length changes is broken.</small></span></label>
      </details>
    </fieldset>
  </section>

  <section class="card" aria-labelledby="h-run">
    <h2 id="h-run"><span class="num">4</span> Run</h2>
    <div class="actions">
      <button type="button" class="btn primary" id="btn-dry">Dry run</button>
      <button type="button" class="btn danger" id="btn-run">Run for real…</button>
      <span class="hint">A dry run reads and reports; it writes nothing. No backup is made: back the database up before a real run.</span>
    </div>
    <div id="progress" hidden>
      <div class="bar"><div class="fill" id="bar-fill"></div></div>
      <div class="progress-line"><span id="progress-text" role="status"></span><button type="button" class="btn small" id="btn-stop">Stop</button></div>
    </div>
    <div class="banner" id="interrupted" hidden>
      <p id="interrupted-text"></p>
      <div class="row">
        <button type="button" class="btn small" id="btn-resume">Resume</button>
        <button type="button" class="btn small" id="btn-dry-here">Dry run from here</button>
        <button type="button" class="btn small" id="btn-forget">Forget this run</button>
      </div>
    </div>
    <div class="banner ok" id="run-done" hidden>
      <p id="run-done-text"></p>
      <button type="button" class="btn small ghost-danger" id="btn-done-delete">Delete this tool</button>
    </div>
    <div class="banner" id="dry-interrupted" hidden>
      <p id="dry-interrupted-text"></p>
      <button type="button" class="btn small" id="btn-dry-resume">Resume the dry run</button>
    </div>
  </section>

  <section class="card" id="card-results" aria-labelledby="h-results" hidden>
    <h2 id="h-results">Results <span class="pill" id="results-kind"></span></h2>
    <p id="results-note" class="muted"></p>
    <div class="summary" id="results-summary"></div>
    <div class="table-wrap">
      <table class="results">
        <thead><tr><th>Table</th><th>Rows read</th><th id="th-changed">To change</th><th>Refused</th><th>Left as they were</th><th></th></tr></thead>
        <tbody id="results-body"></tbody>
      </table>
    </div>
    <p class="hint">« Rows read » counts the rows holding a search (every row with regular expressions). « Left as they were »: values holding a search that cannot be rewritten safely.</p>
    <div class="lists" id="results-lists"></div>
  </section>
</main>

<footer id="footer"></footer>

<dialog id="dlg">
  <h3 id="dlg-title"></h3>
  <div id="dlg-body"></div>
  <div class="dlg-actions" id="dlg-actions"></div>
</dialog>
<div id="toast" role="alert" hidden></div>

<script type="application/json" id="srdb-env" nonce="<?php echo $srdbNonce; ?>"><?php
echo \json_encode($srdbEnv, \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);
?></script>
<script nonce="<?php echo $srdbNonce; ?>" data-cfasync="false" data-pagespeed-no-defer>
(function () {
  'use strict';

  var ENV = JSON.parse(document.getElementById('srdb-env').textContent);
  var SAMPLE_CAP = 50, LIST_CAP = 200, MAX_RETRIES = 3;

  // runDb: the connection the run in progress was started on (a later
  // « Connect » never moves it). pending: an interrupted REAL run, kept until
  // it is resumed to the end or forgotten, also in this browser's storage
  // (without the password) so that a reload or a closed tab does not lose it.
  var state = {
    connected: false, db: null, database: '', tables: [], byName: {}, selected: new Set(),
    mode: 'text', running: false, busy: false, stop: false, job: null, cursor: null, report: null,
    dryRun: true, idempotent: true, retries: 0, deleted: false, startedAt: 0, endedAt: 0, finished: false,
    open: new Set(), runDb: null, pending: null
  };
  var STORE = 'srdb-run:' + location.pathname;

  // ---------------------------------------------------------------- helpers
  function $(id) { return document.getElementById(id); }

  function el(tag, props) {
    var n = document.createElement(tag);
    if (props) {
      Object.keys(props).forEach(function (k) {
        var v = props[k];
        if (v === null || v === undefined || v === false) { return; }
        if (k === 'class') { n.className = v; }
        else if (k === 'text') { n.textContent = v; }
        else if (k.indexOf('on') === 0) { n.addEventListener(k.slice(2), v); }
        else if (v === true) { n.setAttribute(k, ''); }
        else { n.setAttribute(k, String(v)); }
      });
    }
    for (var i = 2; i < arguments.length; i++) { append(n, arguments[i]); }
    return n;
  }

  function append(n, kid) {
    if (kid === null || kid === undefined || kid === false) { return; }
    if (Array.isArray(kid)) { kid.forEach(function (k) { append(n, k); }); return; }
    n.appendChild(kid instanceof Node ? kid : document.createTextNode(String(kid)));
  }

  function fmt(n) { return Number(n || 0).toLocaleString('en-US'); }

  function size(b) {
    b = Number(b || 0);
    if (b < 1024) { return b + ' B'; }
    var u = ['KB', 'MB', 'GB', 'TB'], i = -1;
    do { b /= 1024; i++; } while (b >= 1024 && i < u.length - 1);
    return b.toFixed(b < 10 ? 1 : 0) + ' ' + u[i];
  }

  function clock(ms) {
    var s = Math.floor(ms / 1000), m = Math.floor(s / 60);
    return m + ':' + String(s % 60).padStart(2, '0');
  }

  function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

  var toastTimer = null;
  function toast(text, kind) {
    var t = $('toast');
    t.textContent = text;
    t.className = kind || '';
    t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.hidden = true; }, kind === 'error' ? 7000 : 3500);
  }

  function status(id, text, kind) {
    var s = $(id);
    s.textContent = text || '';
    s.className = 'status' + (kind ? ' ' + kind : '');
  }

  // A transport failure (no answer, not JSON), as opposed to an error the server explained.
  function TransportError(message) { this.message = message; }

  function post(action, payload) {
    var body = Object.assign({ action: action }, payload || {});
    return fetch(location.href.split('#')[0], {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-SRDB': '1' },
      body: JSON.stringify(body),
      credentials: 'same-origin',
      cache: 'no-store'
    }).then(function (res) {
      return res.text().then(function (text) {
        var data = null;
        try { data = JSON.parse(text); } catch (e) { data = null; }
        if (data && typeof data === 'object' && 'ok' in data) { return data; }
        throw new TransportError(res.ok
          ? 'the server did not answer in JSON (a PHP error or a time limit?)'
          : 'HTTP ' + res.status + (res.status === 404 ? ' (is the tool still on the server?)' : ''));
      });
    }, function () {
      throw new TransportError('no answer from the server');
    });
  }

  // ---------------------------------------------------------------- dialog
  function dialog(opts) {
    var dlg = $('dlg');
    $('dlg-title').textContent = opts.title;
    var body = $('dlg-body');
    body.replaceChildren();
    append(body, opts.body);
    var gate = null;
    if (opts.check) {
      gate = el('input', { type: 'checkbox' });
      body.appendChild(el('label', { class: 'check' }, gate, el('span', { text: opts.check })));
    }
    var actions = $('dlg-actions');
    actions.replaceChildren();
    return new Promise(function (resolve) {
      var done = false;
      function finish(value) {
        if (done) { return; }
        done = true;
        if (dlg.open) { dlg.close(); }
        resolve(value);
      }
      opts.buttons.forEach(function (b) {
        var btn = el('button', { type: 'button', class: 'btn' + (b.kind ? ' ' + b.kind : ''), text: b.label, onclick: function () { finish(b.value); } });
        if (gate && b.gated) {
          btn.disabled = true;
          gate.addEventListener('change', function () { btn.disabled = !gate.checked; });
        }
        actions.appendChild(btn);
      });
      // A close event is delivered later: one left over from the previous
      // dialog can arrive once this one is open, and must not close it.
      dlg.addEventListener('close', function onClose() {
        if (dlg.open) { return; }
        dlg.removeEventListener('close', onClose);
        finish(null);
      });
      if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
    });
  }

  function p(text) { return el('p', null, text); }

  // ---------------------------------------------------------------- page start
  $('sub').textContent = 'by Astral360 · v' + ENV.version + ' · PHP ' + ENV.php
    + ' · ' + (ENV.drivers.length ? ENV.drivers.join(' + ') : 'no MySQL driver');
  $('footer').replaceChildren(
    el('span', { text: ENV.name + ' ' + ENV.version + ' · MIT licence · ' }),
    el('a', { href: 'https://github.com/AstralInternet/db-search-replace', rel: 'noopener noreferrer', target: '_blank', text: 'github.com/AstralInternet/db-search-replace' })
  );
  $('page-size').value = ENV.pageSize;
  if (!ENV.https && !/^(localhost|127\.0\.0\.1|\[::1\])$/.test(location.hostname)) { $('banner-http').hidden = false; }
  ['mysqli', 'pdo'].forEach(function (d) {
    var opt = $('db-driver').querySelector('option[value="' + d + '"]');
    if (ENV.drivers.indexOf(d) < 0) { opt.disabled = true; opt.textContent += ' (missing)'; }
  });
  if (!ENV.drivers.length) {
    status('db-status', 'This PHP has neither mysqli nor pdo_mysql: it cannot reach MySQL.', 'error');
    $('btn-connect').disabled = true;
  }

  // Leaving the page (another page, a reload, closing the tab) while the tool
  // is still on the server: the browser asks first. It shows its own words
  // only: a page may not word that question, nor act on its answer.
  window.addEventListener('beforeunload', function (e) {
    if (state.deleted) { return; }
    e.preventDefault();
    e.returnValue = '';
  });

  // ---------------------------------------------------------------- 1. database
  function creds() {
    return {
      host: $('db-host').value.trim(),
      port: $('db-port').value.trim(),
      name: $('db-name').value.trim(),
      user: $('db-user').value,
      pass: $('db-pass').value,
      driver: $('db-driver').value,
      tls: $('db-tls').checked,
      tlsCa: $('db-tls').checked ? $('db-tlsca').value.trim() : ''
    };
  }

  $('db-tls').addEventListener('change', function () { $('db-tlsca-field').hidden = !$('db-tls').checked; });

  // Where a connection goes, for the eye: « database « wp » on db.example.com:3307 ».
  function target(c) {
    return 'database « ' + (c.name || '?') + ' » on ' + (c.host || 'localhost') + (c.port ? ':' + c.port : '');
  }

  // The same server, database and user (the password aside).
  function sameTarget(a, b) {
    if (!a || !b) { return false; }
    var k = function (c) { return [(c.host || 'localhost').toLowerCase(), String(c.port || ''), c.name || '', c.user || ''].join('\n'); };
    return k(a) === k(b);
  }

  // A connection without its password, to keep in the browser's storage.
  function withoutPass(c) {
    var o = Object.assign({}, c);
    delete o.pass;
    return o;
  }

  $('db-form').addEventListener('submit', function (e) {
    e.preventDefault();
    connect();
  });

  $('fs-db').addEventListener('input', function (e) {
    if (e.target.id === 'db-list') { return; }
    if (state.connected) {
      state.connected = false;
      status('db-status', 'The settings changed: connect again to use them.', 'warn');
      updateRunButtons();
    }
  });

  $('btn-pick').addEventListener('click', function () {
    $('db-name').value = $('db-list').value;
    connect();
  });

  function connect() {
    if (state.running || state.deleted) { return; }
    var c = creds();
    $('btn-connect').disabled = true;
    status('db-status', 'Connecting…');
    post('connect', { db: c }).then(function (r) {
      if (!r.ok) {
        status('db-status', r.error, 'error');
        return;
      }
      if (r.databases) {
        var list = $('db-list');
        list.replaceChildren();
        r.databases.forEach(function (d) { list.appendChild(el('option', { value: d, text: d })); });
        $('db-pick').hidden = r.databases.length === 0;
        status('db-status', r.databases.length
          ? 'Connected to ' + r.server + '. Choose a database.'
          : 'Connected to ' + r.server + ', but this user sees no database.', r.databases.length ? 'ok' : 'warn');
        return;
      }
      $('db-pick').hidden = true;
      state.connected = true;
      state.db = c;
      state.database = r.database;
      setTables(r.tables);
      status('db-status', 'Connected with ' + r.driver + (r.encrypted ? ' (encrypted)' : '') + ' to ' + r.server + ' — database « ' + r.database + ' », ' + r.tables.length + ' table(s).', 'ok');
      renderPending();
    }, function (err) {
      status('db-status', 'Cannot reach the tool: ' + err.message + '.', 'error');
    }).then(function () {
      $('btn-connect').disabled = !ENV.drivers.length;
      updateRunButtons();
    });
  }

  // ---------------------------------------------------------------- 2. what
  function addPair(s, r) {
    var row = el('div', { class: 'pair' },
      el('input', { type: 'text', class: 'search', placeholder: 'Search for', spellcheck: 'false', autocapitalize: 'off', 'aria-label': 'Search for' }),
      el('span', { class: 'arrow', 'aria-hidden': 'true', text: '→' }),
      el('input', { type: 'text', class: 'replace', placeholder: 'Replace with', spellcheck: 'false', autocapitalize: 'off', 'aria-label': 'Replace with' }),
      el('button', { type: 'button', class: 'icon', title: 'Remove this pair', 'aria-label': 'Remove this pair', text: '×' })
    );
    row.querySelector('.search').value = s || '';
    row.querySelector('.replace').value = r || '';
    row.querySelector('.icon').addEventListener('click', function () {
      if ($('pairs').children.length > 1) { row.remove(); }
      else { row.querySelectorAll('input').forEach(function (i) { i.value = ''; }); }
    });
    $('pairs').appendChild(row);
    return row;
  }
  addPair();
  $('add-pair').addEventListener('click', function () { addPair().querySelector('.search').focus(); });

  function pairs() {
    return Array.prototype.map.call($('pairs').querySelectorAll('.pair'), function (row) {
      return [row.querySelector('.search').value, row.querySelector('.replace').value];
    }).filter(function (p) { return p[0] !== ''; });
  }

  document.querySelectorAll('.tab').forEach(function (tab) {
    tab.addEventListener('click', function () {
      state.mode = tab.getAttribute('data-mode');
      document.querySelectorAll('.tab').forEach(function (t) {
        var on = t === tab;
        t.classList.toggle('active', on);
        t.setAttribute('aria-selected', on ? 'true' : 'false');
      });
      $('mode-text').hidden = state.mode !== 'text';
      $('mode-domain').hidden = state.mode !== 'domain';
      if (state.mode === 'domain') { showVariants(); }
    });
  });

  function what() {
    if (state.mode === 'domain') {
      var www = document.querySelector('input[name="www"]:checked');
      return {
        mode: 'domain',
        domainFrom: $('domain-from').value,
        domainTo: $('domain-to').value,
        https: $('https').checked,
        www: www ? www.value : 'preserve',
        subdomains: $('subdomains').checked,
        keys: $('keys').checked
      };
    }
    return { mode: 'text', pairs: pairs(), regex: $('regex').checked, keys: $('keys').checked };
  }

  var variantsTimer = null, variantsSeq = 0;
  function showVariants() {
    clearTimeout(variantsTimer);
    variantsTimer = setTimeout(function () {
      var box = $('variants');
      if (!$('domain-from').value.trim() || !$('domain-to').value.trim()) {
        box.replaceChildren(el('span', { class: 'muted', text: 'Type both domains to see the six URL forms replaced.' }));
        return;
      }
      var seq = ++variantsSeq;
      post('prepare', { job: what() }).then(function (r) {
        if (seq !== variantsSeq) { return; }
        if (!r.ok) { box.replaceChildren(el('span', { class: 'error', text: r.error })); return; }
        box.replaceChildren();
        append(box, [
          el('ol', null, r.pairs.map(function (pp) { return el('li', null, pp[0] + '  →  ' + pp[1]); })),
          el('p', { class: 'muted', text: 'Only where the old host ends: « ' + $('domain-from').value.trim() + ' » never changes a longer host that starts like it.' }),
          (r.notes || []).map(function (n) { return el('p', { class: 'muted', text: n }); })
        ]);
      }, function (err) {
        if (seq === variantsSeq) { box.replaceChildren(el('span', { class: 'error', text: 'No answer from the server: ' + err.message + '.' })); }
      });
    }, 350);
  }
  ['domain-from', 'domain-to'].forEach(function (id) { $(id).addEventListener('input', showVariants); });
  $('https').addEventListener('change', showVariants);
  $('subdomains').addEventListener('change', showVariants);
  document.querySelectorAll('input[name="www"]').forEach(function (r) { r.addEventListener('change', showVariants); });

  // ---------------------------------------------------------------- 3. tables
  function textColumns(t) {
    var bin = $('binary').checked;
    return t.columns.filter(function (c) { return c.mode !== 'none' && (bin || c.charset !== 'binary'); });
  }

  // A table without a key can be picked too: its rows holding a search are counted, never changed.
  function eligible(t) { return textColumns(t).length > 0; }

  function setTables(tables) {
    state.tables = tables;
    state.byName = {};
    state.selected = new Set();
    tables.forEach(function (t) {
      state.byName[t.name] = t;
      if (eligible(t)) { state.selected.add(t.name); }
    });
    $('tables-empty').hidden = true;
    $('fs-tables').hidden = false;
    renderTables();
  }

  function visibleTables() {
    var f = $('table-filter').value.trim().toLowerCase();
    return state.tables.filter(function (t) { return !f || t.name.toLowerCase().indexOf(f) >= 0; });
  }

  function renderTables() {
    var list = $('table-list');
    list.replaceChildren();
    var shown = visibleTables();
    if (!shown.length) {
      list.appendChild(el('div', { class: 'trow disabled', text: state.tables.length ? 'No table matches the filter.' : 'This database has no table.' }));
    }
    shown.forEach(function (t) {
      var ok = eligible(t);
      var cb = el('input', { type: 'checkbox' });
      cb.checked = ok && state.selected.has(t.name);
      cb.disabled = !ok;
      cb.addEventListener('change', function () {
        if (cb.checked) { state.selected.add(t.name); } else { state.selected.delete(t.name); }
        updateCount();
      });
      var badges = [];
      if (!textColumns(t).length) {
        badges.push(el('span', { class: 'badge', text: 'no text column' }));
      } else if (!t.pk.length) {
        badges.push(el('span', { class: 'badge warn', title: 'Neither a primary key nor a NOT NULL unique key: rewritten value by value (every row holding the same value takes the same new one). With a replacement that holds its search, or regular expressions, it is left and its rows counted.', text: 'no key: rewritten value by value' }));
      } else if (t.keyName && t.keyName !== 'PRIMARY') {
        badges.push(el('span', { class: 'badge', title: 'No primary key: this NOT NULL unique key names its rows.', text: 'keyed by unique « ' + t.keyName + ' »' }));
      }
      var other = t.columns.filter(function (c) { return c.mode === 'bytes' && c.charset !== 'binary'; });
      if (other.length) {
        badges.push(el('span', { class: 'badge warn', title: 'Read as bytes: only plain ASCII searches apply to these columns.', text: other.map(function (c) { return c.name + ' (' + c.charset + ')'; }).join(', ') }));
      }
      var meta = fmt(t.rows) + ' rows · ' + size(t.size) + (t.engine && t.engine !== 'InnoDB' ? ' · ' + t.engine : '');
      var row = el('label', { class: 'trow' + (ok ? '' : ' disabled'), title: 'Text columns: ' + (textColumns(t).map(function (c) { return c.name; }).join(', ') || 'none') },
        cb, el('span', { class: 'tname', text: t.name }), el('span', { class: 'tmeta', text: meta }), el('span', { class: 'badges' }, badges));
      list.appendChild(row);
    });
    updateCount();
  }

  function updateCount() {
    var n = 0, rows = 0;
    state.tables.forEach(function (t) {
      if (state.selected.has(t.name)) { n++; rows += t.rows; }
    });
    status('sel-count', n + ' of ' + state.tables.length + ' table(s) selected · about ' + fmt(rows) + ' rows');
    updateRunButtons();
  }

  $('table-filter').addEventListener('input', renderTables);
  $('sel-all').addEventListener('click', function () {
    visibleTables().forEach(function (t) { if (eligible(t)) { state.selected.add(t.name); } });
    renderTables();
  });
  $('sel-none').addEventListener('click', function () {
    visibleTables().forEach(function (t) { state.selected.delete(t.name); });
    renderTables();
  });
  $('binary').addEventListener('change', function () {
    state.tables.forEach(function (t) {
      if (!eligible(t)) { state.selected.delete(t.name); }
      else if ($('binary').checked && t.columns.some(function (c) { return c.charset === 'binary'; })) { state.selected.add(t.name); }
    });
    renderTables();
  });

  // ---------------------------------------------------------------- 4. run
  function updateRunButtons() {
    var can = state.connected && !state.running && !state.busy && !state.deleted && state.selected.size > 0;
    $('btn-dry').disabled = !can;
    $('btn-run').disabled = !can;
    renderPending();
  }

  function lock(on) {
    ['fs-db', 'fs-what', 'fs-tables'].forEach(function (id) { $(id).disabled = on; });
    $('btn-stop').disabled = !on;
    updateRunButtons();
  }

  function plan() {
    return state.tables.filter(function (t) { return state.selected.has(t.name) && eligible(t); }).map(function (t) { return t.name; });
  }

  function pageSize() {
    return Math.max(10, Math.min(10000, parseInt($('page-size').value, 10) || ENV.pageSize));
  }

  $('btn-dry').addEventListener('click', function () { start(true); });
  $('btn-run').addEventListener('click', function () { start(false); });
  $('btn-stop').addEventListener('click', function () {
    state.stop = true;
    $('btn-stop').disabled = true;
    $('progress-text').textContent = 'Stopping after this request…';
  });
  $('btn-resume').addEventListener('click', resumePending);
  $('btn-dry-here').addEventListener('click', dryRunFromPending);
  $('btn-forget').addEventListener('click', function () {
    dialog({
      title: 'Forget the interrupted run?',
      body: [p('Its place is lost. Running it again from the beginning applies its changes again to the rows it already changed' + (state.pending && !state.pending.idempotent ? ' — and a replacement that contains its search grows at each run.' : '.'))],
      buttons: [{ label: 'Cancel', value: false }, { label: 'Forget it', kind: 'danger', value: true }]
    }).then(function (yes) {
      if (yes === true) { setPending(null); }
    });
  });
  $('btn-dry-resume').addEventListener('click', function () {
    $('dry-interrupted').hidden = true;
    state.job.pageSize = pageSize();
    state.report.fatal = null;
    loop();
  });

  function start(dryRun) {
    if (state.running || state.busy) { return; }
    if (!state.connected) { toast('Connect to a database first.', 'error'); return; }
    var tables = plan();
    if (!tables.length) { toast('Pick at least one table.', 'error'); return; }
    var job = Object.assign(what(), {
      tables: tables,
      dryRun: dryRun,
      include: $('include-cols').value,
      exclude: $('exclude-cols').value,
      binary: $('binary').checked,
      pageSize: pageSize()
    });
    var db = Object.assign({}, state.db);
    state.busy = true;
    updateRunButtons();
    post('prepare', { db: db, job: job }).then(function (prep) {
      if (!prep.ok) { toast(prep.error, 'error'); return null; }
      if (dryRun) { return prep; }
      return confirmRun(prep, tables, db).then(function (yes) { return yes ? prep : null; });
    }, function (err) {
      toast('No answer from the server: ' + err.message + '.', 'error');
      return null;
    }).then(function (prep) {
      state.busy = false;
      updateRunButtons();
      if (!prep) { return; }
      if (!dryRun) { setPending(null); }
      begin(job, null, db, prep.idempotent, emptyReport());
    });
  }

  // A run (or the rest of one) from cursor, on the connection db.
  function begin(job, cursor, db, idempotent, report) {
    state.job = job;
    state.cursor = cursor;
    state.runDb = db;
    state.report = report;
    state.report.fatal = null;
    state.dryRun = job.dryRun !== false;
    state.idempotent = idempotent;
    state.retries = 0;
    state.finished = false;
    state.open = new Set();
    state.startedAt = Date.now();
    $('dry-interrupted').hidden = true;
    $('run-done').hidden = true;
    renderResults();
    loop();
  }

  function confirmRun(prep, tables, db) {
    var body = [
      p('This writes to ' + target(db) + ', in ' + tables.length + ' table(s).'),
      el('p', null, el('strong', { text: 'No backup is made.' }), ' Make one first (phpMyAdmin › Export, or mysqldump), and run a dry run to see what changes.'),
      el('ul', null, prep.pairs.slice(0, 8).map(function (pp) { return el('li', null, el('code', { text: pp[0] }), ' → ', el('code', { text: pp[1] === '' ? '(nothing)' : pp[1] })); }),
        prep.pairs.length > 8 ? el('li', { text: '… and ' + (prep.pairs.length - 8) + ' more' }) : null)
    ];
    if (!prep.idempotent) {
      body.push(el('p', { class: 'status warn' }, prep.regex
        ? 'With regular expressions, running this twice may change values twice: run it once.'
        : 'A replacement contains its search: running this twice would apply it twice. Run it once.'));
    }
    if (state.pending) {
      body.push(el('p', { class: 'status warn', text: 'An interrupted run on ' + target(state.pending.db) + ' is waiting to be resumed. '
        + 'This new run starts from the beginning and replaces it: the rows that run already changed are read again'
        + (state.pending.idempotent ? '.' : ', and its replacements applied to them a second time.') }));
    }
    return dialog({
      title: 'Run for real?',
      body: body,
      check: 'I have a backup of this database.',
      buttons: [{ label: 'Cancel', value: false }, { label: 'Run and write the changes', kind: 'danger', value: true, gated: true }]
    }).then(function (v) { return v === true; });
  }

  var ticker = null;

  function loop() {
    state.running = true;
    state.stop = false;
    state.endedAt = 0;
    lock(true);
    clearInterval(ticker);
    ticker = setInterval(renderProgress, 1000);
    $('progress').hidden = false;
    $('card-results').hidden = false;
    renderProgress();

    function next() {
      if (state.stop) {
        return interrupted('Stopped.', false, true);
      }
      // A real step is kept as « in flight » until its answer comes: if the
      // page dies meanwhile, the next one knows that step may be written.
      if (!state.dryRun) { storeRun(true); }
      return post('step', { db: state.runDb, job: state.job, cursor: state.cursor }).then(function (r) {
        if (!r.ok) { return interrupted(r.error, false); }
        state.retries = 0;
        mergeReport(state.report, r.report);
        state.cursor = r.cursor;
        if (!state.dryRun) { storeRun(false); }
        renderProgress();
        renderResults();
        if (r.report.fatal) { return interrupted(r.report.fatal, false); }
        if (r.done) { return finished(); }
        return next();
      }, function (err) {
        if (!(err instanceof TransportError)) { throw err; }
        if (state.retries < MAX_RETRIES && (state.dryRun || state.idempotent)) {
          state.retries++;
          state.job.pageSize = Math.max(10, Math.floor(state.job.pageSize / 2));
          $('progress-text').textContent = 'The server did not answer (' + err.message + '). Trying again with '
            + state.job.pageSize + ' rows per request…';
          return sleep(2000 * state.retries).then(next);
        }
        return interrupted('The server did not answer (' + err.message + ').', !state.dryRun);
      });
    }

    return next().catch(function (e) {
      interrupted('Unexpected error in this page: ' + (e && e.message ? e.message : e), false);
    }).then(function () {
      state.running = false;
      clearInterval(ticker);
      renderProgress();
      lock(false);
    });
  }

  function resumeHint(job, cursor) {
    var t = cursor ? job.tables[cursor.table] : null;
    return t ? 'It goes on from table « ' + t + ' »' + (cursor.label ? ', after key ' + cursor.label : '') + '.' : '';
  }

  // calm: a stop the user asked for (a warning colour, not an error's).
  // unsure: the answer to a real step was lost: that step may be written.
  function interrupted(text, unsure, calm) {
    state.endedAt = Date.now();
    if (state.dryRun) {
      var box = $('dry-interrupted');
      box.className = calm ? 'banner' : 'banner error';
      $('dry-interrupted-text').textContent = 'The dry run stopped: ' + text + ' ' + resumeHint(state.job, state.cursor);
      $('btn-dry-resume').hidden = !state.cursor;
      box.hidden = false;
    } else if (state.cursor || unsure) {
      setPending({
        job: state.job, cursor: state.cursor, db: state.runDb, idempotent: state.idempotent,
        report: state.report, unsure: !!unsure, calm: !!calm, message: text, startedAt: state.startedAt
      });
    } else {
      setPending(null);
    }
    renderProgress();
  }

  function finished() {
    state.finished = true;
    state.endedAt = Date.now();
    state.cursor = null;
    renderProgress();
    renderResults();
    if (state.dryRun) {
      toast('Dry run done: nothing was written.');
      return;
    }
    setPending(null);
    // No dialog here: another run may follow. The page reminds the user when
    // they leave it (beforeunload), and this banner keeps the button at hand.
    var tot = totals(state.report);
    $('run-done-text').textContent = 'Done: ' + fmt(tot.changed) + ' row(s) changed' + (tot.failed ? ', ' + fmt(tot.failed) + ' refused by MySQL' : '')
      + '. When your work is finished, delete DB Search & Replace from the server: anyone who finds it can try database passwords through it.';
    $('run-done').hidden = false;
  }

  // ---------------------------------------------------------------- interrupted real run
  // The connection to resume on: the run's own (with its password, in this
  // page), or, after a reload, the current one when it reaches the same place.
  function pendingDb() {
    var pd = state.pending && state.pending.db;
    if (!pd) { return null; }
    if (typeof pd.pass === 'string') { return pd; }
    return state.connected && sameTarget(state.db, pd) ? Object.assign({}, state.db) : null;
  }

  function setPending(pending) {
    state.pending = pending;
    try {
      if (pending) {
        localStorage.setItem(STORE, JSON.stringify({
          job: pending.job, cursor: pending.cursor, db: withoutPass(pending.db), idempotent: pending.idempotent,
          inFlight: !!pending.unsure, startedAt: pending.startedAt, report: slimReport(pending.report), message: pending.message
        }));
      } else {
        localStorage.removeItem(STORE);
      }
    } catch (e) { /* storage refused (private mode): the page's memory only */ }
    renderPending();
  }

  // The real run going on, in this browser's storage (password left out):
  // before each step « in flight », after its answer with the new place.
  function storeRun(inFlight) {
    try {
      localStorage.setItem(STORE, JSON.stringify({
        job: state.job, cursor: state.cursor, db: withoutPass(state.runDb), idempotent: state.idempotent,
        inFlight: inFlight, startedAt: state.startedAt, report: slimReport(state.report)
      }));
    } catch (e) { /* see setPending() */ }
  }
  function slimReport(rep) {
    if (!rep) { return emptyReport(); }
    return { tables: rep.tables, samples: {}, unsafe: rep.unsafe.slice(0, 50), failures: rep.failures.slice(0, 50), warnings: rep.warnings.slice(0, 50), fatal: null };
  }

  function loadPending() {
    var s = null;
    try { s = JSON.parse(localStorage.getItem(STORE) || 'null'); } catch (e) { s = null; }
    if (!s || !s.job || !s.db) { return; }
    state.pending = {
      job: s.job, cursor: s.cursor || null, db: s.db, idempotent: !!s.idempotent, report: s.report || emptyReport(),
      unsure: !!s.inFlight, calm: false, startedAt: s.startedAt || 0, reloaded: true,
      message: 'This page was reloaded or closed while a real run was going on' + (s.startedAt ? ' (started ' + new Date(s.startedAt).toLocaleString() + ')' : '') + '.'
    };
  }

  function renderPending() {
    var box = $('interrupted'), pd = state.pending;
    if (!pd || state.deleted) { box.hidden = true; return; }
    var db = pendingDb();
    var parts = [pd.message, 'The real run on ' + target(pd.db) + ' was interrupted. ' + resumeHint(pd.job, pd.cursor)];
    if (pd.unsure && !pd.idempotent) {
      parts.push('Its last request may have been written before its answer was lost: « Resume anyway » applies at most that request again to its rows; starting over from the beginning would apply everything again. « Dry run from here » shows what is left.');
    } else if (!pd.idempotent) {
      parts.push('Do not start it over from the beginning: that would apply its replacements again to every row already changed.');
    }
    if (!db) {
      parts.push('Connect to ' + target(pd.db) + ' with user « ' + (pd.db.user || '') + ' » to resume it.');
    }
    box.className = pd.calm ? 'banner' : 'banner error';
    $('interrupted-text').textContent = parts.filter(Boolean).join(' ');
    $('btn-resume').textContent = pd.unsure && !pd.idempotent ? 'Resume anyway' : 'Resume';
    var idle = !state.running && !state.busy;
    $('btn-resume').disabled = !idle || !db || !pd.cursor;
    $('btn-dry-here').disabled = !idle || !db || !pd.cursor;
    $('btn-forget').disabled = !idle;
    box.hidden = false;
  }

  function resumePending() {
    var pd = state.pending, db = pendingDb();
    if (!pd || !db || state.running || state.busy) { return; }
    dialog({
      title: 'Resume the real run?',
      body: [p('This writes to ' + target(db) + ': ' + resumeHint(pd.job, pd.cursor)), p('Rows per request: ' + pageSize() + '.')],
      buttons: [{ label: 'Cancel', value: false }, { label: 'Resume and write', kind: 'danger', value: true }]
    }).then(function (yes) {
      if (yes !== true) { return; }
      state.pending = null;
      renderPending();
      var job = Object.assign({}, pd.job, { pageSize: pageSize(), dryRun: false });
      begin(job, pd.cursor, db, pd.idempotent, pd.report || emptyReport());
      state.startedAt = pd.startedAt || state.startedAt;
    });
  }

  // A dry run of what the interrupted run has left: the same job, from its place.
  function dryRunFromPending() {
    var pd = state.pending, db = pendingDb();
    if (!pd || !db || state.running || state.busy) { return; }
    begin(Object.assign({}, pd.job, { pageSize: pageSize(), dryRun: true }), pd.cursor, db, pd.idempotent, emptyReport());
  }

  loadPending();
  updateRunButtons();

  // ---------------------------------------------------------------- report
  function emptyReport() { return { tables: {}, samples: {}, unsafe: [], failures: [], warnings: [], fatal: null }; }

  function mergeReport(dst, src) {
    Object.keys(src.tables || {}).forEach(function (name) {
      var t = src.tables[name];
      var d = dst.tables[name] || (dst.tables[name] = { read: 0, changed: 0, failed: 0, unsafe: 0, skipped: null, done: false });
      ['read', 'changed', 'failed', 'unsafe'].forEach(function (k) { d[k] += t[k] || 0; });
      if (t.skipped) { d.skipped = t.skipped; }
      d.done = d.done || t.done;
    });
    Object.keys(src.samples || {}).forEach(function (name) {
      var d = dst.samples[name] || (dst.samples[name] = []);
      src.samples[name].forEach(function (s) { if (d.length < SAMPLE_CAP) { d.push(s); } });
    });
    (src.unsafe || []).forEach(function (u) { if (dst.unsafe.length < LIST_CAP) { dst.unsafe.push(u); } });
    (src.failures || []).forEach(function (f) { if (dst.failures.length < LIST_CAP) { dst.failures.push(f); } });
    (src.warnings || []).forEach(function (w) { if (dst.warnings.indexOf(w) < 0) { dst.warnings.push(w); } });
    if (src.fatal) { dst.fatal = src.fatal; }
  }

  function totals(rep) {
    var t = { read: 0, changed: 0, failed: 0, unsafe: 0 };
    Object.keys(rep.tables).forEach(function (n) {
      Object.keys(t).forEach(function (k) { t[k] += rep.tables[n][k]; });
    });
    return t;
  }

  function renderProgress() {
    if (!state.job) { return; }
    var tables = state.job.tables, rep = state.report, done = 0, all = 0, doneRows = 0;
    var currentName = state.cursor ? tables[state.cursor.table] : null;
    tables.forEach(function (name) {
      var rows = Math.max(1, (state.byName[name] || {}).rows || 0), t = rep.tables[name];
      all += rows;
      if (t && t.done) { done++; doneRows += rows; }
      // The table in progress counts by its rows read (all of its rows read
      // with a regular expression; with a literal search, those holding it).
      else if (t && name === currentName) { doneRows += Math.min(rows * 0.99, t.read); }
    });
    var fill = $('bar-fill');
    fill.classList.toggle('indeterminate', state.running && done === 0 && !state.finished);
    fill.style.width = (state.finished ? 100 : Math.min(99, doneRows / all * 100)).toFixed(1) + '%';
    var tot = totals(rep);
    var current = state.cursor && !state.finished ? tables[state.cursor.table] : null;
    var text = (state.dryRun ? 'Dry run' : 'Run') + ' — ' + done + ' of ' + tables.length + ' table(s) done'
      + (current && state.running ? ' · now « ' + current + ' »' : '')
      + ' · ' + fmt(tot.read) + ' rows read, ' + fmt(tot.changed) + (state.dryRun ? ' to change' : ' changed')
      + ' · ' + clock((state.endedAt || Date.now()) - state.startedAt);
    if (state.finished) { text = (state.dryRun ? 'Dry run done' : 'Done') + ' — ' + text.split(' — ')[1]; }
    $('progress-text').textContent = text;
  }

  // A word-level diff of two snippets (a longest common subsequence of their
  // words and signs): what changed is marked on each side, every change apart.
  function diff(a, b) {
    // A snippet cut short (« … ») ends at a different place on each side: what
    // differs at a cut is the cut, not a change. The marks are dropped there.
    var cutEnd = /…$/.test(a) || /…$/.test(b), cutStart = /^…/.test(a) || /^…/.test(b);
    var ends = [[/^…/.test(a), /…$/.test(a)], [/^…/.test(b), /…$/.test(b)]];
    a = a.replace(/^…/, '').replace(/…$/, '');
    b = b.replace(/^…/, '').replace(/…$/, '');
    var ta = a.match(/[A-Za-z0-9_]+|[^A-Za-z0-9_]/g) || [], tb = b.match(/[A-Za-z0-9_]+|[^A-Za-z0-9_]/g) || [];
    if (ta.length * tb.length > 250000) { return [[a], [b]]; }
    var n = ta.length, m = tb.length, i, j, w = m + 1, L = new Uint16Array((n + 1) * (m + 1));
    for (i = n - 1; i >= 0; i--) {
      for (j = m - 1; j >= 0; j--) {
        L[i * w + j] = ta[i] === tb[j] ? L[(i + 1) * w + j + 1] + 1 : Math.max(L[(i + 1) * w + j], L[i * w + j + 1]);
      }
    }
    var outA = [], outB = [];
    function push(out, text, changed) {
      var last = out[out.length - 1];
      if (last && last.changed === changed) { last.text += text; } else { out.push({ text: text, changed: changed }); }
    }
    i = 0; j = 0;
    while (i < n && j < m) {
      if (ta[i] === tb[j]) { push(outA, ta[i++], false); push(outB, tb[j++], false); }
      else if (L[(i + 1) * w + j] >= L[i * w + j + 1]) { push(outA, ta[i++], true); }
      else { push(outB, tb[j++], true); }
    }
    while (i < n) { push(outA, ta[i++], true); }
    while (j < m) { push(outB, tb[j++], true); }
    [outA, outB].forEach(function (parts) {
      if (cutEnd && parts.length && parts[parts.length - 1].changed) { parts[parts.length - 1].changed = false; }
      if (cutStart && parts.length && parts[0].changed) { parts[0].changed = false; }
    });
    function nodes(parts, cls, end) {
      var out = parts.map(function (part) { return part.changed ? el('mark', { class: cls, text: part.text }) : part.text; });
      if (end[0]) { out.unshift('…'); }
      if (end[1]) { out.push('…'); }
      return out;
    }
    return [nodes(outA, 'del', ends[0]), nodes(outB, 'ins', ends[1])];
  }

  function renderResults() {
    var rep = state.report;
    if (!rep) { return; }
    $('card-results').hidden = false;
    var kind = $('results-kind');
    kind.textContent = state.dryRun ? 'Dry run' : 'Run';
    kind.className = 'pill' + (state.dryRun ? '' : ' real');
    $('th-changed').textContent = state.dryRun ? 'To change' : 'Changed';
    $('results-note').textContent = state.dryRun
      ? 'Nothing was written. If these changes look right, back the database up and click « Run for real… ».'
      : 'The changes below are written in the database.';

    var tot = totals(rep);
    $('results-summary').replaceChildren(
      stat(fmt(tot.read), 'rows read'),
      stat(fmt(tot.changed), state.dryRun ? 'rows to change' : 'rows changed'),
      stat(fmt(tot.failed), 'rows refused by MySQL'),
      stat(fmt(tot.unsafe), 'values left as they were')
    );

    var body = $('results-body');
    body.replaceChildren();
    var quiet = 0;
    state.job.tables.forEach(function (name) {
      var t = rep.tables[name];
      if (!t) { return; }
      // A table done that held nothing is counted on one line at the end.
      if (t.done && !t.skipped && !t.read && !t.failed && !t.unsafe) { quiet++; return; }
      if (t.skipped) {
        body.appendChild(el('tr', null, el('td', { text: name }), el('td', { class: 'skip', colspan: '5', text: 'Skipped: ' + (ENV.reasons[t.skipped] || t.skipped) })));
        return;
      }
      var samples = rep.samples[name] || [];
      var btn = null;
      if (samples.length) {
        btn = el('button', { type: 'button', class: 'btn small', text: (state.open.has(name) ? 'Hide' : 'View') + ' changes' });
        btn.addEventListener('click', function () {
          if (state.open.has(name)) { state.open.delete(name); } else { state.open.add(name); }
          renderResults();
        });
      }
      body.appendChild(el('tr', null,
        el('td', { text: name + (t.done ? '' : ' …') }),
        el('td', { text: fmt(t.read) }), el('td', { text: fmt(t.changed) }),
        el('td', { text: fmt(t.failed) }), el('td', { text: fmt(t.unsafe) }),
        el('td', null, btn)));
      if (btn && state.open.has(name)) {
        var cell = el('td', { colspan: '6' });
        samples.forEach(function (s) {
          var d = diff(s.before, s.after);
          cell.appendChild(el('div', { class: 'sample' },
            el('div', { class: 'sample-head' }, el('code', { text: s.column }), ' · ' + s.key + ' · ' + s.shape),
            el('pre', { class: 'snip before' }, d[0]),
            el('pre', { class: 'snip after' }, d[1])));
        });
        if (samples.length >= SAMPLE_CAP || t.changed > samples.length) {
          cell.appendChild(el('p', { class: 'hint', text: 'The first ' + samples.length + ' of ' + fmt(t.changed) + ' changed row(s) are shown.' }));
        }
        body.appendChild(el('tr', { class: 'samples-row' }, cell));
      }
    });
    if (quiet) {
      body.appendChild(el('tr', null, el('td', { class: 'skip', colspan: '6', text: fmt(quiet) + ' other table(s): nothing found.' })));
    }

    var lists = $('results-lists');
    lists.replaceChildren();
    if (rep.fatal) {
      lists.appendChild(el('h3', { text: 'Stopped' }));
      lists.appendChild(el('p', { class: 'status error', text: rep.fatal }));
    }
    if (rep.unsafe.length) {
      lists.appendChild(el('h3', { text: 'Left as they were (' + fmt(tot.unsafe) + ')' }));
      lists.appendChild(el('ul', null, rep.unsafe.map(function (u) {
        return el('li', null, el('code', { text: u.table + '.' + u.column }), ' ' + u.key + ' — ' + (ENV.shapes[u.shape] || u.shape));
      })));
    }
    if (rep.failures.length) {
      lists.appendChild(el('h3', { text: 'Refused by MySQL (' + fmt(tot.failed) + ')' }));
      lists.appendChild(el('ul', null, rep.failures.map(function (f) {
        return el('li', null, el('code', { text: f.table }), ' ' + f.key + ' — error ' + f.errno + ': ' + f.message);
      })));
    }
    if (rep.warnings.length) {
      lists.appendChild(el('h3', { text: 'Warnings' }));
      lists.appendChild(el('ul', null, rep.warnings.map(function (w) { return el('li', { text: w }); })));
    }
  }

  function stat(value, label) { return el('div', { class: 'stat' }, el('b', { text: value }), el('span', { text: label })); }

  // ---------------------------------------------------------------- delete
  $('delete-tool').addEventListener('click', function () { deleteTool(false); });
  $('btn-done-delete').addEventListener('click', function () { deleteTool(false); });

  function deleteTool(asked) {
    if (state.deleted || state.running) { return Promise.resolve(); }
    var confirmed = asked ? Promise.resolve(true) : dialog({
      title: 'Delete the tool from the server?',
      body: [
        p('This removes DB Search & Replace\'s files from the server: ' + (ENV.bundle ? 'this file' : 'this page, sr-cli.php and the lib folder')
          + ', and any other copy of the tool beside it (the folder and the single file, one in build/ or dist/).'),
        p('This page stays open, but it will not work any more.')
      ],
      buttons: [{ label: 'Cancel', value: false }, { label: 'Delete it', kind: 'danger', value: true }]
    });
    return confirmed.then(function (yes) {
      if (yes !== true) { return; }
      return post('delete', {}).then(function (r) {
        if (!r.ok) { toast(r.error, 'error'); return; }
        state.deleted = true;
        state.connected = false;
        state.pending = null;
        state.db = state.runDb = null;
        $('db-pass').value = '';
        try { localStorage.removeItem(STORE); } catch (e) { /* nothing kept */ }
        ['fs-db', 'fs-what', 'fs-tables'].forEach(function (id) { $(id).disabled = true; });
        $('delete-tool').disabled = true;
        updateRunButtons();
        $('dry-interrupted').hidden = true;
        $('run-done').hidden = true;
        $('banner-security').hidden = true;
        var b = $('banner-deleted');
        var notes = (r.notes || []).join(' ');
        if ((r.left && r.left.length) || notes) {
          b.className = 'banner error';
          b.textContent = 'Deleted: ' + (r.deleted.join(', ') || 'nothing') + '.'
            + (r.left && r.left.length ? ' Could not delete: ' + r.left.join(', ') + ' — delete them by hand (FTP or the File Manager).' : '')
            + (notes ? ' ' + notes : '');
        } else {
          b.className = 'banner ok';
          b.textContent = 'The tool is deleted from the server (' + r.deleted.join(', ') + '). You can close this page.';
        }
        b.hidden = false;
        window.scrollTo(0, 0);
      }, function (err) {
        toast('No answer from the server: ' + err.message + '. Delete the files by hand.', 'error');
      });
    });
  }

  // Last: the script ran to its end, so the page works.
  $('banner-noscript').remove();
})();
</script>
</body>
</html>
