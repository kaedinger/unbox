<?php
/* Unbox Customs - the window: Claude's declarations for one sandbox, approve or refuse.
 * Everything from the sandbox is rendered by customs.js as text, never as HTML; the CSP
 * allows only this plugin's own script and style. */
require_once __DIR__ . '/include/customs.php';

$name = $_GET['name'] ?? '';
$ok = customs_sandbox($name) !== null;
$csrf = unbox_ini('/var/local/emhttp/var.ini')['csrf_token'] ?? '';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
$v = fn($f) => @filemtime(__DIR__ . "/$f") ?: 0;

header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; form-action 'none'; base-uri 'none'; frame-ancestors 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Unbox Customs<?= $ok ? ' - ' . $h($name) : '' ?></title>
<link rel="stylesheet" href="customs.css?v=<?= $v('customs.css') ?>">
</head>
<body data-name="<?= $h($ok ? $name : '') ?>" data-csrf="<?= $h($csrf) ?>">
<header>
  <h1>Unbox Customs<span id="cu-name"><?= $ok ? ' - ' . $h($name) : '' ?></span></h1>
  <div id="cu-status"><?= $ok ? 'loading…' : 'No such sandbox.' ?></div>
</header>
<main>
  <section id="cu-pending"></section>
  <details id="cu-history" hidden>
    <summary><h2 id="cu-done-head">Decided</h2><button type="button" id="cu-forget-all" class="small"
      title="Removes them from this window; /var/log/unbox-customs.log keeps the record.">Remove all</button></summary>
    <section id="cu-done"></section>
  </details>
  <details id="cu-always">
    <summary><h2>Approved for good (<span id="cu-always-n">0</span>)</h2></summary>
    <p class="muted">Exact commands of this sandbox that run without asking, as long as their arguments, folder,
      program and named files are unchanged.</p>
    <div id="cu-always-list"></div>
  </details>
  <details id="cu-cmds">
    <summary><h2>Custom commands</h2><span id="cu-cmds-unsaved" class="bad" hidden>&middot; not saved</span><span id="cu-cmds-held" class="bad" hidden
      title="A save failed, so no custom command runs without asking until a save works or you press Reload.">&middot; "auto" held after a failed save</span><span class="muted">shared by all sandboxes; <code>"sandboxes"</code> limits a command</span></summary>
    <p class="muted">Commands Claude calls by name: <code>customs NAME key=value</code>. Steps run in order; a
      failing step stops the rest unless it has <code>"continue": true</code>. <code>"auto": true</code> runs
      without asking; after a failed save, every command asks until a save works or you press Reload. <code>"sandboxes": [...]</code> limits a command. Parameter types: <code>int</code>
      (<code>min</code>, <code>max</code>), <code>enum</code> (<code>values</code>), <code>text</code>
      (<code>max</code>, <code>dash</code> allows a leading "-"), <code>file</code> (<code>dir</code>; expands to
      the file's real path), <code>path</code> (<code>prefixes</code>). Optional: <code>default</code>,
      <code>about</code>. A value fills only its place in an argument.</p>
    <p class="muted">File: <span id="cu-cmds-file"></span></p>
    <textarea id="cu-cmds-text" spellcheck="false" rows="20"></textarea>
    <div class="buttons"><button type="button" id="cu-cmds-save" class="approve">Save</button>
      <button type="button" id="cu-cmds-reload" class="refuse">Reload</button>
      <pre id="cu-cmds-msg" hidden></pre></div>
  </details>
</main>
<?php if ($ok): ?><script src="customs.js?v=<?= $v('customs.js') ?>"></script><?php endif; ?>
</body>
</html>
