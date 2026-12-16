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
  <?php if ($ok): ?><label id="cu-sound" title="A chime when a new declaration arrives while this window is visible."><input
    type="checkbox" id="cu-sound-on"> Sound</label><span id="cu-sound-note" class="muted" hidden>click once to enable sound</span><?php endif; ?>
  <div id="cu-root">Approved commands run as root on the server</div>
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
    <div class="cmds-bar"><button type="button" id="cu-help-toggle" class="small" aria-expanded="false"
      aria-controls="cu-help">Help</button></div>
    <div id="cu-cmds-grid">
      <aside id="cu-help" hidden>
        <p data-h="sec.file">File: <code id="cu-cmds-file"></code><br>
          Claude calls a command by name: <code>customs NAME key=value ...</code>. Claude sees the commands
          (<code>customs list</code>, <code>~/.customs/COMMANDS.md</code>) as soon as they're saved. The
          highlighted rows belong to where the cursor is.</p>

        <h3 data-h="sec.top">File</h3>
        <table>
          <tr data-h="top.commands"><td><code>commands</code></td><td>object, required</td><td>Command name &rarr; command.</td></tr>
          <tr data-h="top.names"><td>name</td><td><code>a-z 0-9 -</code></td><td>Starts with a letter, at most 32.
            Not <code>run put get wait status help list batch</code>.</td></tr>
        </table>

        <h3 data-h="sec.cmd">Command</h3>
        <table>
          <tr><th>key</th><th>value</th><th></th></tr>
          <tr data-h="cmd.about"><td><code>about</code></td><td>text, 1-300, required</td><td>What it does; Claude
            and you see it.</td></tr>
          <tr data-h="cmd.params"><td><code>params</code></td><td>object, default <code>{}</code></td><td>Parameter
            name &rarr; parameter. Name: <code>a-z 0-9 _</code>, starts with a letter, at most 32.</td></tr>
          <tr data-h="cmd.steps"><td><code>steps</code></td><td>list, 1-20, required</td><td>Run in order.</td></tr>
          <tr data-h="cmd.auto"><td><code>auto</code></td><td><code>true</code>/<code>false</code>, default
            <code>false</code></td><td><code>true</code>: runs without asking (still shown and logged). After a
            failed save, every command asks until a save works or Reload.</td></tr>
          <tr data-h="cmd.sandboxes"><td><code>sandboxes</code></td><td>list of names, default all</td><td>Only
            these sandboxes see and call it.</td></tr>
          <tr data-h="cmd.timeout"><td><code>timeout</code></td><td>1-3600 s, default 300</td><td>Per step, unless
            the step sets its own.</td></tr>
        </table>

        <h3 data-h="sec.step">Step</h3>
        <p>Either an argument list <code>["tail", "-n", "{lines}", "{file}"]</code> or an object:</p>
        <table>
          <tr><th>key</th><th>value</th><th></th></tr>
          <tr data-h="step.argv"><td><code>argv</code></td><td>list of texts, 1-256, required</td><td>The first is
            the program: an absolute path, or a name looked up in <code>/usr/local/sbin /usr/local/bin /usr/sbin
            /usr/bin /sbin /bin</code>; never a parameter. No shell: no pipes,
            <code>*</code>, <code>$VAR</code>, <code>~</code>.</td></tr>
          <tr data-h="step.cwd"><td><code>cwd</code></td><td>absolute path, default <code>/root</code></td><td>Folder
            it runs in.</td></tr>
          <tr data-h="step.timeout"><td><code>timeout</code></td><td>1-3600 s, default the command's</td><td>Killed
            after that (exit 124).</td></tr>
          <tr data-h="step.continue"><td><code>continue</code></td><td><code>true</code>/<code>false</code>, default
            <code>false</code></td><td>A failing step stops the rest unless it has <code>true</code>.</td></tr>
        </table>
        <p data-h="ph"><code>{name}</code> in an argument is replaced by that parameter's checked value. A value fills
          only its place in that one argument, is never split into more and never expanded again.
          <code>{x}</code> without a parameter <code>x</code> stays as it is.</p>

        <h3 data-h="sec.param">Parameter</h3>
        <table>
          <tr><th>key</th><th>value</th><th></th></tr>
          <tr data-h="param.type"><td><code>type</code></td><td>see below, required</td><td></td></tr>
          <tr data-h="param.about"><td><code>about</code></td><td>text, at most 300</td><td>Shown to Claude.</td></tr>
          <tr data-h="param.default"><td><code>default</code></td><td>text or number</td><td>Used when Claude leaves
            it out, checked like a given value. Without it the parameter is required.</td></tr>
        </table>
        <table>
          <tr><th>type</th><th>keys</th><th>Claude gives</th><th>the argument gets</th></tr>
          <tr data-h="type.int"><td><code>int</code></td><td><code>min</code>, <code>max</code> (whole
            numbers)</td><td>a whole number, min to max</td><td>the number</td></tr>
          <tr data-h="type.enum"><td><code>enum</code></td><td><code>values</code> (list of texts)</td><td>one of
            the values</td><td>the value</td></tr>
          <tr data-h="type.text"><td><code>text</code></td><td><code>max</code> (1-4000), <code>dash</code>
            (optional, <code>true</code> allows a leading "-")</td><td>a text, at most max characters</td><td>the
            text</td></tr>
          <tr data-h="type.file"><td><code>file</code></td><td><code>dir</code> (absolute path)</td><td>a file name
            relative to dir, without <code>.</code> or <code>..</code></td><td>the file's real path; links
            followed, must stay in dir, no folders</td></tr>
          <tr data-h="type.path"><td><code>path</code></td><td><code>prefixes</code> (list of absolute
            paths)</td><td>an absolute path under one of them</td><td>the path as given; an existing one must
            stay under them after links</td></tr>
        </table>
        <p class="muted">No value may hold control characters, invisible characters or invalid UTF-8.</p>
      </aside>
      <div id="cu-cmds-edit"><pre id="cu-cmds-back" aria-hidden="true"></pre><textarea id="cu-cmds-text"
        spellcheck="false" wrap="off" aria-label="customs.json"></textarea></div>
      <nav id="cu-cmds-nav" aria-label="Commands"><div class="label">Commands</div><ul id="cu-cmds-list"></ul></nav>
    </div>
    <div class="buttons"><button type="button" id="cu-cmds-save" class="plain">Save</button>
      <button type="button" id="cu-cmds-reload" class="refuse">Reload</button>
      <pre id="cu-cmds-msg" hidden></pre></div>
  </details>
</main>
<?php if ($ok): ?><script src="customs.js?v=<?= $v('customs.js') ?>"></script><?php endif; ?>
</body>
</html>
