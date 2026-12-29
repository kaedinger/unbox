<?php
/* Unbox - settings page (Utilities > Unbox). Actions go to include/exec.php. */

require_once __DIR__ . '/include/lib.php';
require_once __DIR__ . '/include/customs.php';
require_once __DIR__ . '/include/customtab-icon.php';

customtab_icon(__DIR__ . '/Unbox.page');   // a Custom Tabs tab of this page gets Unbox's icon

unbox_settle_pending();   // a sandbox added while the page was left
customs_ensure_watchers();   // Customs stays open; a watcher that died is restarted
$cfg    = unbox_cfg();
$img    = unbox_image_info();
$share  = $cfg['SHARE'] ?? '';
$convOn = ($cfg['CONVERSATIONS'] ?? '1') === '1';
$cuAlong = ($cfg['CUSTOMS_ALONG'] ?? '0') === '1';
$convLine = in_array($cfg['CONV_LINE'] ?? '', ['last', 'first', 'reply'], true) ? $cfg['CONV_LINE'] : 'last';
$ready  = $share !== '' && is_dir("/mnt/user/$share");
$shares = unbox_shares();
$pools  = unbox_pools();
$boxes  = unbox_sandboxes();
unbox_ha_retire($boxes);   // host access an older Unbox switched on goes off, once
unbox_rules_sync();        // the Customs rules the sandboxes mount (also done on install)
unbox_rules_templates($boxes);   // ... and their templates mount them, also for a Docker tab update
customs_helpers($boxes);   // the `customs` helper those rules name, in every running sandbox
customs_ha_swap($boxes);   // Claude's own CLAUDE.md: Customs bullets for the host access ones (also done on install)
$outdated = array_column(array_filter($boxes, fn($b) => $b['update']), 'name');
$hi     = unbox_host_info();
// Shares to switch to: empty or holding only sandboxes (share => number of sandboxes).
$usable = array_filter(unbox_usable_shares(), fn($s) => $s !== $share, ARRAY_FILTER_USE_KEY);

$installed = installed();
$version   = $installed['version'];
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
$gb = fn($b) => rtrim(rtrim(number_format($b / 1073741824, 1), '0'), '.') . ' GB';
$num = fn($x) => rtrim(rtrim(number_format($x, 2), '0'), '.');
// "6 GB · 4 CPUs": the collapsed "more" line and the Limits row.
$limits = fn($b) => ($b['memory'] ? $gb($b['memory']) : 'no memory limit') . ' · '
                  . ($b['cpus'] ? $num($b['cpus']) . ($b['cpus'] == 1 ? ' CPU' : ' CPUs') : 'no CPU limit');

// Current settings per sandbox, for the edit form ("6g" / "512m", as typed in Add).
$memStr = fn($b) => $b % 1073741824 === 0 ? ($b / 1073741824) . 'g' : (int)round($b / 1048576) . 'm';
$edit = [];
foreach ($boxes as $b) $edit[$b['name']] = [
    'mem' => $b['memory'] ? $memStr($b['memory']) : '', 'memBytes' => $b['memory'],
    'cpus' => $b['cpus'] ? $num($b['cpus']) : '', 'allow' => $b['allow'], 'cont' => $b['continue'], 'running' => $b['running'],
    'bk' => $b['bk'],
    'dirOk' => unbox_sandbox_dir($b['name'], $b['home'], $b['workspace'], $b['backup']) !== '',
    'share' => unbox_rel(dirname($b['home'], 2)),
];

// Proposed memory for a new sandbox: what is free right now, in whole GB.
$memDef = max(1, (int)floor($hi['mem_avail'] / 1073741824)) . 'g';

$js = [
    'boxes'     => $edit,
    'memTotal'  => $hi['mem_total'],
    'memAvail'  => $hi['mem_avail'],
    'memDef'    => $memDef,
    'cpus'      => $hi['cpus'],
    'committed' => array_sum(array_column($boxes, 'memory')),
    'taken'     => unbox_taken_names(),
    'ready'     => $ready,
    'image'     => $img['present'],
    'convLine'  => $convLine,
    'cuAlong'   => $cuAlong,
    'outdated'  => array_values($outdated),
];
?>
<style>
#unbox { --ub-col: 400px; }
#unbox .ub-head { cursor: pointer; user-select: none; }
#unbox .ub-head .ub-caret { display: inline-block; width: 1em; transition: transform .15s; }
#unbox .ub-head.open .ub-caret { transform: rotate(90deg); }
#unbox dd > * { max-width: var(--ub-col); width: 100%; box-sizing: border-box; overflow-wrap: anywhere; }
#unbox .ub-line { display: flex; flex-wrap: wrap; align-items: center; column-gap: 10px; row-gap: 4px; margin: 2px 0 6px; }
#unbox .ub-line input[type=button] { margin: 0; }
#unbox .ub-line input[type=text], #unbox .ub-line select { margin: 0; flex: 1 1 10em; min-width: 0; }
#unbox .ub-line input.ub-short { flex: 0 0 6em; width: 6em; }
#unbox .ub-right { margin-left: auto !important; }
#unbox input.ub-wide { flex: 1 1 100%; width: 100%; }
/* equal thirds, but never narrower than the label ("Remote Control") */
#unbox input.ub-third { flex: 1 1 0; min-width: fit-content; }
/* the most used buttons, inverted: filled with the button's color, text in the page's color;
   black and white draw the button with a gradient, so the fill is that gradient;
   on hover as every Unraid button. Dark text on the fill looks thinner, and the font has no
   weight above bold: a sharp shadow in the text's color, half a pixel to the right, makes it heavier. */
#unbox input.ub-inv { color: var(--background-color); background: var(--button-text-color); text-shadow: .5px 0 0; }
.Theme--black #unbox input.ub-inv, .Theme--white #unbox input.ub-inv { background: var(--hover-button-background); }
#unbox input.ub-inv:hover { color: var(--hover-button-text-color); background: var(--hover-button-background); }
/* a line without help between lines with help: their closed help still adds the 4px row-gap
   below them (a flex row can't be shorter than 0), so this one gets it too */
#unbox .ub-line.ub-as-help { margin-bottom: 10px; }
#unbox .ub-gap { margin-top: 16px; }
#unbox .ub-gap2 { margin-top: 32px; }
#unbox .ub-lbl { cursor: help; user-select: none; }
#unbox .ub-state { font-weight: bold; }
#unbox .ub-big, #unbox .ub-state, #unbox .ub-cu > span { font-size: large; }
#unbox .ub-cu-open { color: #3c9a3c; font-weight: bold; }
#unbox .ub-cu-wait { color: #e22828; font-weight: bold; }
#unbox .ub-name { font-size: large; text-transform: uppercase; }
/* wide enough for the longest label, "Install Claude" (Unraid: bold, uppercase, letter-spaced) */
#unbox input.ub-btn { width: 150px; min-width: 150px; box-sizing: border-box; }
/* Settings: a button beside a value (Change…, Download) mustn't make its row taller than a
   text row. Equal on both sides: the line centers its items, so the text stays put. */
#ub-sec-settings dd > .ub-line > input.ub-btn.ub-right { margin-top: -3px; margin-bottom: -3px; }
/* every line under "more" as tall as the one with the autostart switch */
/* row-gap 0: a closed help row would otherwise make lines with help taller than those without */
/* align-content: the first row stays on top, so an opened help box doesn't shift the line up */
#unbox .ub-more .ub-line { min-height: 28px; row-gap: 0; margin-bottom: 10px; align-content: flex-start; }
/* the switch floats its parts; keep it from setting the line's height */
#unbox .ub-switch { display: flex; align-items: center; height: 20px; line-height: 20px; }
#unbox .ub-up { color: #3c9a3c; }
#unbox .ub-down { color: #e22828; }
#unbox .ub-muted { opacity: .7; }
#unbox .ub-warn { color: #d48a00; font-weight: bold; }
#unbox .ub-path { font-family: monospace; font-size: .9em; word-break: break-all; }
/* conversation list: a tall dropdown, title bold, first prompt line below, time right */
#unbox .ub-conv { position: relative; margin: 2px 0 6px; }
/* colors as Unraid's own selects (theme variables) */
#unbox .ub-conv-sel { border-bottom: 1px solid var(--input-border-color, #888); cursor: pointer; user-select: none;
  padding: 6px 24px 6px 8px; position: relative; min-height: 2.6em; box-sizing: border-box; }
#unbox .ub-conv-sel:focus { background-color: var(--focus-input-bg-color, transparent); outline: 0; }
#unbox .ub-conv-sel::after { content: '\25BE'; position: absolute; right: 6px; top: 50%; transform: translateY(-50%);
  color: var(--input-border-color, #888); }
#unbox .ub-conv-sel.busy { cursor: progress; opacity: .6; }
#unbox .ub-conv-list { position: absolute; left: 0; right: 0; top: 100%; z-index: 100;
  /* 5 entries, the rest scrolls: an entry is 1.5em + 1.5 × .9em of text, 12px padding, 1px border */
  max-height: calc(5 * (2.85em + 13px)); overflow-y: auto; background-color: var(--mild-background-color, #333); color: var(--text-color, #ddd);
  border: 1px solid var(--input-border-color, #888); border-top: 0; box-shadow: 0 4px 12px rgba(0,0,0,.3); }
#unbox .ub-conv-item { padding: 6px 10px; cursor: pointer; border-bottom: 1px solid rgba(128,128,128,.2); }
#unbox .ub-conv-item:last-child { border-bottom: 0; }
#unbox .ub-conv-item:hover { background-color: var(--hover-table-row-background-color, rgba(128,128,128,.15)); }
#unbox .ub-conv-item.cur { border-left: 3px solid #e68a00; padding-left: 7px; }
/* fixed line heights: a glyph from a fallback font (emoji, ...) must not change the box's height */
#unbox .ub-conv-top { display: flex; gap: 10px; align-items: baseline; height: 1.5em; line-height: 1.5em; overflow: hidden; }
#unbox .ub-conv-first { height: 1.5em; line-height: 1.5em; }
#unbox .ub-conv-top b { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
#unbox .ub-conv-time { flex: 0 0 auto; font-size: .85em; opacity: .7; white-space: nowrap; }
#unbox .ub-conv-first { font-size: .9em; opacity: .75; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
#unbox .ub-more-head { cursor: pointer; user-select: none; opacity: .8; margin: 2px 0 6px; }
#unbox .ub-more { padding-left: 1em; border-left: 2px solid rgba(128,128,128,.3); margin-bottom: 8px; }
#unbox .ub-box + dt { margin-top: 10px; }
#unbox .ub-hint { font-size: .9em; margin: 0 0 3px; }
#unbox .ub-hint:empty { display: none; }
#unbox .ub-hint.err { color: #e22828; }
#unbox .ub-hint.warn { color: #d48a00; }
#unbox dt.ub-has-help { cursor: help; user-select: none; }
#unbox .ub-help {
  overflow: hidden; max-height: 0; opacity: 0; flex-basis: 100%;
  transition: max-height .25s ease, opacity .2s ease, padding .2s ease, margin-top .2s ease, border-color .2s ease;
  background: #fff; color: #111; font-size: .9em; line-height: 1.5;
  border-radius: 4px; border: 1px solid transparent; padding: 0 10px; margin-top: -4px; box-sizing: border-box;
}
#unbox .ub-help.open { opacity: 1; padding: 7px 10px; margin-top: 5px; border-color: #ccc; }
/* Author footer */
.ub-footer { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-top: 24px; font-size: 0.85em; }
.ub-footer-avatar { width: 28px; height: 28px; border-radius: 50%; }
.ub-footer-sep { opacity: 0.35; }
/* Release channel switch, bottom right */
#ub-channel { margin-left: auto; display: flex; align-items: center; gap: .6em; flex-wrap: wrap; }
#ub-channel .ub-ch-v { opacity: .6; }
#ub-channel .ub-ch-v.red-text { opacity: 1; }
#ub-channel .fa-info-circle { cursor: pointer; }
#ub-channel .switch-button-label { white-space: nowrap; font-size: inherit; }
#ub-channel #ub-ch-go { margin: 0; padding: 0 1em; height: auto; min-width: 0; line-height: 1.8; font-size: .9em; }
#ub-msg { white-space: pre-wrap; font-family: monospace; padding: 8px; margin: 8px 0; border-left: 4px solid #888; }
#ub-msg.ok { border-color: #3c9a3c; } #ub-msg.err { border-color: #e22828; }
.sweet-alert .ub-swal { text-align: left; font-size: .95em; line-height: 1.5; }
.sweet-alert .ub-swal textarea { width: 100%; box-sizing: border-box; font-family: monospace; font-size: .85em; margin: 8px 0; }
.sweet-alert .ub-swal input[type=button] { margin: 0 8px 0 0; }
/* a button of its own between the text and OK */
.sweet-alert .ub-swal .ub-swal-btn { margin: 22px 0 10px; text-align: center; }
.sweet-alert .ub-swal .ub-swal-btn input[type=button] { margin: 0; }
.sweet-alert .ub-swal.ub-center { text-align: center; }
</style>
<link type="text/css" rel="stylesheet" href="/webGui/styles/jquery.switchbutton.css">
<script src="/webGui/javascript/jquery.switchbutton.js"></script>

<div id="unbox">
<div id="ub-msg" hidden></div>

<!-- ======================= Sandboxes ======================= -->
<div class="title ub-head" data-sec="boxes"><span class="left"><span class="ub-caret">&#9656;</span> Sandboxes</span></div>
<div class="ub-sec" id="ub-sec-boxes" hidden>
<?php if (!$boxes): ?>
<dl><dt>&nbsp;</dt><dd class="ub-muted"><?= $ready ? 'No sandboxes yet. Add one below.' : 'Choose a share in Settings first, then add a sandbox.' ?></dd></dl>
<?php else: ?>
<dl>
<?php foreach ($boxes as $b): $n = $h($b['name']); $key = $b['key']; ?>
  <dt><b class="ub-name"><?=$n?></b></dt>
  <dd class="ub-box" data-name="<?=$n?>">

  <?php if (!$b['installed']): ?>
    <div class="ub-line">
      <span class="ub-lbl ub-muted" onclick="ubHelp(this)">Claude not set up yet</span>
      <input type="button" class="ub-right ub-btn" value="Install Claude" onclick="ubInstall('<?=$n?>')">
      <div class="ub-help">Opens a terminal in the sandbox for the first start: install Claude Code, log in, accept
        the bypass-permissions warning. Closing the window restarts the sandbox; Claude then runs with Remote Control.
        A stopped sandbox is started first.</div>
    </div>
  <?php elseif ($b['needs_restart']): ?>
    <div class="ub-line">
      <span>Claude is set up, restart to start it</span>
      <input type="button" class="ub-right ub-btn" value="Restart" onclick="ubFinish('<?=$n?>')">
    </div>
  <?php endif; ?>

    <div class="ub-line">
      <span class="ub-lbl ub-state <?= $b['running'] ? 'ub-up' : 'ub-down' ?>" onclick="ubHelp(this)"><?= $b['running'] ? 'running' : (in_array($b['status'], ['exited', 'created'], true) ? 'stopped' : $h($b['status'])) ?></span>
      <input type="button" class="ub-right ub-btn" value="<?= $b['running'] ? 'Stop' : 'Start' ?>" onclick="ubAct(this, '<?= $b['running'] ? 'stop' : 'start' ?>', '<?=$n?>')">
      <div class="ub-help">Stop ends the whole container, Claude included.</div>
    </div>

  <?php if ($b['running'] && $b['installed'] && !$b['needs_restart'] && ($wait = unbox_apply_waiting($b['name']))): ?>
    <div class="ub-line ub-as-help">
      <input type="button" class="ub-wide" value="Restart to apply update" onclick="ubRestartClaude(this, '<?=$n?>')"
        title="<?= $h("Claude hasn't loaded " . (count($wait) > 1 ? 'these' : 'this') . ' yet: ' . implode(', ', $wait)
                    . ". Restarts Claude in the same conversation; the sandbox keeps running.") ?>">
    </div>
  <?php endif; ?>

  <?php if ($key['present']): ?>
    <div class="ub-line">
      <span class="ub-lbl ub-warn" onclick="ubHelp(this)">Root still trusts this sandbox's SSH key</span>
      <input type="button" class="ub-right ub-btn" value="Users › root" onclick="window.open('/Users/UserEdit?name=root', '_blank')">
      <div class="ub-help">Host access is replaced by Customs and the key isn't needed any more. Delete its line
        <?= $key['label'] !== '' ? '(ending in <b>' . $h($key['label']) . '</b>) ' : '' ?>from <b>SSH authorized
        keys</b> in Users › root.</div>
    </div>
  <?php endif; ?>

  <?php if ($b['running']): ?>
    <?php $cu = customs_status($b['name']); ?>
    <div class="ub-line ub-cu">
      <span class="ub-lbl" onclick="ubHelp(this)">Customs:</span>
      <span data-name="<?=$n?>" data-open="<?= $cu['open'] ? '1' : '0' ?>" class="ub-cu-state <?= $cu['pending'] ? 'ub-cu-wait' : ($cu['open'] ? 'ub-cu-open' : '') ?>"><?=
        $cu['pending'] ? $cu['pending'] . ' to declare' : ($cu['open'] ? 'open' : 'closed') ?></span>
      <input type="button" class="ub-right ub-btn" value="<?= $cu['open'] ? 'Close' : 'Open' ?>"
        onclick="ubCustoms('<?=$n?>', '<?= $cu['open'] ? 'close' : 'open' ?>')">
      <div class="ub-help"><b>Open</b>: Claude can declare commands for this server with <code>customs</code>; each
        one waits in the Customs window until you approve or refuse it, and approved ones run as root here. Claude
        stays in bypass mode and gets no other way to the server. <b>Closed</b>: declarations are refused.</div>
    </div>
  <?php endif; ?>

  <?php $claudeOk = $b['running'] && $b['installed'] && !$b['needs_restart']; ?>
  <?php if ($claudeOk): ?>
    <div class="ub-claude" data-name="<?=$n?>" data-state="<?=$h($b['claude'])?>"></div>
    <?php if ($convOn): ?>
    <div class="ub-conv" data-name="<?=$n?>" hidden></div>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($b['running']): ?>
    <div class="ub-line">
      <?php if ($claudeOk): ?>
      <input type="button" class="ub-third ub-inv" value="Terminal" onclick="ubAttach('<?=$n?>')"
        title="Claude's terminal in a window, e.g. for /resume. Closing the window detaches; Ctrl-C or /exit stops Claude.">
      <input type="button" class="ub-third ub-inv" value="Remote Control" onclick="ubRemote('<?=$n?>')">
      <?php endif; ?>
      <input type="button" class="ub-third" value="Customs" onclick="ubCustomsWin('<?=$n?>')"
        title="Declarations to decide, the decided ones and the custom commands, in a window">
    </div>
  <?php endif; ?>

  <?php
    // One folder per sandbox (<share>/<name>/{home,workspace,backup}); otherwise each mount.
    $dirs = array_filter([$b['home'], $b['workspace'], $b['backup']]);
    $base = count(array_unique(array_map('dirname', $dirs))) === 1 ? dirname($b['home']) : '';
    // The folder the Remove dialog may offer to delete: the same check as unbox_remove.
    $rmdir = unbox_sandbox_dir($b['name'], $b['home'], $b['workspace'], $b['backup']);
  ?>
    <div class="ub-more-head" data-sum="<?= $h($limits($b)) ?>">&#9656; <?= $h($limits($b)) ?> · autostart <?= $b['autostart'] ? 'on' : 'off' ?></div>
    <div class="ub-more" hidden>
      <div class="ub-line"><span>Limits:</span> <span><?= $h($limits($b)) ?></span></div>
      <?php if ($b['allow'] !== ''): ?>
      <div class="ub-line"><span>LAN exceptions:</span> <span class="ub-path"><?= $h($b['allow']) ?></span></div>
      <?php endif; ?>
      <div class="ub-line">
        <span>After a restart:</span>
        <span><?= $b['continue'] ? 'Claude continues the conversation' : 'Claude starts a new conversation' ?></span>
      </div>
      <div class="ub-line">
        <span>Backup:</span>
        <span><?= $b['bk']['secrets'] ? 'the whole home' : 'memory, conversations, settings' ?><?= $b['bk']['workspace'] ? ', workspace' : '' ?>
          · last <?= (int)$b['bk']['keep'] ?> kept</span>
      </div>
      <?php if ($b['hostname'] !== $b['name']): ?>
      <div class="ub-line"><span>Remote Control name:</span> <span><?= $h($b['hostname']) ?></span></div>
      <?php endif; ?>
      <?php if ($ready): ?>
      <div class="ub-line">
        <input type="button" class="ub-wide" value="Edit…" onclick="ubEdit('<?=$n?>')"
          title="Name, memory, CPUs and LAN exceptions, in the form below">
      </div>
      <?php endif; ?>
      <div class="ub-line ub-gap">
        <span class="ub-lbl" onclick="ubHelp(this)">Autostart:</span>
        <span class="ub-right ub-switch"><input type="checkbox" class="ub-auto" <?= $b['autostart'] ? 'checked' : '' ?>></span>
        <div class="ub-help">On: starts with the array, same as autostart on the Docker tab.</div>
      </div>
      <div class="ub-line">
        <span class="ub-lbl" onclick="ubHelp(this)">Last backup:</span>
        <span><?= $b['last_backup'] ? date('Y-m-d H:i', $b['last_backup']) : ($b['backup'] ? 'none yet' : 'no backup folder') ?></span>
        <div class="ub-help"><?php if ($b['last_file']): ?>
          <span class="ub-path"><?= $h(unbox_rel($b['last_file'])) ?></span><br>
          <?php endif; ?>
          <?php if ($b['backup']): ?>Daily archives, written by the sandbox itself, so they also hold the files a
          backup of the share can't read: <?= $b['bk']['secrets'] ? 'the whole home, secrets included, except
          the tools in <code>~/.local</code>' : 'Claude\'s memory, conversations and settings (no logins, no keys)' ?><?=
          $b['bk']['workspace'] ? ', and the workspace without dependencies and caches' : '' ?>.
          <?php else: ?>The sandbox has no backup folder, so it writes no backups.<?php endif; ?></div>
      </div>
      <div class="ub-line">
        <span class="ub-lbl" onclick="ubHelp(this)">Location:</span>
        <?php if ($base): ?>
        <span class="ub-path"><?= $h(unbox_rel($base)) ?></span>
        <?php else: ?>
        <span class="ub-path"><?= implode('<br>', array_map(fn($d) => $h(unbox_rel($d)), $dirs)) ?></span>
        <?php endif; ?>
        <div class="ub-help">Sandbox folders:<br>
          <b>home</b>: Claude Code itself, its login, settings, memory and conversations (<code>/home/claude</code> in the sandbox).<br>
          <b>workspace</b>: the projects Claude works on (<code>/workspace</code>).<br>
          <b>backup</b>: the daily archives (<code>/backup</code>).</div>
      </div>
      <div class="ub-line ub-gap">
        <input type="button" class="ub-wide" value="Remove <?=$n?>…" onclick="ubRemove('<?=$n?>', '<?= $h($rmdir ? unbox_rel($rmdir) : '') ?>', <?= $h(json_encode($key['present'] ? $key['label'] : null)) ?>)">
      </div>
    </div>
  </dd>
<?php endforeach; ?>
</dl>
<?php endif; ?>
</div>

<!-- ======================= Add a sandbox ======================= -->
<?php if ($ready): ?>
<div class="title ub-head" data-sec="add"><span class="left"><span class="ub-caret">&#9656;</span> <span id="ub-add-title">Add a sandbox</span></span></div>
<div class="ub-sec" id="ub-sec-add" hidden>
<dl>
  <dt class="ub-has-help" onclick="ubHelp(this)">Name</dt>
  <dd>
    <div class="ub-hint" id="ub-h-name"></div>
    <div class="ub-line"><input type="text" id="ub-name" maxlength="63" placeholder="e.g. playpen" autocomplete="off"></div>
    <div class="ub-help">Name of the container, the sandbox's hostname and its name in Remote Control. Letters,
      digits, <code>-</code>, <code>_</code> and <code>.</code>.</div>
  </dd>

  <dt class="ub-has-help" onclick="ubHelp(this)">Memory</dt>
  <dd>
    <div class="ub-hint" id="ub-h-mem"></div>
    <div class="ub-line"><input type="text" class="ub-short" id="ub-mem" value="<?=$memDef?>" autocomplete="off"></div>
    <div class="ub-help">Upper limit, not reserved. <code>6g</code> or <code>512m</code>. This server:
      <?= $gb($hi['mem_total']) ?> total, <?= $gb($hi['mem_avail']) ?> free. Claude Code needs about 1–2 GB; builds
      and tests more.</div>
  </dd>

  <dt class="ub-has-help" onclick="ubHelp(this)">CPUs</dt>
  <dd>
    <div class="ub-hint" id="ub-h-cpus"></div>
    <div class="ub-line"><input type="text" class="ub-short" id="ub-cpus" value="4" autocomplete="off"></div>
    <div class="ub-help">CPU time limit: <code>4</code> = four cores' worth, <code>0.5</code> = half a core, spread
      over all cores. 0.01 to <?= (int)$hi['cpus'] ?>.</div>
  </dd>

  <dt class="ub-has-help" onclick="ubHelp(this)">LAN exceptions</dt>
  <dd>
    <div class="ub-hint" id="ub-h-allow"></div>
    <div class="ub-line"><input type="text" id="ub-allow" placeholder="e.g. 192.168.1.10:3000" autocomplete="off"></div>
    <div class="ub-help">Allowed LAN targets, space-separated, as <code>IPv4:port</code> or
      <code>IPv4/prefix:port</code> (TCP), e.g. <code>192.168.1.10:3000</code>. Internet is open.</div>
  </dd>

  <dt class="ub-has-help" onclick="ubHelp(this)">Conversation</dt>
  <dd>
    <div class="ub-line"><label><input type="checkbox" id="ub-cont" checked> continue after a restart</label></div>
    <div class="ub-help">On: after a restart (Start/Stop, image update, reboot, crash) Claude continues the last
      conversation. Off: a new conversation each time; old ones stay in the history. Running processes end either
      way. If continuing fails, a new one starts.</div>
  </dd>

  <dt class="ub-has-help" onclick="ubHelp(this)">Backup</dt>
  <dd>
    <div class="ub-hint" id="ub-h-keep"></div>
    <div class="ub-line"><label><input type="checkbox" id="ub-bk-sec"> include secrets</label></div>
    <div class="ub-line"><label><input type="checkbox" id="ub-bk-ws"> also create workspace backup</label></div>
    <div class="ub-line">keep the last <input type="text" class="ub-short" id="ub-bk-keep" value="<?= UNBOX_BK_KEEP ?>" autocomplete="off"> backups</div>
    <div class="ub-help">Daily archives in the sandbox's backup folder, of Claude's memory, conversations and settings.
      The sandbox writes them itself, so they also hold files a backup of the share can't read.<br>
      <b>Include secrets</b>: the whole home instead, so also Claude's login, SSH keys, Git and GitHub credentials
      and any other tokens or passwords stored there. Not included: the tools in <code>~/.local</code>, caches and
      plugin downloads. Whoever can read the backup folder can read the secrets.<br>
      <b>Workspace backup</b>: a second archive of the projects, without dependencies, build output and caches.<br>
      <b>Keep</b>: how many archives of each kind stay, 1 to 9999.<br>
      Needs a current sandbox image.</div>
  </dd>

  <dt>&nbsp;</dt>
  <dd>
    <div class="ub-hint" id="ub-h-save"></div>
    <div class="ub-line">
      <input type="button" id="ub-add" value="Add sandbox" onclick="ubSave()" disabled>
      <input type="button" id="ub-cancel" value="Cancel" onclick="ubCancel()" hidden>
    </div>
  </dd>
</dl>
</div>
<?php endif; ?>

<!-- ======================= Settings ======================= -->
<div class="title ub-head" data-sec="settings"><span class="left"><span class="ub-caret">&#9656;</span> Settings</span></div>
<div class="ub-sec" id="ub-sec-settings" hidden>
<dl>
  <dt class="ub-has-help" onclick="ubHelp(this)">Image</dt>
  <dd>
    <div class="ub-line">
      <?php if ($img['present']): ?>
      <span>unbox-sandbox <?= $img['version'] !== '' ? 'v' . $h($img['version']) : '' ?> <span class="ub-muted">· <?= $gb($img['size']) ?></span></span>
      <?php else: ?>
      <span class="ub-muted">not downloaded yet</span>
      <input type="button" class="ub-right ub-btn" value="Download" onclick="ubPull()">
      <?php endif; ?>
    </div>
    <div class="ub-help"><span class="ub-path"><?= $h($img['image']) ?></span>, the image new sandboxes are made from. Adding a sandbox downloads it if needed. Sandboxes with a newer image show up under Updates.</div>
  </dd>
  <?php if ($outdated): ?>
  <dt class="ub-has-help" onclick="ubHelp(this)">Updates</dt>
  <dd>
    <div class="ub-line">
      <span class="ub-warn"><?= $h(implode(', ', $outdated)) ?></span>
      <input type="button" class="ub-right ub-btn" value="Update all" onclick="ubUpdateAll()">
    </div>
    <div class="ub-help">A newer sandbox image is available for these sandboxes. Update all downloads it and recreates
      them with the same folders and settings, in Unraid's Docker dialog.</div>
  </dd>
  <?php endif; ?>
  <dt class="ub-has-help" onclick="ubHelp(this)">Share</dt>
  <dd>
    <?php if ($ready): ?>
    <div class="ub-line"><span class="ub-path"><?=$h($share)?></span>
      <input type="button" class="ub-right ub-btn" value="Change…" onclick="$('#ub-share-form').prop('hidden', false); $(this).remove()"></div>
    <?php endif; ?>
    <div class="ub-help">Location for new sandboxes</div>
    <div id="ub-share-form" <?= $ready ? 'hidden' : '' ?>>
      <div class="ub-hint" id="ub-h-share"></div>
      <div class="ub-line ub-gap"><label><input type="radio" name="ub-mode" value="new" checked> Create a new share</label></div>
      <div class="ub-line" style="padding-left:1.6em; flex-wrap:nowrap">
        <input type="text" id="ub-newshare" value="<?= $ready ? '' : 'claude-sandbox' ?>" maxlength="40" placeholder="share name">
        <span>on</span>
        <select id="ub-pool" style="flex:0 0 auto; width:auto; min-width:9em"><?php foreach ($pools as $p) echo '<option>' . $h($p) . '</option>'; ?>
          <option value="">array</option></select>
      </div>
      <div class="ub-line ub-gap2"><label><input type="radio" name="ub-mode" value="existing" <?= $usable ? '' : 'disabled' ?>>
        Use an existing share</label></div>
      <div class="ub-line" style="padding-left:1.6em">
        <?php if ($usable): ?>
        <select id="ub-share"><?php foreach ($usable as $s => $n)
          echo '<option value="' . $h($s) . '">' . $h($s) . ' (' . ($n ? $n . ($n === 1 ? ' sandbox' : ' sandboxes') : 'empty') . ')</option>'; ?></select>
        <?php else: ?>
        <span class="ub-muted">There's no share that is empty or holds sandboxes.</span>
        <?php endif; ?>
      </div>
      <!-- not labelled "Apply": Unraid disables those until a form field changes -->
      <div class="ub-line ub-gap2"><input type="button" class="ub-btn" id="ub-setup" value="Create share" onclick="ubSetup()"></div>
    </div>
  </dd>
  <dt class="ub-has-help" onclick="ubHelp(this)">Conversation switch</dt>
  <dd>
    <div class="ub-line"><span class="ub-switch"><input type="checkbox" id="ub-convs" <?= $convOn ? 'checked' : '' ?>></span></div>
    <div class="ub-help">A list per sandbox to switch Claude's conversation. Choosing one restarts Claude in it, so
      Remote Control follows; whatever Claude is doing stops. Needs an up-to-date sandbox image.</div>
  </dd>
  <?php if ($convOn): ?>
  <dt class="ub-has-help" onclick="ubHelp(this)">Conversation hint</dt>
  <dd>
    <div class="ub-line">
      <select id="ub-conv-line">
        <?php foreach (['last' => 'Last prompt', 'first' => 'First prompt', 'reply' => 'Claude\'s last reply'] as $v => $l)
          echo '<option value="' . $v . '"' . ($v === $convLine ? ' selected' : '') . '>' . $l . '</option>'; ?>
      </select></div>
    <div class="ub-help">The line under each conversation's title. Commands like <code>/compact</code> don't count as prompts.</div>
  </dd>
  <?php endif; ?>
  <dt class="ub-has-help" onclick="ubHelp(this)">Customs window auto-open</dt>
  <dd>
    <div class="ub-line"><span class="ub-switch"><input type="checkbox" id="ub-cu-along" <?= $cuAlong ? 'checked' : '' ?>></span></div>
    <div class="ub-help">Terminal and Remote Control also open the sandbox's Customs window, if Customs is open and
      the window isn't. Needs pop-ups allowed for this page.</div>
  </dd>
</dl>
</div>

<div class="ub-footer">
  Made with ♥ by
  <img src="https://github.com/kaedinger.png" alt="kaedinger" class="ub-footer-avatar">
  <a href="https://kaedinger.de" target="_blank" rel="noopener">kaedinger</a>
  <span class="ub-footer-sep">·</span>
  <a href="<?= UNBOX_REPO ?>" target="_blank" rel="noopener">GitHub / Issues</a>
  <span class="ub-footer-sep">·</span>
  <a href="https://forums.unraid.net/topic/201489-plugin-unbox-a-sandboxed-claude-code-for-unraid/" target="_blank" rel="noopener">Support forum</a>
  <span class="ub-footer-sep">·</span>
  <a href="https://github.com/sponsors/kaedinger" target="_blank" rel="noopener">Sponsor ♥ - THANK YOU</a>
  <span class="ub-footer-sep">·</span>
  <a href="https://www.paypal.com/donate/?hosted_button_id=D6BD4J5QKM79U" target="_blank" rel="noopener">Donate ♥ - THANK YOU</a>
  <div id="ub-channel" title="Installed: Unbox v<?= $h($version) ?>">
    <input type="checkbox" id="ub-ch-switch">
    <button type="button" id="ub-ch-go" disabled>Switch</button>
  </div>
</div>
</div>

<script>
// Release channel switch: STABLE vX (i) [switch] BETA vY (i) [Switch/Update] - as in Unwake
(function () {
  var CH  = '/plugins/unbox/include/channel.php';
  var ins = <?= json_encode($installed) ?>;
  var dat = null;
  var sw  = $('#ub-ch-switch'), go = $('#ub-ch-go');

  function base(v) { return String(v).replace(/-beta$/, ''); }
  function newer(ch) { return !!(dat && dat[ch]) && base(dat[ch].version) > base(ins.version); }
  function label(name, ch) {
    var v = (dat && dat[ch]) ? dat[ch].version : (ch === ins.channel ? ins.version : 'unknown');
    var info = (dat && dat[ch])
      ? " <i class='fa fa-info-circle fa-fw blue-text' title='Release Notes' onclick=\"event.stopPropagation();openChanges('showchanges " + dat[ch].notes + "','Release Notes')\"></i>"
      : '';
    return name + " <span class='ub-ch-v" + (newer(ch) ? " red-text" : "") + "'>v" + $('<i>').text(v).html() + "</span>" + info;
  }
  function target() { return sw.is(':checked') ? 'beta' : 'stable'; }
  function render() {
    sw.switchButton('option', 'off_label', label('STABLE', 'stable'));
    sw.switchButton('option', 'on_label',  label('BETA', 'beta'));
    var t = target(), own = t === ins.channel, upd = own && newer(t);
    go.text(upd ? 'Update' : 'Switch').prop('disabled', !dat || !dat[t] || (own && !upd));
  }
  function load(refresh) {
    $.get(CH, { action: 'versions', refresh: refresh ? 1 : 0 }, function (d) {
      dat = d; ins = d.installed; render();
    }, 'json').fail(function () { dat = null; render(); });
  }
  function note(t) {
    var v = dat[t].version;
    return "This installs <b>v" + $('<i>').text(v).html() + "</b> now.<br><br>" +
      (t === 'beta'
        ? "From then on, the Plugins page offers beta versions as updates. Betas get new features first, but are tested less than stable releases and aren't part of the Community Applications review.<br><br>"
        : "From then on, the Plugins page only offers stable releases as updates." +
          (base(ins.version) > v ? " <b>This is a downgrade.</b>" : "") + "<br><br>") +
      "Sandboxes and settings stay as they are. Switching back is possible at any time.";
  }
  go.click(function () {
    var t = target();
    if (!dat || !dat[t]) return;
    if (t === ins.channel) {
      if (newer(t)) openPlugin('plugin install ' + dat[t].url, 'Update Unbox', 'unbox', 'ubChannelDone');
      return;
    }
    swal({ title: 'Switch to the ' + t + ' channel?', text: note(t), html: true, type: 'warning',
           showCancelButton: true, confirmButtonText: 'Switch', cancelButtonText: 'Cancel' }, function (ok) {
      if (!ok) return;
      setTimeout(function () {
        openPlugin('plugin install ' + dat[t].url + ' forced', 'Switch Unbox to the ' + t + ' channel', 'unbox', 'ubChannelDone');
      }, 300);
    });
  });
  window.ubChannelDone = function () {
    $.post(CH, { action: 'check' }).always(function () { location.reload(); });
  };
  sw.switchButton({ labels_placement: 'both', checked: ins.channel === 'beta', clear: false,
                    off_label: label('STABLE', 'stable'), on_label: label('BETA', 'beta') });
  sw.change(render);
  load(0);
})();
</script>

<script>
(function () {
  var EXEC = '/plugins/unbox/include/exec.php';
  var UB = <?= json_encode($js) ?>;

  // ---------- plumbing ----------
  function esc(s) { return $('<div>').text(String(s)).html(); }
  function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) {} return null; }

  // Result of an action: Unraid's dialog, or a box at the top if it's missing.
  function say(title, text, ok, then) {
    if (typeof swal === 'function') {
      swal({ title: title, text: text ? '<pre class="ub-swal" style="white-space:pre-wrap">' + esc(text) + '</pre>' : '',
             html: true, type: ok ? 'success' : 'error' }, function () { then && then(); });
    } else {
      $('#ub-msg').text(title + (text ? '\n' + text : '')).removeClass('ok err').addClass(ok ? 'ok' : 'err').prop('hidden', false);
      then && setTimeout(then, 1500);
    }
  }
  function post(data, done) {
    data.csrf_token = csrf_token;
    var btns = $('#unbox input[type=button]').not(':disabled');
    btns.prop('disabled', true);
    return $.post(EXEC, data, null, 'json')
      .done(function (r) { done ? done(r) : say(r.ok ? 'Done' : 'That didn\'t work', r.message, r.ok, r.ok ? reload : null); })
      .fail(function (x) { say('Error', x.status + ' ' + x.statusText, false); })
      .always(function () { btns.prop('disabled', false); validate(); });
  }
  function reload() { location.reload(); }

  // ---------- folding and help ----------
  var DEF = { boxes: true, add: true, settings: true };
  function setSec(sec, open) {
    $('.ub-head[data-sec=' + sec + ']').toggleClass('open', open);
    $('#ub-sec-' + sec).prop('hidden', !open);
  }
  $('#unbox .ub-head').each(function () {
    var sec = $(this).data('sec'), s = store('unbox.sec.' + sec);
    setSec(sec, s === null ? DEF[sec] : s === '1');
  }).on('click', function () {
    var sec = $(this).data('sec'), open = !$(this).hasClass('open');
    setSec(sec, open);
    store('unbox.sec.' + sec, open ? '1' : '0');
  });
  if (!UB.ready || !UB.image || UB.outdated.length) setSec('settings', true);
  if (!Object.keys(UB.boxes).length) setSec('add', true);

  window.ubHelp = function (el) {
    var help = el.tagName === 'DT' ? $(el).nextAll('dd').first().children('.ub-help')[0]
                                   : $(el).closest('.ub-line').children('.ub-help')[0];
    if (!help) return;
    if (help.classList.contains('open')) {
      help.style.maxHeight = help.scrollHeight + 'px'; help.offsetHeight;
      help.style.maxHeight = ''; help.classList.remove('open');
    } else {
      help.style.maxHeight = (help.scrollHeight + 16) + 'px'; help.classList.add('open');
      setTimeout(function () { if (help.classList.contains('open')) help.style.maxHeight = 'none'; }, 260);
    }
  };

  // ---------- add a sandbox: checks while typing ----------
  function gb(b) { return (Math.round(b / 107374182.4) / 10) + ' GB'; }
  function memBytes(s) {
    var m = /^([0-9]+(?:\.[0-9]+)?)([kmg]?)$/i.exec(s.trim());   // a plain number is GB
    return m ? m[1] * { k: 1024, m: 1048576, g: 1073741824 }[m[2].toLowerCase() || 'g'] : 0;
  }
  function allowOk(e) {
    var m = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?:\/(\d{1,2}))?:(\d{1,5})$/.exec(e);
    if (!m) return false;
    for (var i = 1; i <= 4; i++) if (+m[i] > 255) return false;
    if (m[5] !== undefined && +m[5] > 32) return false;
    return +m[6] >= 1 && +m[6] <= 65535;
  }
  function hint(id, text, cls) { $('#ub-h-' + id).text(text || '').removeClass('err warn').addClass(cls || ''); }

  // The form adds a sandbox, or edits EDIT (a sandbox's name) after "Edit…".
  var EDIT = null;
  function allowList() { return $('#ub-allow').val().trim().split(/\s+/).filter(Boolean).join(' '); }
  function backupForm() {
    return { workspace: $('#ub-bk-ws').prop('checked'), secrets: $('#ub-bk-sec').prop('checked'), keep: +$('#ub-bk-keep').val().trim() };
  }
  function setBackupForm(bk) {
    $('#ub-bk-ws').prop('checked', bk.workspace); $('#ub-bk-sec').prop('checked', bk.secrets); $('#ub-bk-keep').val(bk.keep);
  }
  var BK_DEFAULT = { workspace: false, secrets: false, keep: <?= UNBOX_BK_KEEP ?> };
  // 'none', 'live' (memory/CPUs, nothing restarts) or 'recreate' (name, LAN exceptions, conversation, backups)
  function editKind() {
    var b = UB.boxes[EDIT], bk = backupForm();
    if ($('#ub-name').val().trim() !== EDIT || allowList() !== b.allow || $('#ub-cont').prop('checked') !== b.cont
        || bk.workspace !== b.bk.workspace || bk.secrets !== b.bk.secrets || bk.keep !== b.bk.keep) return 'recreate';
    if (memBytes($('#ub-mem').val()) !== b.memBytes || +$('#ub-cpus').val().trim() !== +b.cpus) return 'live';
    return 'none';
  }

  // The recreated container already has the form's setting.
  function restartsIn() { return $('#ub-cont').prop('checked') ? 'and continues the conversation' : 'in a new conversation'; }

  function validate() {
    if (!$('#ub-add').length) return;
    var ok = true, box = EDIT ? UB.boxes[EDIT] : null;

    var name = $('#ub-name').val().trim();
    if (!name) { hint('name', ''); ok = false; }
    else if (!/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/.test(name)) { hint('name', 'Letters, digits, "-", "_" and "." only, starting with a letter or digit.', 'err'); ok = false; }
    else if (name !== EDIT && UB.taken.indexOf(name) >= 0) { hint('name', 'A container or Docker template named ' + name + ' already exists.', 'err'); ok = false; }
    else if (EDIT && name !== EDIT && box.running) { hint('name', 'Stop ' + EDIT + ' first: a sandbox is only renamed while it\'s stopped.', 'err'); ok = false; }
    else if (EDIT && name !== EDIT && !box.dirOk) { hint('name', EDIT + '\'s folders aren\'t in one folder of its own, so it can\'t be renamed.', 'err'); ok = false; }
    else hint('name', '');

    var ms = $('#ub-mem').val().trim(), mem = memBytes(ms), committed = UB.committed - (box ? box.memBytes : 0);
    if (!ms) { hint('mem', ''); ok = false; }
    else if (!mem) { hint('mem', 'A number, in GB (6 or 6g) or MB (512m).', 'err'); ok = false; }
    else if (mem < 512 * 1048576) { hint('mem', 'At least 512m.', 'err'); ok = false; }
    else if (UB.memTotal && mem > UB.memTotal) { hint('mem', 'More than this server has (' + gb(UB.memTotal) + ').', 'err'); ok = false; }
    else if (UB.memTotal && committed + mem > UB.memTotal)
      hint('mem', 'Together with the other sandboxes\' limits (' + gb(committed) + ') that\'s more than this server\'s ' + gb(UB.memTotal) + '. OK as long as they don\'t all use it at once.', 'warn');
    else if (UB.memAvail && mem > UB.memAvail && !(box && mem <= box.memBytes))
      hint('mem', 'Only ' + gb(UB.memAvail) + ' are free right now. If the sandbox uses it all, other things run short.', 'warn');
    else hint('mem', '');

    var cs = $('#ub-cpus').val().trim();
    if (!cs) { hint('cpus', ''); ok = false; }
    else if (!/^[0-9]+(\.[0-9]{1,2})?$/.test(cs) || +cs < 0.01 || +cs > UB.cpus) { hint('cpus', '0.01 to ' + UB.cpus + ', at most two decimals.', 'err'); ok = false; }
    else hint('cpus', '');

    var bad = $('#ub-allow').val().trim().split(/\s+/).filter(function (e) { return e && !allowOk(e); });
    if (bad.length) { hint('allow', 'Not IPv4:port or IPv4/prefix:port: ' + bad.join(' '), 'err'); ok = false; }
    else hint('allow', '');

    if (!/^[1-9][0-9]{0,3}$/.test($('#ub-bk-keep').val().trim())) { hint('keep', 'A number from 1 to 9999.', 'err'); ok = false; }
    else if ($('#ub-bk-sec').prop('checked')) hint('keep', 'Secrets in the archives: whoever can read the backup folder can read them.', 'warn');
    else hint('keep', '');

    // Editing: say what saving does before it's done.
    if (EDIT) {
      var kind = ok ? editKind() : '', newName = name !== EDIT;
      if (kind === 'none') { hint('save', 'Nothing changed yet.'); ok = false; }
      else if (kind === 'live') hint('save', 'Memory and CPUs change right away; nothing restarts.');
      else if (kind === 'recreate')
        hint('save', box.running
          ? 'The container is recreated with the same folders: Claude restarts ' + restartsIn() + ' and everything running in the sandbox ends.'
          : 'The container is recreated with the same folders' + (newName ? ', its folder becomes ' + box.share + '/' + name + ', and it is started.' : '.'),
          box.running ? 'warn' : '');
      else hint('save', '');
    }

    $('#ub-add').prop('disabled', !ok);
  }
  // "6" means 6g: the unit is added once the field is left (and before saving).
  function memUnit() { var f = $('#ub-mem'), v = f.val().trim(); if (/^[0-9]+(\.[0-9]+)?$/.test(v)) f.val(v + 'g'); }
  $('#ub-mem').on('change', memUnit);
  $('#ub-name, #ub-mem, #ub-cpus, #ub-allow, #ub-cont, #ub-bk-ws, #ub-bk-sec, #ub-bk-keep').on('input change', validate);
  validate();

  window.ubEdit = function (name) {
    var b = UB.boxes[name];
    EDIT = name;
    $('#ub-name').val(name); $('#ub-mem').val(b.mem); $('#ub-cpus').val(b.cpus); $('#ub-allow').val(b.allow); $('#ub-cont').prop('checked', b.cont);
    setBackupForm(b.bk);
    $('#ub-add-title').text('Edit ' + name.toUpperCase());
    $('#ub-add').val('Save changes'); $('#ub-cancel').prop('hidden', false);
    setSec('add', true);
    validate();
    $('html, body').animate({ scrollTop: $('.ub-head[data-sec=add]').offset().top - 60 }, 200);
  };
  // called by Unraid once the Docker dialog is closed and its command has ended
  window.ubAddDone = function (name) {
    post({ action: 'created', name: name }, function (r) {
      if (r.ok) { store('unbox.sec.boxes', '1'); reload(); }  // the Docker dialog said it already
      else say('Not added', r.message, false, reload);
    });
  };
  window.ubPull = function () { openDocker('unbox_pull', 'Download the sandbox image', 'unbox', 'ubPullDone'); };
  window.ubPullDone = reload;

  // Update all: scripts/unbox_update finds the sandboxes itself; this only asks first.
  window.ubUpdateAll = function () {
    var n = UB.outdated.length, names = UB.outdated.map(esc).join(', ');
    swal({ title: 'Update ' + (n === 1 ? names : n + ' sandboxes') + '?', type: 'warning', html: true, showCancelButton: true,
           confirmButtonText: 'Update', closeOnConfirm: true,
           text: '<div class="ub-swal ub-center">' + (n === 1 ? 'It is' : names + ' are') + ' recreated with the new image and the'
               + ' same folders: Claude restarts (and continues its conversation where that\'s set) and everything'
               + ' running in the sandbox ends.</div>' },
      function (yes) {
        if (yes) setTimeout(function () { openDocker('unbox_update', 'Update sandboxes', 'unbox', 'ubUpdateDone'); }, 300);
      });
  };
  window.ubUpdateDone = reload;

  window.ubCancel = function () {
    EDIT = null;
    $('#ub-name').val(''); $('#ub-mem').val(UB.memDef); $('#ub-cpus').val('4'); $('#ub-allow').val(''); $('#ub-cont').prop('checked', true);
    setBackupForm(BK_DEFAULT);
    $('#ub-add-title').text('Add a sandbox');
    $('#ub-add').val('Add sandbox'); $('#ub-cancel').prop('hidden', true);
    hint('save', '');
    validate();
  };

  window.ubSave = function () {
    memUnit();
    var data = { name: $('#ub-name').val().trim(), allow: allowList(),
                 memory: $('#ub-mem').val().trim(), cpus: $('#ub-cpus').val().trim(),
                 continue: $('#ub-cont').prop('checked') ? '1' : '0',
                 backup_ws: $('#ub-bk-ws').prop('checked') ? '1' : '0', backup_secrets: $('#ub-bk-sec').prop('checked') ? '1' : '0',
                 backup_keep: $('#ub-bk-keep').val().trim() };
    if (!EDIT) {
      $('#ub-add').val('Adding…');
      // prepared here; scripts/unbox_add pulls the image, creates and starts it in Unraid's Docker dialog
      return post($.extend(data, { action: 'create' }), function (r) {
        $('#ub-add').val('Add sandbox');
        if (!r.ok) return say('Not added', r.message, false);
        openDocker('unbox_add ' + r.message, 'Add sandbox ' + esc(r.message), r.message, 'ubAddDone');
      });
    }
    var old = EDIT, box = UB.boxes[old];
    var go = function () {
      $('#ub-add').val('Saving…');
      post($.extend({}, data, { action: 'edit', name: old, new: data.name }), function (r) {
        $('#ub-add').val('Save changes');
        if (!r.ok) return say('Not changed', r.message, false);
        if (data.name !== old) {   // the details' open/closed state moves with the name
          var m = store('unbox.more.' + old);
          if (m !== null) store('unbox.more.' + data.name, m);
        }
        say('Saved', r.message, true, reload);
      });
    };
    if (editKind() !== 'recreate' || !box.running) return go();
    swal({ title: 'Recreate ' + esc(old) + '?', type: 'warning', html: true, showCancelButton: true,
           confirmButtonText: 'Recreate', closeOnConfirm: false,
           text: '<div class="ub-swal ub-center">Claude restarts ' + restartsIn()
               + ($('#ub-cont').prop('checked') ? '' : ' (the old one stays in its history)')
               + ' and everything running in the sandbox ends.'
               + ' The folders stay as they are.</div>' },
      function (yes) { if (yes) go(); });
  };

  // ---------- settings ----------
  $('input[name=ub-mode]').on('change', function () {
    $('#ub-setup').val(this.value === 'new' ? 'Create share' : 'Use this share');
  });
  window.ubSetup = function () {
    var mode = $('input[name=ub-mode]:checked').val();
    var share = mode === 'new' ? $('#ub-newshare').val().trim() : $('#ub-share').val();
    // Unraid's rules for new share names
    if (mode === 'new' && (!/^[A-Za-z][A-Za-z0-9._-]{0,39}$/.test(share) || /\.$/.test(share))) {
      $('#ub-h-share').text('Share name: letters, digits, "-", "_" and ".", starting with a letter, not ending with ".".').addClass('err');
      return;
    }
    $('#ub-h-share').text('');
    post({ action: 'setup', mode: mode, share: share, pool: $('#ub-pool').val() }, function (r) {
      if (!r.ok || mode !== 'new' || typeof swal !== 'function') return say(r.ok ? 'Done' : 'That didn\'t work', r.message, r.ok, r.ok ? reload : null);
      // New share: its Unraid settings (export, security, ...) are one click away.
      swal({ title: 'Done', type: 'success', html: true, confirmButtonText: 'OK',
             text: '<div class="ub-swal ub-center"><p>' + esc(r.message) + '</p>'
               + '<div class="ub-swal-btn"><input type="button" value="Edit share ' + esc(share) + '" onclick="window.open(\'/Shares/Share?name='
               + encodeURIComponent(share) + '\', \'_blank\')"></div></div>' }, reload);
    });
  };

  // ---------- sandbox actions ----------
  // Start/stop: the row shows it; a dialog only if it fails.
  window.ubAct = function (btn, a, name) {
    $(btn).closest('.ub-line').find('.ub-state').removeClass('ub-up ub-down').text(a === 'start' ? 'starting…' : 'stopping…');
    post({ action: a, name: name }, function (r) { r.ok ? reload() : say('That didn\'t work', r.message, false, reload); });
  };

  // "more" per sandbox: collapsed it shows limits and autostart, open "Details"; remembered.
  function setMore(head, open) {
    head.next('.ub-more').prop('hidden', !open);
    var auto = head.next('.ub-more').find('.ub-auto').prop('checked');
    head.text(open ? '▾ Details' : '▸ ' + head.data('sum') + ' · autostart ' + (auto ? 'on' : 'off'));
  }
  $('#unbox .ub-more-head').each(function () {
    setMore($(this), store('unbox.more.' + $(this).closest('.ub-box').data('name')) === '1');
  }).on('click', function () {
    var head = $(this), open = head.next('.ub-more').prop('hidden');
    setMore(head, open);
    store('unbox.more.' + head.closest('.ub-box').data('name'), open ? '1' : '0');
  });

  // Autostart: Unraid's switch, same as on the Docker tab.
  if ($.fn.switchButton) $('#unbox .ub-auto').switchButton({ labels_placement: 'right', on_label: 'On', off_label: 'Off' });
  $('#unbox .ub-auto').on('change', function () {
    var cb = this, name = $(cb).closest('.ub-box').data('name');
    $.post(EXEC, { action: 'autostart', name: name, on: cb.checked ? '1' : '0', csrf_token: csrf_token }, null, 'json')
      .done(function (r) { if (!r.ok) say('Autostart', r.message, false, reload); })
      .fail(function (x) { say('Autostart', x.status + ' ' + x.statusText, false, reload); });
  });
  window.ubFinish = function (name) { post({ action: 'finish', name: name }); };

  // Restart to apply update: Claude restarts in its conversation; a working Claude asks first.
  window.ubRestartClaude = function (btn, name, force) {
    var label = btn.value;
    btn.value = 'Restarting…';
    post({ action: 'restart_claude', name: name, force: force ? '1' : '0' }, function (r) {
      btn.value = label;
      if (!r.ok && r.message === 'busy') {
        swal({ title: 'Claude is working', type: 'warning', html: true, showCancelButton: true, confirmButtonText: 'Restart anyway',
               text: '<div class="ub-swal ub-center">Restarting stops what it\'s doing.</div>' },
          function (yes) { if (yes) setTimeout(function () { ubRestartClaude(btn, name, true); }, 150); });
        return;
      }
      say(r.ok ? 'Done' : 'Claude not restarted', r.message, r.ok, r.ok ? reload : null);
    });
  };

  window.ubInstall = function (name) {
    var w = window.open('', 'unbox-' + name, 'width=1100,height=760');
    post({ action: 'terminal', name: name }, function (r) {
      if (!r.ok) { if (w) w.close(); say('Can\'t open the terminal', r.message, false); return; }
      if (!w) { say('Pop-up blocked', 'Allow pop-ups for this page and try again.', false); return; }
      setTimeout(function () { w.location = r.message; w.focus(); }, 300);
      var t = setInterval(function () {
        if (!w.closed) return;
        clearInterval(t);
        post({ action: 'finish', name: name }, function (f) {
          if (/not set up/.test(f.message)) reload();
          else say(f.ok ? 'Claude is starting' : 'Restart failed', f.message, f.ok, reload);
        });
      }, 1000);
    });
  };

  window.ubAttach = function (name) {
    var w = window.open('', 'unbox-' + name + '-claude', 'width=1100,height=760');
    if (w) customsAlong(name);   // after the terminal: it gets the click's pop-up, and the focus below
    post({ action: 'attach', name: name }, function (r) {
      if (!r.ok) { if (w) w.close(); say('Can\'t open the terminal', r.message, false); return; }
      if (!w) { say('Pop-up blocked', 'Allow pop-ups for this page and try again.', false); return; }
      setTimeout(function () { w.location = r.message; w.focus(); }, 300);
    });
  };

  // Claude's state per running sandbox: shown at load, then checked every 15 s in place.
  function claudeShow(el, st) {
    var name = $(el).attr('data-name');
    $(el).attr('data-shown', st).html(
      st === 'prompt' ? '<div class="ub-line ub-warn">Claude is waiting for an answer in its terminal</div>'
      : st === 'norc' ? '<div class="ub-line"><span class="ub-warn">Remote Control isn\'t connected</span>'
                      + '<input type="button" class="ub-right ub-btn" value="Restart RC" onclick="ubRcStart(\'' + name + '\')"></div>'
      : st === 'login' ? loginLine(name, 'Claude is logged out')
      : /^ends:\d+$/.test(st) ? loginLine(name, 'Claude\'s login expires in ' + st.slice(5) + (st === 'ends:1' ? ' day' : ' days'))
      : '');
  }
  function loginLine(name, text) {
    return '<div class="ub-line"><span class="ub-warn">' + text + '</span>'
         + '<input type="button" class="ub-right ub-btn" value="Log in" onclick="ubLogin(\'' + name + '\')"></div>';
  }
  $('.ub-claude').each(function () { claudeShow(this, $(this).attr('data-state')); });
  if ($('.ub-claude').length) setInterval(function () {
    if (document.hidden) return;
    $.post(EXEC, { action: 'list' }, null, 'json').done(function (r) {
      if (!r.ok) return;
      $.each(r.sandboxes, function (_, b) {
        var el = $('.ub-claude').filter(function () { return $(this).attr('data-name') === b.name; })[0];
        if (el && $(el).attr('data-shown') !== (b.claude || '')) claudeShow(el, b.claude || '');
      });
    });
  }, 15000);

  window.ubRcStart = function (name) {
    post({ action: 'rcstart', name: name }, function (r) {
      say(r.ok ? 'Remote Control' : 'Remote Control not started', r.message, r.ok, reload);
    });
  };

  // Log in: Claude's sign-in link and a field for the code; whatever fails ends in the terminal.
  // The terminal opens from the OK click: a window opened later is blocked as a pop-up.
  // Unraid's warning for the external link replaces the dialog (one at a time): while Claude
  // waits for the code, coming back to this tab, or Log in again, shows it again.
  var login = null;   // {name, url} while Claude waits for the code
  function loginTerminal(name, why) {
    say('Finish the login in the terminal', why + '\nOK opens the terminal.', false, function () { ubAttach(name); });
  }
  function loginDialog() {
    var name = login.name;
    swal({ title: 'Log in ' + esc(name), type: 'input', html: true, showCancelButton: true, closeOnConfirm: false,
           confirmButtonText: 'Log in', inputPlaceholder: 'Code',
           text: '<div class="ub-swal">1. Sign in on <a href="' + esc(login.url) + '" target="_blank" rel="noopener">this page</a>.'
               + '<br>2. Paste the code it shows.</div>' },
      function (code) {
        if (code === false) { login = null; $.post(EXEC, { action: 'login_cancel', name: name, csrf_token: csrf_token }); return; }
        if (!$.trim(code)) { swal.showInputError('Paste the code from the sign-in page.'); return false; }
        login = null;
        post({ action: 'login_code', name: name, code: code }, function (c) {
          if (c.ok) say('Logged in', c.message, true, reload); else loginTerminal(name, c.message);
        });
      });
  }
  function loginAgain() {
    if (login && !document.hidden) setTimeout(function () {
      if (login && !$('.sweet-alert').is(':visible')) loginDialog();
    }, 300);
  }
  $(window).on('focus', loginAgain);
  $(document).on('visibilitychange', loginAgain);
  window.ubLogin = function (name) {
    if (login && login.name === name) { loginDialog(); return; }
    post({ action: 'login', name: name }, function (r) {
      if (!r.ok) { loginTerminal(name, r.message); return; }
      login = { name: name, url: r.message };
      loginDialog();
    });
  };

  window.ubRemote = function (name) {
    var w = window.open('about:blank', '_blank');
    if (w) customsAlong(name);
    post({ action: 'rc', name: name }, function (r) {
      var url = r.ok && /^https:\/\/claude\.ai\/code\//.test(r.message) ? r.message : 'https://claude.ai/code';
      if (w) { w.location = url; w.focus(); } else window.open(url, '_blank');
    });
  };

  window.ubRemove = function (name, dir, keyLabel) {
    // Removed: if root still trusts the sandbox's key, say which line to delete in Users › root.
    var removed = function (data) {
      if (keyLabel === null || keyLabel === undefined) return post(data);
      post(data, function (r) {
        if (!r.ok || typeof swal !== 'function') return say(r.ok ? 'Done' : 'That didn\'t work', r.message, r.ok, r.ok ? reload : null);
        swal({ title: 'Done', type: 'success', html: true, confirmButtonText: 'OK',
               text: '<div class="ub-swal">' + esc(r.message)
                 + '<p>Don\'t forget to remove the SSH key: Remove its line'
                 + (keyLabel ? ' (ending in <b>' + esc(keyLabel) + '</b>)' : '')
                 + ' from <b>SSH authorized keys</b> in Users › root.</p>'
                 + '<input type="button" value="Open Users › root" onclick="window.open(\'/Users/UserEdit?name=root\', \'_blank\')">'
                 + '</div>' }, reload);
      });
    };
    swal({ title: 'Remove ' + esc(name) + '?', type: 'warning', html: true, showCancelButton: true,
           confirmButtonText: 'Remove', closeOnConfirm: false,
           text: '<div class="ub-swal ub-center">The container and its Docker template will be removed.'
               + (dir ? '<br><br><label><input type="checkbox" id="ub-deldata"> also remove the folder '
                 + '<span class="ub-path">' + esc(dir) + '</span></label>' : '')
               + '</div>' },
      function (yes) {
        if (!yes) return;
        if (!$('#ub-deldata').is(':checked')) return removed({ action: 'remove', name: name, delete_data: '0' });
        setTimeout(function () {
          swal({ title: 'Delete ' + esc(name) + '\'s data for good?', type: 'error', html: true, showCancelButton: true,
                 confirmButtonText: 'Delete everything', closeOnConfirm: false,
                 text: '<div class="ub-swal ub-center"><span class="ub-path">' + esc(dir) + '</span> is deleted: its workspace with'
                     + ' all projects, its home with Claude\'s login, memory and conversations, and its backups.'
                     + ' This can\'t be undone.</div>' },
            function (sure) { if (sure) removed({ action: 'remove', name: name, delete_data: '1' }); });
        }, 150);
      });
  };

  // ---------- Customs ----------
  function customsUrl(name) { return '/plugins/unbox/Customs.php?name=' + encodeURIComponent(name); }
  window.ubCustomsWin = function (name) {
    var w = window.open(customsUrl(name), 'unbox-customs-' + name, 'width=1100,height=800');
    if (!w) say('Pop-up blocked', 'Allow pop-ups for this page and try again.', false); else w.focus();
  };
  // Settings › Customs window auto-open: Terminal and Remote Control also open the Customs window, if
  // Customs is open and the window isn't (an open one is found by its name and left as it is).
  // A second window from one click needs pop-ups allowed for this page.
  function customsAlong(name) {
    if (!UB.cuAlong) return;
    var st = $('.ub-cu-state').filter(function () { return $(this).attr('data-name') === name; });
    if (st.attr('data-open') !== '1') return;
    var w = window.open('', 'unbox-customs-' + name, 'width=1100,height=800');
    if (!w) say('Customs window blocked', 'Allow pop-ups for this page to open the Customs window too.', false);
    else if (w.location.href === 'about:blank') w.location = customsUrl(name);
  }
  // opening also opens the window: on the click itself, or pop-up blockers stop it
  // the "N to declare" next to each Customs line, kept current
  function customsShow(r) {
    $('.ub-cu-state').each(function () {
      var s = r.status[$(this).attr('data-name')];
      if (!s) return;
      $(this).attr('data-open', s.open ? '1' : '0')
        .text(s.pending ? s.pending + ' to declare' : s.open ? 'open' : 'closed')
        .toggleClass('ub-cu-wait', s.pending > 0).toggleClass('ub-cu-open', s.open && !s.pending);
    });
  }
  if ($('.ub-cu-state').length) setInterval(function () {
    if (document.hidden) return;
    var names = $('.ub-cu-state').map(function () { return $(this).attr('data-name'); }).get();
    $.post(EXEC, { action: 'customs_counts', names: names }, null, 'json').done(function (r) { if (r.ok) customsShow(r); });
  }, 5000);

  window.ubCustoms = function (name, act) {
    var w = act === 'open' ? window.open('', 'unbox-customs-' + name, 'width=1100,height=800') : null;
    post({ action: 'customs', name: name, do: act }, function (r) {
      if (!r.ok) { if (w) w.close(); return say('Customs', r.message, false, reload); }
      if (w) w.location = customsUrl(name);
      reload();
    });
  };

  // ---------- conversations, fetched per running sandbox ----------
  // Choosing one switches at once (Claude restarts in it); only a working Claude asks first.
  if ($.fn.switchButton) $('#ub-convs').switchButton({ labels_placement: 'right', on_label: 'On', off_label: 'Off' });
  $('#ub-convs').on('change', function () {
    $.post(EXEC, { action: 'convs_on', on: this.checked ? '1' : '0', csrf_token: csrf_token }, null, 'json').always(reload);
  });
  if ($.fn.switchButton) $('#ub-cu-along').switchButton({ labels_placement: 'right', on_label: 'On', off_label: 'Off' });
  $('#ub-cu-along').on('change', function () {
    UB.cuAlong = this.checked;
    $.post(EXEC, { action: 'customs_along', on: this.checked ? '1' : '0', csrf_token: csrf_token }, null, 'json');
  });
  $('#ub-conv-line').on('change', function () {
    UB.convLine = this.value;
    $.post(EXEC, { action: 'convs_line', line: this.value, csrf_token: csrf_token }, null, 'json');
    $('#unbox .ub-conv').each(function () { convLoad(this); });
  });

  function convTime(t) {
    var d = new Date(t * 1000), now = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; };
    var hm = p(d.getHours()) + ':' + p(d.getMinutes());
    return d.toDateString() === now.toDateString() ? hm
      : d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + hm;
  }
  function convItem(c) {
    // no title yet (Claude names a conversation after a while; /rename does it at once)
    var title = c.title ? esc(c.title) : '<span class="ub-muted">' + (c.first ? 'No title' : 'New conversation') + '</span>';
    var line = c[UB.convLine] || '';
    return '<div class="ub-conv-top"><b>' + title + '</b><span class="ub-conv-time">' + esc(convTime(c.time)) + '</span></div>'
         + '<div class="ub-conv-first">' + esc(line) + '</div>';
  }
  function convRender(el, r) {
    el = $(el);
    if (!r.ok || !r.supported) {
      el.html(r.ok ? '<div class="ub-line ub-muted">Conversation switching needs an up-to-date sandbox image.</div>' : '')
        .prop('hidden', !r.ok);
      return;
    }
    var cur = r.list.filter(function (c) { return c.current; })[0];
    var sel = $('<div class="ub-conv-sel" tabindex="0">').html(cur ? convItem(cur) : '<span class="ub-muted">Choose a conversation</span>');
    var list = $('<div class="ub-conv-list" hidden>');
    $.each(r.list, function (_, c) {
      $('<div class="ub-conv-item">').toggleClass('cur', c.current).html(convItem(c)).attr('title', c[UB.convLine] || '')
        .on('click', function (e) { e.stopPropagation(); list.prop('hidden', true); if (!c.current) convSwitch(el, c, r.busy); })
        .appendTo(list);
    });
    if (!r.list.length) list.append('<div class="ub-conv-item ub-muted">No conversations yet</div>');
    sel.on('click keydown', function (e) {
      if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
      e.preventDefault(); e.stopPropagation();
      if (sel.hasClass('busy')) return;
      var open = list.prop('hidden');
      $('#unbox .ub-conv-list').prop('hidden', true);
      list.prop('hidden', !open);
      if (open) convLoad(el, true);   // fresh list while it's open
    });
    el.empty().append(sel, list).prop('hidden', false);
  }
  // keep: re-render only the list, so an open dropdown stays open
  function convLoad(el, keep) {
    $.post(EXEC, { action: 'convs', name: $(el).attr('data-name'), csrf_token: csrf_token }, null, 'json').done(function (r) {
      var open = keep && !$(el).find('.ub-conv-list').prop('hidden');
      convRender(el, r);
      if (open) $(el).find('.ub-conv-list').prop('hidden', false);
    });
  }
  function convSwitch(el, c, busy) {
    var go = function () {
      var sel = $(el).find('.ub-conv-sel').addClass('busy').html(convItem(c) + '<div class="ub-conv-first">switching…</div>');
      $.post(EXEC, { action: 'switch', name: $(el).attr('data-name'), id: c.id, csrf_token: csrf_token }, null, 'json')
        .done(function (r) { if (!r.ok) say('Conversation not switched', r.message, false); convLoad(el); })
        .fail(function (x) { say('Conversation not switched', x.status + ' ' + x.statusText, false); convLoad(el); });
    };
    if (!busy) return go();
    swal({ title: 'Claude is working', type: 'warning', html: true, showCancelButton: true, confirmButtonText: 'Switch anyway',
           text: '<div class="ub-swal ub-center">Switching restarts Claude and stops what it\'s doing.</div>' },
      function (yes) { if (yes) go(); });
  }
  $(document).on('click', function () { $('#unbox .ub-conv-list').prop('hidden', true); });
  $(document).on('keydown', function (e) { if (e.key === 'Escape') $('#unbox .ub-conv-list').prop('hidden', true); });
  $('#unbox .ub-conv').each(function () { convLoad(this); });
  // follows switches made elsewhere (/clear, /resume, a restart); not while open or switching
  if ($('#unbox .ub-conv').length) setInterval(function () {
    if (document.hidden) return;
    $('#unbox .ub-conv').each(function () {
      if ($(this).find('.ub-conv-list').prop('hidden') !== false && !$(this).find('.ub-conv-sel.busy').length) convLoad(this);
    });
  }, 15000);
})();
</script>
