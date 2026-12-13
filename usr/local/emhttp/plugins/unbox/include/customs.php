<?php
/* Unbox Customs - Claude in a sandbox declares what it wants done on the server; the
 * user approves or refuses each declaration in the Customs window; Unbox carries out
 * what was approved, as root, outside the sandbox.
 *
 * Transport: Claude's helper (customs-helper.sh) writes ~/.customs/in/<id>.json. The
 * watcher fetches that folder with `docker cp` (symlinks come out as symlinks and are
 * dropped; nothing is read through the host side of the home mount) and snapshots each
 * declaration into CUSTOMS_STAGE/<name>/<id>/. The window shows the snapshot and
 * approving runs that snapshot, never a fresh read from the sandbox. Answers go back
 * with `docker cp` as a tar stream Unbox builds (owner 99:100); docker resolves
 * symlinks in the sandbox inside the destination folder, so nothing lands outside it.
 *
 * Commands run without a shell (proc_open with an argument list), with argv[0]
 * resolved here and a fixed environment: Unraid's PHP has "." first in PATH.
 *
 * CLI (started by Unbox, as root):
 *   php customs.php watch <name>      the watcher for one sandbox, while Customs is open
 *   php customs.php run <name> <id>   carries out one approved declaration
 */

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/customs-commands.php';
// the server's timezone for the log, also when run from the command line (as local_prepend.php does)
date_default_timezone_set(substr((string)@readlink('/etc/localtime'), 20) ?: 'UTC');

const CUSTOMS_RUN        = '/var/run/unbox/customs';   // <name>/open, <name>/watch.pid
const CUSTOMS_STAGE       = '/tmp/unbox-customs';       // <name>/<id>/request.json, state.json
const CUSTOMS_LOG         = '/var/log/unbox-customs.log';
const CUSTOMS_PATH        = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
const CUSTOMS_HOME        = '/home/claude';
const CUSTOMS_ID          = '/^[0-9a-z][0-9a-z-]{0,47}$/';
const CUSTOMS_MAX_REQ     = 262144;    // one declaration
const CUSTOMS_MAX_INBOX   = 8388608;   // the whole in/ folder, as fetched
const CUSTOMS_MAX_PENDING = 20;
const CUSTOMS_MAX_OUT     = 1048576;   // stdout and stderr, each
const CUSTOMS_MAX_SCRIPT  = 262144;    // a script shown in full
const CUSTOMS_MAX_PUT     = 67108864;  // a file to put
const CUSTOMS_MAX_STAGE   = 268435456; // all files waiting, together (/tmp is RAM)
const CUSTOMS_MAX_SHOW    = 2097152;   // text or diff shown in the window
const CUSTOMS_KEEP        = 7 * 86400; // finished declarations kept this long
const CUSTOMS_MAX_ENTRIES = 5000;      // members of an archive or a folder to get
const CUSTOMS_MAX_MEMBER  = 262144;    // one member's text or diff shown
// Paths that hold secrets or the server's configuration: a get of them is flagged.
const CUSTOMS_SENSITIVE   = '#^/boot/config(/|$)|^/etc/(shadow|gshadow|passwd|sudoers)|^/root(/|$)|^/var/local/emhttp(/|$)'
                          . '|/\.ssh(/|$)|/id_(rsa|dsa|ecdsa|ed25519)[^/]*$|\.(key|pem|p12|pfx|kdbx)$|docker\.cfg$|/\.env$'
                          . '|/[^/]*(secret|passw|credential|token)[^/]*$#i';
const CUSTOMS_URL         = '/plugins/unbox/Customs.php?name=';
const CUSTOMS_WINDOW      = 6;         // the window counts as open this long after its last list (it lists every 2 s while shown)
const CUSTOMS_WAIT        = 110;       // the helper's wait for an answer, if a declaration doesn't say

// ---------- state ----------

function customs_dir($name)          { return CUSTOMS_RUN . "/$name"; }
function customs_stage($name, $id)   { return CUSTOMS_STAGE . "/$name/$id"; }
function customs_is_open($name)      { return is_file(customs_dir($name) . '/open'); }

function customs_log($name, $id, $event, array $more = []) {
    $line = json_encode(['t' => date('c'), 'sandbox' => $name, 'id' => $id, 'event' => $event] + $more,
                        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    @file_put_contents(CUSTOMS_LOG, $line . "\n", FILE_APPEND | LOCK_EX);
}

// The sandbox, if $name is one.
function customs_sandbox($name) {
    if (!unbox_valid_name($name)) return null;
    $c = unbox_inspect($name);
    return $c && unbox_is_sandbox($c) ? $c : null;
}

function customs_read($file) {
    $j = json_decode((string)@file_get_contents($file), true);
    return is_array($j) ? $j : null;
}

function customs_write($file, array $data) {
    $tmp = "$file.tmp";
    file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    chmod($tmp, 0600);
    rename($tmp, $file);
}

// Changes a declaration's state under a lock; $fn gets the state and returns the new
// one, or null to leave it as it is. Returns the state afterwards.
function customs_state($name, $id, ?callable $fn = null) {
    $dir = customs_stage($name, $id);
    if (!is_dir($dir)) return null;
    $lock = fopen("$dir/lock", 'c');
    flock($lock, LOCK_EX);
    $st = customs_read("$dir/state.json");
    if ($fn && $st) {
        $new = $fn($st);
        if (is_array($new)) { customs_write("$dir/state.json", $new); $st = $new; }
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $st;
}

// ---------- files into the sandbox ----------

// Writes files below /home/claude (or $dest) in the sandbox with docker cp, from a tar
// stream built here: $files = [relative path => [content, mode]]. Only the listed files
// go in the stream (plus the folders given in $dirs), never "." - that would change the
// home folder itself.
function customs_put($name, array $files, array $dirs = [], $dest = CUSTOMS_HOME, $owner = '99:100') {
    $t = sys_get_temp_dir() . '/unbox-customs-put-' . bin2hex(random_bytes(6));
    mkdir($t, 0700);
    $list = [];
    foreach ($dirs as $d => $mode) { @mkdir("$t/$d", $mode, true); chmod("$t/$d", $mode); $list[] = $d; }
    foreach ($files as $rel => [$content, $mode]) {
        @mkdir(dirname("$t/$rel"), 0700, true);
        file_put_contents("$t/$rel", $content);
        chmod("$t/$rel", $mode);
        if (!in_array(strtok($rel, '/'), $list, true)) $list[] = $rel;
    }
    [$uid, $gid] = explode(':', $owner);
    $args = implode(' ', array_map('escapeshellarg', array_values(array_unique($list))));
    [$rc, $out] = unbox_sh('tar -C ' . escapeshellarg($t) . " --owner=$uid --group=$gid --numeric-owner -cf - -- $args"
        . ' | docker cp - ' . escapeshellarg("$name:$dest"));
    unbox_sh('rm -rf ' . escapeshellarg($t));
    return [$rc === 0, $out];
}

// The answer to a declaration, as ~/.customs/out/<id>.json. Only if out/ is a real
// folder (checked without following links): docker would otherwise create root-owned
// folders that Claude can't remove.
function customs_answer($name, $id, array $answer) {
    $c = customs_sandbox($name);
    $home = $c ? unbox_mount($c, CUSTOMS_HOME) : '';
    if ($home === '' || is_link("$home/.customs") || is_link("$home/.customs/out") || !is_dir("$home/.customs/out")) {
        customs_log($name, $id, 'answer-failed', ['reason' => '~/.customs/out is not a folder']);
        return false;
    }
    $json = json_encode(['id' => $id] + $answer, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    [$ok] = customs_put($name, [".customs/out/$id.json" => [$json, 0600]]);
    if (!$ok) customs_log($name, $id, 'answer-failed', ['reason' => 'docker cp']);
    return $ok;
}

// ---------- open / close ----------

function customs_status($name) {
    $pending = 0;
    foreach (glob(CUSTOMS_STAGE . "/$name/*/state.json") ?: [] as $f)
        if ((customs_read($f)['state'] ?? '') === 'pending') $pending++;
    return ['open' => customs_is_open($name), 'watching' => customs_watcher_alive($name), 'pending' => $pending];
}

function customs_switch($name, $do) {
    $c = customs_sandbox($name);
    if (!$c) return [false, "$name is not a sandbox."];
    if ($do === 'open') {
        @mkdir(customs_dir($name), 0700, true);
        touch(customs_dir($name) . '/open');
        [$ok, $out] = customs_deliver($name, 'open');
        if (!$ok) { @unlink(customs_dir($name) . '/open'); return [false, "Customs couldn't set up $name:\n$out"]; }
        customs_start_watcher($name);
        customs_log($name, '', 'opened');
        return [true, "Customs is open for $name."];
    }
    if ($do === 'close') {
        @unlink(customs_dir($name) . '/open');
        customs_stop_watcher($name);
        foreach (glob(CUSTOMS_STAGE . "/$name/*", GLOB_ONLYDIR) ?: [] as $d) {
            $id = basename($d);
            $st = customs_state($name, $id, fn($s) => $s['state'] === 'pending'
                ? ['state' => 'refused', 'note' => 'Customs was closed.', 'decided' => time()] + $s : null);
            if (($st['note'] ?? '') === 'Customs was closed.' && ($st['answered'] ?? 0) === 0) {
                customs_drop_file($name, $id);
                customs_reply($name, $id, ['status' => 'refused', 'note' => 'Customs was closed.']);
            }
        }
        customs_deliver($name, 'closed');
        customs_log($name, '', 'closed');
        return [true, "Customs is closed for $name."];
    }
    return [false, 'Unknown action.'];
}

// Puts the state into the sandbox's home, with the helper and its README when Customs
// opens or $helper says so, and the rules into the managed CLAUDE.md where they aren't
// mounted (root-owned: Claude can read but not change it).
function customs_deliver($name, $state, $helper = false) {
    $files = [".customs/state" => ["$state\n", 0644]];
    if ($state === 'open' || $helper) {
        $files['.customs/customs']   = [file_get_contents(__DIR__ . '/customs-helper.sh'), 0755];
        $files['.customs/README.md'] = [file_get_contents(__DIR__ . '/customs-README.md'), 0644];
        $files['.local/bin/customs'] = [file_get_contents(__DIR__ . '/customs-helper.sh'), 0755];
        $files['.customs/COMMANDS.md'] = [customs_commands_md($name), 0644];
    }
    $r = customs_put($name, $files, ['.customs' => 0700, '.customs/in' => 0700, '.customs/out' => 0700]);
    // A sandbox recreated since Unbox mounts the rules has them already (read-only);
    // older ones get a copy until their next recreate. A changed copy waits for Claude's
    // restart.
    $rules = file_get_contents(__DIR__ . '/customs-CLAUDE.md');
    if ($r[0] && ($state === 'open' || $helper) && !unbox_rules_mounted(unbox_inspect($name) ?: [])
        && customs_read_file($name, UNBOX_RULES_IN) !== $rules
        && customs_put($name, ['CLAUDE.md' => [$rules, 0644]], [], dirname(UNBOX_RULES_IN), '0:0')[0])
        unbox_apply_note($name, UNBOX_APPLY_RULES);
    return $r;
}

// The helper in every running sandbox, also where Customs was never opened (the mounted
// rules name `customs`), and after a plugin update: once per container and version of
// the helper and the rules.
function customs_helpers($boxes) {
    $v = md5(file_get_contents(__DIR__ . '/customs-helper.sh') . file_get_contents(__DIR__ . '/customs-README.md')
             . file_get_contents(__DIR__ . '/customs-CLAUDE.md'));
    foreach ($boxes as $b) {
        if (!$b['running'] || $b['id'] === '') continue;
        $m = customs_dir($b['name']) . '/helper';
        if (@file_get_contents($m) === "{$b['id']} $v") continue;
        if (customs_deliver($b['name'], customs_is_open($b['name']) ? 'open' : 'closed', true)[0]) {
            @mkdir(dirname($m), 0700, true);
            file_put_contents($m, "{$b['id']} $v");
        }
    }
}

// ---------- the host access rules in Claude's own CLAUDE.md ----------

// The image's ~/.claude/CLAUDE.md describes host access in two bullets; Unbox swaps them
// for its Customs bullets (customs-CLAUDE-home.md) and keeps them, with what it put in,
// in ~/.customs/host-access.json for the restore on removal. Read and written with
// `docker cp` (works on stopped sandboxes): symlinks stay in the sandbox.
const CUSTOMS_HA_RULES = '/^- Host access:.*\n(?:[ \t]+\S.*\n)*(?:- When host access is switched on or off.*\n(?:[ \t]+\S.*\n)*)?/m';
const CUSTOMS_HA_SAVED = '.customs/host-access.json';

// A regular file in the sandbox ($path absolute), null if missing, not a file or over 256 KB.
function customs_read_file($name, $path) {
    $t = sys_get_temp_dir() . '/unbox-customs-read-' . bin2hex(random_bytes(6));
    mkdir($t, 0700);
    unbox_sh('docker cp ' . escapeshellarg("$name:$path") . ' - 2>/dev/null | head -c 1048576 | tar -C '
             . escapeshellarg($t) . ' --no-same-owner -xf - 2>/dev/null');
    $f = "$t/" . basename($path);
    $text = is_file($f) && !is_link($f) && filesize($f) <= 262144 ? file_get_contents($f) : null;
    unbox_sh('rm -rf ' . escapeshellarg($t));
    return $text === false ? null : $text;
}

// The same, below the sandbox's home.
function customs_home_read($name, $rel) { return customs_read_file($name, CUSTOMS_HOME . "/$rel"); }

function customs_ha_saved($name) {
    $s = json_decode(customs_home_read($name, CUSTOMS_HA_SAVED) ?? '', true);
    return is_array($s) && is_string($s['original'] ?? null) && is_string($s['ours'] ?? null) && $s['ours'] !== '' ? $s : null;
}

// Swapped in every sandbox, or brought up to this plugin version's bullets. Checked again
// only when the file or the bullets change (stat from the host side, nothing read there).
function customs_ha_swap($boxes) {
    $ours = (string)@file_get_contents(__DIR__ . '/customs-CLAUDE-home.md');
    if ($ours === '') return;
    foreach ($boxes as $b) {
        if ($b['home'] === '' || $b['id'] === '' || is_link("{$b['home']}/.claude")) continue;
        $key = function () use ($b, $ours) {
            $st = @lstat("{$b['home']}/.claude/CLAUDE.md");
            return "{$b['id']} " . md5($ours) . ($st ? " {$st['ino']} {$st['mtime']} {$st['size']}" : ' none');
        };
        $m = customs_dir($b['name']) . '/ha-rules';
        if (@file_get_contents($m) === $key()) continue;
        $text = customs_home_read($b['name'], '.claude/CLAUDE.md');
        $saved = $text === null ? null : customs_ha_saved($b['name']);
        $new = null;
        if ($saved && ($at = strpos($text, $saved['ours'])) !== false) {
            if ($saved['ours'] !== $ours) $new = substr_replace($text, $ours, $at, strlen($saved['ours']));
        } elseif ($text !== null && preg_match(CUSTOMS_HA_RULES, $text, $hit, PREG_OFFSET_CAPTURE)) {
            $saved = ['original' => $hit[0][0]];
            $new = substr_replace($text, $ours, $hit[0][1], strlen($hit[0][0]));
        }
        if ($new !== null) {
            $saved['ours'] = $ours;
            $json = json_encode($saved, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT) . "\n";
            if (!customs_put($b['name'], ['.claude/CLAUDE.md' => [$new, 0644], CUSTOMS_HA_SAVED => [$json, 0600]],
                             ['.customs' => 0700])[0]) continue;
            clearstatcache();
            unbox_apply_note($b['name'], UNBOX_APPLY_CLAUDEMD);
        }
        @mkdir(dirname($m), 0700, true);
        file_put_contents($m, $key());
    }
}

// Unbox's removal: the original bullets back where Unbox's are; a file whose Customs
// bullets were changed is left as it is.
function customs_ha_restore($boxes) {
    foreach ($boxes as $b) {
        if (!($saved = customs_ha_saved($b['name']))) continue;
        $text = customs_home_read($b['name'], '.claude/CLAUDE.md');
        if ($text === null || ($at = strpos($text, $saved['ours'])) === false) continue;
        customs_put($b['name'], ['.claude/CLAUDE.md' => [substr_replace($text, $saved['original'], $at, strlen($saved['ours'])), 0644]]);
    }
}

// ---------- the watcher ----------

function customs_watcher_alive($name) {
    $pid = (int)@file_get_contents(customs_dir($name) . '/watch.pid');
    if ($pid <= 1 || !posix_kill($pid, 0)) return false;
    $cmd = str_replace("\0", ' ', (string)@file_get_contents("/proc/$pid/cmdline"));
    return str_contains($cmd, 'customs.php watch ' . $name);
}

function customs_start_watcher($name) {
    if (customs_watcher_alive($name)) return;
    exec('setsid php ' . escapeshellarg(__FILE__) . ' watch ' . escapeshellarg($name) . ' >/dev/null 2>&1 &');
}

function customs_stop_watcher($name) {
    $pid = (int)@file_get_contents(customs_dir($name) . '/watch.pid');
    if (customs_watcher_alive($name)) posix_kill($pid, 15);
}

// Unbox's removal: every open Customs is closed (pending declarations refused, watchers
// stopped, the sandboxes' helpers told it's closed).
function customs_close_all() {
    foreach (glob(CUSTOMS_RUN . '/*/open') ?: [] as $f) {
        $name = basename(dirname($f));
        customs_switch($name, 'close');
        @unlink($f);
        customs_stop_watcher($name);
    }
}

// Restarts the watchers of open Customs that died (called when Unbox's page loads).
function customs_ensure_watchers() {
    foreach (glob(CUSTOMS_RUN . '/*/open') ?: [] as $f) customs_start_watcher(basename(dirname($f)));
}

function customs_watch($name) {
    if (!customs_sandbox($name)) exit(1);
    @mkdir(customs_dir($name), 0700, true);
    $lock = fopen(customs_dir($name) . '/watch.lock', 'c');
    if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);     // one watcher per sandbox
    file_put_contents(customs_dir($name) . '/watch.pid', getmypid());
    $n = 0;
    while (customs_is_open($name)) {
        customs_poll($name, $n === 0);
        customs_notify_due($name);
        if ($n++ % 900 === 0) customs_cleanup($name);  // about every 30 minutes
        sleep(2);
    }
}

// Every id the watcher has taken (a declaration, a batch, an invalid one) gets a marker in
// <stage>/<name>/.seen, so it's taken exactly once: Claude's helper deletes its file in
// ~/.customs/in only when it sees the receipt, and a stage folder can be gone (a batch has
// none of its own, Remove deletes them).
function customs_seen($name, $id, $mark = false) {
    $d = CUSTOMS_STAGE . "/$name/.seen";
    if (!$mark) return is_file("$d/$id");
    @mkdir($d, 0700, true);
    touch("$d/$id");
    return true;
}

// Fetches ~/.customs/in, snapshots every new declaration, answers invalid ones at once.
// $first: the watcher's first pass. A declaration already there was made before it ran
// (Customs is closed, or was restarting): it's answered, not shown.
function customs_poll($name, $first = false) {
    $c = customs_sandbox($name);
    if (!$c || empty($c['State']['Running'])) return;
    $t = sys_get_temp_dir() . '/unbox-customs-in-' . bin2hex(random_bytes(6));
    mkdir($t, 0700);
    try {
        // a folder that's too big is cut short; tar then reads what is complete
        unbox_sh('docker cp ' . escapeshellarg("$name:" . CUSTOMS_HOME . '/.customs/in') . ' - | head -c '
            . (CUSTOMS_MAX_INBOX + 1) . ' > ' . escapeshellarg("$t/in.tar"));
        if (!is_file("$t/in.tar") || filesize("$t/in.tar") === 0) return;
        [, $names] = unbox_sh('tar -tf ' . escapeshellarg("$t/in.tar"));
        $want = [];
        foreach (explode("\n", $names) as $m)
            if (preg_match('#^in/([0-9a-z][0-9a-z-]{0,47})\.json$#', $m, $x)
                && !customs_seen($name, $x[1]) && !is_dir(customs_stage($name, $x[1])))
                $want[$x[1]] = $m;
        if (!$want) return;
        if ($first) {
            foreach (array_keys($want) as $id) {
                customs_seen($name, $id, true);
                customs_log($name, $id, 'not-taken', ['message' => 'there before the watcher started']);
                customs_answer($name, $id, ['status' => 'invalid', 'message' => 'Customs was closed or restarting when this '
                    . 'was declared, so the user never saw it. Declare it again if it is still needed.']);
            }
            return;
        }
        mkdir("$t/x", 0700);
        unbox_sh('tar -xf ' . escapeshellarg("$t/in.tar") . ' -C ' . escapeshellarg("$t/x")
            . ' --no-same-owner --no-same-permissions -- ' . implode(' ', array_map('escapeshellarg', $want)));
        $pending = customs_status($name)['pending'];
        $acks = [];
        foreach ($want as $id => $m) {
            customs_seen($name, $id, true);
            $f = "$t/x/$m";
            $err = null;
            // a symlink (or anything else that isn't a plain file) is never read
            if (is_link($f) || !is_file($f)) $err = 'The declaration is not a regular file.';
            elseif (filesize($f) > CUSTOMS_MAX_REQ) $err = 'The declaration is larger than 256 KB.';
            elseif ($pending >= CUSTOMS_MAX_PENDING) $err = 'Too many declarations are waiting (20); wait for the user.';
            $req = $err ? null : customs_validate(json_decode((string)file_get_contents($f), true), $err);
            if ($req && $req['type'] === 'batch') {
                if (strlen($id) > 44) $err = 'The id is too long for a batch.';
                elseif ($pending + count($req['items']) > CUSTOMS_MAX_PENDING) $err = 'Too many declarations would wait (20); wait for the user.';
                if ($err) customs_take($name, $id, null, $err);
                else foreach ($req['items'] as $i => $one)
                    if (customs_take($name, "$id-" . ($i + 1), $one, null,
                                     ['batch' => $id, 'n' => $i + 1, 'of' => count($req['items']), 'batch_why' => $req['why']])) $pending++;
            } elseif (customs_take($name, $id, $req, $err)) $pending++;
            // "auto": approved in advance, nobody is asked
            $auto = !empty(customs_state($name, $id)['auto']);
            $acks[".customs/out/$id.ack"] = [$auto ? "auto\n" : "received\n", 0600];
        }
        if ($acks) customs_put($name, $acks);
    } finally {
        unbox_sh('rm -rf ' . escapeshellarg($t));
    }
}

// Stages one declaration for the user ($batch: its place in a batch). One that can't work
// is answered right away and never reaches the user; a custom command with "auto" and an
// always-approved run start right away. Returns whether it waits for the user.
function customs_take($name, $id, $req, $err, ?array $batch = null) {
    $dir = customs_stage($name, $id);
    @mkdir(CUSTOMS_STAGE . "/$name", 0700, true);
    if (!@mkdir($dir, 0700)) return false;
    $batch ??= [];
    $invalid = function ($err) use ($name, $id, $dir, $batch) {
        customs_drop_file($name, $id);
        customs_write("$dir/state.json", ['state' => 'invalid', 'message' => $err, 'at' => time(), 'answered' => 0] + $batch);
        customs_log($name, $id, 'invalid', ['message' => $err]);
        customs_reply($name, $id, ['status' => 'invalid', 'message' => $err]);
        return false;
    };
    if ($err) return $invalid($err);
    if ($batch) $req['batch_why'] = $batch['batch_why'];
    $auto = null;
    if ($req['type'] === 'put') {
        // the snapshot: the file is fetched now, and only this copy is ever shown or written
        $err = customs_fetch($name, $req['src'], "$dir/file");
        if ($err) return $invalid($err);
        $req['view'] = customs_view_put($req, "$dir/file");
        if ($req['view']['error']) return $invalid($req['view']['error'] . ' Nothing was written.');
        $log = ['src' => $req['src'], 'dst' => $req['dst'], 'bytes' => $req['view']['size'], 'sha256' => $req['view']['sha256']];
    } elseif ($req['type'] === 'get') {
        // the snapshot: read now, and only this copy is ever shown or handed over
        [$err, $req['view']] = customs_snap_get($req, $dir);
        if ($err) return $invalid($err . ' Nothing was copied.');
        $log = ['src' => $req['src'], 'real' => $req['view']['real'], 'dst' => $req['dst'], 'bytes' => $req['view']['size'],
                'entries' => $req['view']['count'], 'sensitive' => count($req['view']['sensitive'])];
    } elseif ($req['type'] === 'cmd') {
        [$err, $req] = customs_cmd_expand($name, $req);
        if ($err) return $invalid($err);
        $req['view'] = ['steps' => array_map('customs_view', $req['steps'])];
        $log = ['name' => $req['name'], 'values' => $req['values'], 'steps' => array_column($req['steps'], 'argv'),
                'programs' => array_column($req['view']['steps'], 'sha256', 'real')];
        if ($req['auto']) {
            if (customs_cmds_hold()) $req['view']['held'] = true;   // a failed save: ask anyway
            else $auto = 'custom';
        }
    } else {
        $req['view'] = customs_view($req);
        $log = ['argv' => $req['argv'], 'cwd' => $req['cwd'], 'program' => $req['view']['real'], 'sha256' => $req['view']['sha256']];
        if (customs_approved_match($name, $req)) $auto = 'always';
    }
    customs_write("$dir/request.json", $req);
    customs_write("$dir/state.json", ['state' => 'pending', 'at' => time(), 'answered' => 0, 'wait' => $req['wait'] ?? CUSTOMS_WAIT] + $batch);
    customs_log($name, $id, 'declared', ['type' => $req['type'], 'why' => $req['why']] + $batch + $log);
    if (!$auto) return true;
    // approved without a click: by the custom command's "auto", or as always approved
    customs_state($name, $id, fn($s) => ['state' => 'approved', 'auto' => $auto, 'note' => '', 'decided' => time()] + $s);
    customs_log($name, $id, $auto === 'custom' ? 'auto-approved' : 'always-approved-run');
    customs_start_run($name, $id);
    return false;
}

function customs_start_run($name, $id) {
    exec('setsid php ' . escapeshellarg(__FILE__) . ' run ' . escapeshellarg($name) . ' ' . escapeshellarg($id) . ' >/dev/null 2>&1 &');
}

// Answers one declaration: on its own, or, in a batch, together with the others once all
// of them are decided.
function customs_reply($name, $id, array $res) {
    $st = customs_state($name, $id);
    if (!empty($st['batch'])) { customs_batch_reply($name, $st['batch']); return; }
    if (customs_answer($name, $id, $res)) customs_state($name, $id, fn($s) => ['answered' => time()] + $s);
}

// Copies one regular file out of the sandbox (docker cp, so a symlink stays a symlink and
// is refused). Returns an error text, or null.
function customs_fetch($name, $src, $to) {
    if (customs_stage_full()) return 'Customs holds too many files waiting (256 MB); wait for the user.';
    $tar = "$to.tar";
    unbox_sh('docker cp ' . escapeshellarg("$name:$src") . ' - | head -c ' . (CUSTOMS_MAX_PUT + 65536) . ' > ' . escapeshellarg($tar));
    try {
        if (!is_file($tar) || filesize($tar) === 0) return "$src doesn't exist in the sandbox.";
        if (filesize($tar) > CUSTOMS_MAX_PUT) return "$src is larger than 64 MB.";
        [$rc, $list] = unbox_sh('tar -tvf ' . escapeshellarg($tar));
        $lines = array_values(array_filter(explode("\n", trim($list))));
        if ($rc !== 0 || count($lines) !== 1) return "$src is not a single file (a folder?).";
        if ($lines[0][0] !== '-') return "$src is not a regular file (a link?).";
        [$rc] = unbox_sh('tar -xOf ' . escapeshellarg($tar) . ' > ' . escapeshellarg($to));
        if ($rc !== 0) return "$src couldn't be read.";
        chmod($to, 0600);
        return null;
    } finally {
        @unlink($tar);
    }
}

// The Customs window is open (and shown) if it listed the declarations a moment ago.
function customs_window_open($name) {
    $t = @filemtime(customs_dir($name) . '/window');
    return $t && time() - $t <= CUSTOMS_WINDOW;
}

// One notification per declaration waiting for the user: at once while the window isn't
// open, otherwise once half of the helper's wait has passed.
function customs_notify_due($name) {
    $window = customs_window_open($name);
    $pending = 0;
    $due = [];
    foreach (glob(CUSTOMS_STAGE . "/$name/*/state.json") ?: [] as $f) {
        $st = customs_read($f);
        if (($st['state'] ?? '') !== 'pending') continue;
        $pending++;
        if (empty($st['notified']) && (!$window || time() - ($st['at'] ?? 0) >= intdiv($st['wait'] ?? CUSTOMS_WAIT, 2)))
            $due[] = basename(dirname($f));
    }
    if (!$due) return;
    foreach ($due as $id) customs_state($name, $id, fn($s) => ['notified' => time()] + $s);
    customs_notify($name, $pending);
}

function customs_notify($name, $pending) {
    exec('/usr/local/emhttp/webGui/scripts/notify -e ' . escapeshellarg('Unbox Customs')
        . ' -s ' . escapeshellarg("$name: $pending to declare")
        . ' -d ' . escapeshellarg('Claude in ' . $name . ' waits for your approval.')
        . ' -i normal -l ' . escapeshellarg(CUSTOMS_URL . rawurlencode($name)) . ' >/dev/null 2>&1');
}

// Finished declarations go after a week; pending ones stay.
function customs_cleanup($name) {
    foreach (glob(CUSTOMS_STAGE . "/$name/*", GLOB_ONLYDIR) ?: [] as $d) {
        $st = customs_read("$d/state.json");
        if ($st && $st['state'] !== 'pending' && $st['state'] !== 'approved' && $st['state'] !== 'running'
            && time() - ($st['at'] ?? 0) > CUSTOMS_KEEP)
            unbox_sh('rm -rf ' . escapeshellarg($d));
    }
    foreach (glob(CUSTOMS_STAGE . "/$name/.*.answered", GLOB_ONLYDIR) ?: [] as $d)
        if (time() - filemtime($d) > CUSTOMS_KEEP) @rmdir($d);
}

// ---------- declarations ----------

// A declaration as Claude's helper writes it, checked and normalised; null with $err set
// if it can't be taken. "wait": how long the helper waits for the answer (a batch's
// applies to each of its declarations).
function customs_validate($j, &$err) {
    $req = customs_validate_one($j, $err);
    if (!$req) return null;
    $wait = $j['wait'] ?? CUSTOMS_WAIT;
    if (!is_int($wait) || $wait < 0) { $err = 'wait must be seconds.'; return null; }
    $req['wait'] = $wait;
    if ($req['type'] === 'batch') foreach ($req['items'] as $i => $one) $req['items'][$i]['wait'] = $wait;
    return $req;
}

function customs_validate_one($j, &$err) {
    if (!is_array($j)) { $err = 'The declaration is not valid JSON.'; return null; }
    $type = $j['type'] ?? '';
    if (!in_array($type, ['run', 'put', 'get', 'cmd', 'batch'], true)) { $err = "Unknown type \"" . (is_string($type) ? substr($type, 0, 20) : '?') . "\"; this Customs knows: run, put, get, cmd, batch."; return null; }
    $why = $j['why'] ?? '';
    if (!is_string($why) || strlen($why) > 4000) { $err = 'why must be a text of at most 4000 bytes.'; return null; }
    if ($type === 'batch') {
        $items = $j['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || !$items || count($items) > CUSTOMS_MAX_BATCH) { $err = 'A batch needs 1 to ' . CUSTOMS_MAX_BATCH . ' declarations.'; return null; }
        $out = [];
        foreach ($items as $i => $it) {
            if (($it['type'] ?? '') === 'batch') { $err = 'A batch can\'t hold a batch.'; return null; }
            $one = customs_validate($it, $e);
            if (!$one) { $err = 'Declaration ' . ($i + 1) . " of the batch: $e"; return null; }
            $out[] = $one;
        }
        return ['type' => 'batch', 'items' => $out, 'why' => $why];
    }
    if ($type === 'cmd') {
        $cn = $j['name'] ?? null;
        $args = $j['args'] ?? [];
        if (!is_string($cn) || !preg_match('/^[a-z][a-z0-9-]{0,31}$/', $cn)) { $err = 'name must be a custom command\'s name.'; return null; }
        if (!is_array($args) || ($args && array_is_list($args))) { $err = 'args must be an object of name: value.'; return null; }
        foreach ($args as $k => $v)
            if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', (string)$k) || !is_string($v) || strlen($v) > 4096) { $err = 'args must be names with texts of at most 4096 bytes.'; return null; }
        return ['type' => 'cmd', 'name' => $cn, 'args' => $args, 'why' => $why];
    }
    if ($type === 'get') {
        $src = $j['src'] ?? null;
        $dst = $j['dst'] ?? null;
        if (!customs_clean_path($src) || $src === '/') { $err = 'src must be a clean absolute path on the server (no ".", "..", "//" or trailing "/").'; return null; }
        if (!is_string($dst) || $dst === '' || $dst[0] !== '/' || strlen($dst) > 4096 || str_contains($dst, "\0")) { $err = 'dst must be an absolute path in the sandbox.'; return null; }
        return ['type' => 'get', 'src' => $src, 'dst' => $dst, 'why' => $why];
    }
    if ($type === 'put') {
        $src = $j['src'] ?? null;
        $dst = $j['dst'] ?? null;
        if (!customs_clean_path($src)) { $err = 'src must be an absolute path in the sandbox.'; return null; }
        if (!customs_clean_path($dst) || $dst === '/') { $err = 'dst must be a clean absolute path on the server (no ".", "..", "//" or trailing "/").'; return null; }
        $mode = $j['mode'] ?? null;
        if ($mode !== null && (!is_string($mode) || !preg_match('/^[0-7]{3,4}$/', $mode))) { $err = 'mode must be octal, like "644".'; return null; }
        $owner = $j['owner'] ?? null;
        if ($owner !== null && (!is_string($owner) || !preg_match('/^[a-z_][a-z0-9_-]{0,31}:[a-z_][a-z0-9_-]{0,31}$/', $owner))) { $err = 'owner must be "user:group".'; return null; }
        return ['type' => 'put', 'src' => $src, 'dst' => $dst, 'mode' => $mode, 'owner' => $owner, 'why' => $why];
    }
    $argv = $j['argv'] ?? null;
    if (!is_array($argv) || !array_is_list($argv) || !$argv || count($argv) > 256) { $err = 'argv must be a list of 1 to 256 strings.'; return null; }
    foreach ($argv as $a) if (!is_string($a) || str_contains($a, "\0")) { $err = 'argv must be a list of strings without NUL.'; return null; }
    if ($argv[0] === '') { $err = 'The command (argv[0]) is empty.'; return null; }
    $cwd = $j['cwd'] ?? '/root';
    if (!is_string($cwd) || $cwd === '' || $cwd[0] !== '/' || str_contains($cwd, "\0") || strlen($cwd) > 4096) { $err = 'cwd must be an absolute path.'; return null; }
    $timeout = $j['timeout'] ?? 300;
    if (!is_int($timeout) || $timeout < 1 || $timeout > 3600) { $err = 'timeout must be 1 to 3600 seconds.'; return null; }
    return ['type' => 'run', 'argv' => $argv, 'cwd' => $cwd, 'why' => $why, 'timeout' => $timeout];
}

// An absolute path without ".", ".." or empty parts, without a trailing "/" or NUL.
function customs_clean_path($p) {
    if (!is_string($p) || $p === '' || $p[0] !== '/' || strlen($p) > 4096 || str_contains($p, "\0")) return false;
    if ($p === '/') return true;
    foreach (explode('/', substr($p, 1)) as $part) if ($part === '' || $part === '.' || $part === '..') return false;
    return true;
}

// argv[0] as the server runs it: a path is taken as given (absolute only), a name is
// looked up in the fixed PATH. Returns [path, real path, sha256] or null.
function customs_resolve($cmd) {
    $p = null;
    if (str_contains($cmd, '/')) { if ($cmd[0] === '/') $p = $cmd; }
    else foreach (explode(':', CUSTOMS_PATH) as $d) if (is_file("$d/$cmd") && is_executable("$d/$cmd")) { $p = "$d/$cmd"; break; }
    if ($p === null || !is_file($p) || !is_executable($p)) return null;
    $real = realpath($p);
    return [$p, $real, hash_file('sha256', $real)];
}

// What the window shows besides the declaration itself: the program that runs, and a
// script in full (shebang, or a text file).
function customs_view($req) {
    $r = customs_resolve($req['argv'][0]);
    $v = ['path' => $r[0] ?? null, 'real' => $r[1] ?? null, 'sha256' => $r[2] ?? null, 'script' => null,
          'cwd_ok' => is_dir($req['cwd'])];
    if ($r && filesize($r[1]) <= CUSTOMS_MAX_SCRIPT) {
        $head = (string)file_get_contents($r[1], false, null, 0, 4096);
        if (str_starts_with($head, '#!') && !str_contains($head, "\0")) $v['script'] = file_get_contents($r[1]);
    }
    // arguments that are paths on the server: the window links them for a look
    $v['files'] = [];
    foreach (array_slice($req['argv'], 1, null, true) as $i => $a)
        if (customs_clean_path($a) && $a !== '/' && (file_exists($a) || is_link($a)))
            $v['files'][] = ['i' => $i, 'path' => $a, 'type' => is_link($a) ? 'link' : (is_dir($a) ? 'folder' : 'file'),
                             'lines' => is_file($a) ? customs_file_state(realpath($a))['lines'] : null];
    return $v;
}

// What the window shows for a file to put: size, hash, kind, counts of characters
// outside ASCII, where it goes (folders resolved), what is there now, and the content as
// a diff against it (or in full for a new file). Problems that stop the write: 'error'.
function customs_view_put($req, $file) {
    $data = (string)file_get_contents($file);
    $text = !str_contains($data, "\0") && mb_check_encoding($data, 'UTF-8');
    $v = ['size' => strlen($data), 'sha256' => hash('sha256', $data), 'binary' => !$text,
          'kind' => $text ? 'text' : customs_kind($data), 'nonascii' => 0, 'bidi' => 0, 'long_lines' => 0,
          'text' => null, 'diff' => null, 'same' => false, 'too_big' => false, 'error' => null];
    if ($text) {
        $v['nonascii'] = preg_match_all('/[^\x09\x0A\x20-\x7E]/u', $data);
        $v['bidi'] = preg_match_all('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $data);
        $v['long_lines'] = preg_match_all('/^[^\n]{301,}$/mu', $data);
    }
    $v = array_merge($v, customs_target($req['dst']));
    $old = $v['old'];
    if (!$v['error']) {
        if ($old['link'])
            $v['error'] = "{$v['target']} is a symlink (to {$old['link']}). Declare the real path instead.";
        elseif ($old['dir'])
            $v['error'] = "{$v['target']} is a folder. Give the full path of the file, e.g. {$v['target']}/" . basename($req['src']) . '.';
    }
    $v['mode_new'] = $req['mode'] ?? $old['mode'] ?? '644';
    $v['owner_new'] = $req['owner'] ?? $old['owner'] ?? 'root:root';
    [$u, $g] = explode(':', $v['owner_new']) + [1 => ''];
    $v['owner_ok'] = posix_getpwnam($u) !== false && posix_getgrnam($g) !== false;
    $v['same'] = $old['exists'] && $old['sha256'] === $v['sha256'];
    if ($text && $v['size'] > CUSTOMS_MAX_SHOW) $v['too_big'] = true;
    elseif ($text && $old['exists'] && $old['text'] && !$v['same']) {
        [, $diff] = unbox_sh('diff -u --label ' . escapeshellarg("{$v['target']} (now)") . ' --label '
            . escapeshellarg("{$v['target']} (new)") . ' -- ' . escapeshellarg($v['target']) . ' ' . escapeshellarg($file)
            . ' | head -c ' . CUSTOMS_MAX_SHOW);
        $v['diff'] = $diff;
    }
    // the new file in full, also next to a diff
    if ($text && !$v['same'] && !$v['too_big']) $v['text'] = $data;
    if ($text) $v['plg_urls'] = customs_plg_urls($data);
    elseif (str_ends_with($v['kind'], ' archive')) $v['archive'] = customs_archive_view($file, $v['kind']);
    return $v;
}

// The downloads of an Unraid plugin file (.plg): its <URL> entries, entities resolved.
// The plugin manager fetches them when the plugin is installed. Null if it isn't one.
function customs_plg_urls($data) {
    if (!preg_match('/<PLUGIN[\s>]/i', $data)) return null;
    $ent = [];
    preg_match_all('/<!ENTITY\s+([A-Za-z0-9_.-]+)\s+(["\'])(.*?)\2\s*>/s', $data, $m, PREG_SET_ORDER);
    foreach ($m as $x) $ent[$x[1]] = $x[3];
    $resolve = function ($s) use ($ent) {
        for ($i = 0; $i < 10; $i++) {
            $n = preg_replace_callback('/&([A-Za-z0-9_.-]+);/', fn($y) => $ent[$y[1]] ?? $y[0], $s);
            if ($n === $s) break;
            $s = $n;
        }
        return trim($s);
    };
    preg_match_all('#<URL>(.*?)</URL>#si', $data, $u);
    return array_values(array_unique(array_map($resolve, $u[1])));
}

// The members of an archive or a tar, as listed (nothing extracted): type (- d l h c b p),
// mode, size, name, link target; null if it can't be listed.
function customs_archive_list($file, $kind) {
    $e = [];
    if ($kind === 'zip archive') {
        [$rc, $out] = unbox_sh('timeout 60 zipinfo -- ' . escapeshellarg($file));
        if ($rc !== 0) return null;
        foreach (explode("\n", $out) as $l)
            if (preg_match('/^(\S)(\S+)\s+\d+\.\d+\s+\S+\s+(\d+)\s+\S+\s+\S+\s+\S+\s+\S+\s(.*)$/', $l, $m))
                $e[] = ['type' => $m[1], 'mode' => $m[1] . $m[2], 'size' => (int)$m[3], 'name' => $m[4], 'link' => null];
        return $e;
    }
    // -P: the names and link targets as they are in the archive, not cleaned up
    [$rc, $out] = unbox_sh('timeout 60 tar -tvPf ' . escapeshellarg($file) . ' --quoting-style=c --numeric-owner');
    if ($rc !== 0) return null;
    $q = '"((?:[^"\\\\]|\\\\.)*)"';
    foreach (explode("\n", $out) as $l)
        if (preg_match('/^((\S)\S{9}) \S+\s+(\d+(?:,\s*\d+)?) \d{4}-\d\d-\d\d \d\d:\d\d ' . $q . '(?: (?:->|link to) ' . $q . ')?$/', $l, $m))
            $e[] = ['type' => $m[2], 'mode' => $m[1], 'size' => (int)$m[3], 'name' => stripcslashes($m[4]),
                    'link' => isset($m[5]) ? stripcslashes($m[5]) : null];
    return $e;
}

// Why an archive member needs a look: absolute paths, "..", special files, hard links out
// of the archive, setuid/setgid, writable by the group or everyone (unpacked as root, an
// existing folder like /usr/local/bin takes the archive's mode).
function customs_member_flags($e) {
    $up = fn($p) => $p !== null && ($p === '' || $p[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $p));
    $f = [];
    if ($e['name'] !== '' && $e['name'][0] === '/') $f[] = 'absolute path';
    if (preg_match('#(^|/)\.\.(/|$)#', $e['name'])) $f[] = '".." in the path';
    if (in_array($e['type'], ['c', 'b', 'p', 's'], true)) $f[] = 'a device or special file';
    if ($e['type'] === 'h' && $up($e['link'])) $f[] = 'a hard link out of the archive';
    if (preg_match('/^...[sS]|^......[sS]/', $e['mode'])) $f[] = 'setuid/setgid';
    if ($e['type'] !== 'l' && ($e['mode'][8] ?? '') === 'w') $f[] = 'writable by everyone';
    elseif ($e['type'] !== 'l' && ($e['mode'][5] ?? '') === 'w') $f[] = 'writable by the group';
    return $f;
}

// What the window shows for an archive to put: its listing with flags, and every file in
// it unpacked (into staging, then removed) and compared with the same path on the server
// (packages install relative to /).
function customs_archive_view($file, $kind) {
    $entries = customs_archive_list($file, $kind);
    if ($entries === null) return ['error' => "It can't be listed as an archive (only its size and hash are shown)."];
    $size = 0;
    $flagged = 0;
    foreach ($entries as &$e) {
        $e['flags'] = customs_member_flags($e);
        if ($e['flags']) $flagged++;
        $size += $e['size'];
    }
    unset($e);
    $v = ['count' => count($entries), 'size' => $size, 'flagged' => $flagged, 'entries' => array_slice($entries, 0, CUSTOMS_MAX_ENTRIES),
          'members' => null, 'note' => null];
    if (count($entries) > CUSTOMS_MAX_ENTRIES || $size > CUSTOMS_MAX_STAGE) {
        $v['note'] = 'Too big to unpack here: only the listing is shown.';
        return $v;
    }
    $x = customs_tmpdir();
    if (!customs_unpack($file, $kind, $x)) $v['note'] = 'It didn\'t unpack completely; what did is shown.';
    $v['members'] = customs_members($x, '/');
    unbox_sh('rm -rf ' . escapeshellarg($x));
    return $v;
}

function customs_tmpdir() {
    $x = sys_get_temp_dir() . '/unbox-customs-x-' . bin2hex(random_bytes(6));
    mkdir($x, 0700);
    return $x;
}

// Unpacks an archive into the (new, empty) folder $into as nobody (99:100): no device
// files, no owners, no setuid, nothing outside the folder, whatever the archive holds.
// $into and its parents must be passable for nobody (0711). Returns whether it all unpacked.
function customs_unpack($file, $kind, $into) {
    chown($into, 99);
    chgrp($into, 100);
    $as = 'timeout 120 setpriv --reuid=99 --regid=100 --clear-groups -- ';
    if ($kind !== 'zip archive') {
        // from a pipe, tar can't tell the compression itself
        $z = ['gzip archive' => '-z ', 'xz archive' => '-J ', 'bzip2 archive' => '-j ', 'zstd archive' => '--zstd '][$kind] ?? '';
        [$rc] = unbox_sh($as . 'tar ' . $z . '-xf - -C ' . escapeshellarg($into) . ' --no-same-owner --no-same-permissions < ' . escapeshellarg($file));
        return $rc === 0;
    }
    // unzip can't read a pipe: a copy only nobody may read
    $zip = "$into.zip";
    copy($file, $zip);
    chmod($zip, 0400);
    chown($zip, 99);
    [$rc] = unbox_sh($as . 'unzip -qq -o ' . escapeshellarg($zip) . ' -d ' . escapeshellarg($into));
    @unlink($zip);
    return $rc <= 1;   // 1: warnings, such as a stripped "../"
}

// Every file below $root (links are not followed): path, size, sha256, kind, and its text,
// or with $compare (a server folder) a diff against the file at the same path there.
// install/doinst.sh (runs as root when a package is installed) comes first, in full.
function customs_members($root, $compare) {
    $out = [];
    $shown = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $p => $info) {
        if (count($out) >= CUSTOMS_MAX_ENTRIES) break;
        $rel = substr($p, strlen($root) + 1);
        $m = ['path' => $rel, 'server' => $compare === null ? null : rtrim($compare, '/') . '/' . $rel, 'link' => null,
              'size' => null, 'sha256' => null, 'kind' => null, 'text' => null, 'diff' => null, 'old' => null,
              'same' => false, 'hidden' => false, 'nonascii' => 0, 'bidi' => 0, 'doinst' => $rel === 'install/doinst.sh'];
        if (is_link($p)) { $m['kind'] = 'link'; $m['link'] = (string)readlink($p); $out[] = $m; continue; }
        if (!is_file($p)) continue;
        $m['size'] = filesize($p);
        $m['sha256'] = hash_file('sha256', $p);
        $data = $m['size'] <= CUSTOMS_MAX_MEMBER ? (string)file_get_contents($p) : (string)file_get_contents($p, false, null, 0, 65536);
        $text = !str_contains($data, "\0") && mb_check_encoding($m['size'] <= CUSTOMS_MAX_MEMBER ? $data : mb_strcut($data, 0, 65000), 'UTF-8');
        $m['kind'] = $text ? 'text' : customs_kind($data);
        if ($m['server'] !== null) {
            $m['old'] = customs_file_state($m['server']);
            $m['same'] = $m['old']['sha256'] === $m['sha256'];
        }
        if ($text && $m['size'] <= CUSTOMS_MAX_MEMBER) {
            $m['nonascii'] = preg_match_all('/[^\x09\x0A\x20-\x7E]/u', $data);
            $m['bidi'] = preg_match_all('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $data);
            if ($shown > CUSTOMS_MAX_SHOW && !$m['doinst']) $m['hidden'] = true;
            elseif ($m['same']) {}
            elseif (!$m['doinst'] && $m['old'] && $m['old']['exists'] && $m['old']['text']) {
                [, $m['diff']] = unbox_sh('diff -u --label ' . escapeshellarg("{$m['server']} (now)") . ' --label '
                    . escapeshellarg("{$m['server']} (new)") . ' -- ' . escapeshellarg($m['server']) . ' ' . escapeshellarg($p)
                    . ' | head -c ' . CUSTOMS_MAX_MEMBER);
                $shown += strlen($m['diff']);
                // the file in full too, while there's room
                if ($shown + strlen($data) <= CUSTOMS_MAX_SHOW) { $m['text'] = $data; $shown += strlen($data); }
            } else { $m['text'] = $data; $shown += strlen($data); }
        } elseif ($text) $m['hidden'] = true;
        $out[] = $m;
    }
    usort($out, fn($a, $b) => [!$a['doinst'], $a['path']] <=> [!$b['doinst'], $b['path']]);
    return $out;
}

// A get, snapshotted when it's declared: src (links followed) packed into get.tar, its
// listing, its files for the window, and the paths that hold secrets. [error, view].
function customs_snap_get($req, $dir) {
    $src = $req['src'];
    if (!file_exists($src)) return [is_link($src) ? "$src is a link to nothing." : "$src doesn't exist on the server.", null];
    $real = realpath($src);
    if ($real === false || $real === '/' || (!is_file($real) && !is_dir($real))) return ["$src is not a file or a folder.", null];
    if (customs_stage_full()) return ['Customs holds too many files waiting (256 MB); wait for the user.', null];
    if (is_file($real)) $size = filesize($real);
    else {
        [$rc, $o] = unbox_sh('timeout 60 du -sb -- ' . escapeshellarg($real));
        if ($rc !== 0) return ["$real couldn't be measured.", null];
        $size = (int)$o;
    }
    if ($size > CUSTOMS_MAX_PUT) return ["$real is larger than 64 MB (" . round($size / 1048576) . ' MB).', null];
    $tar = "$dir/get.tar";
    [$rc, $o] = unbox_sh('timeout 120 tar -C ' . escapeshellarg(dirname($real)) . ' --numeric-owner -cf ' . escapeshellarg($tar)
        . ' -- ' . escapeshellarg(basename($real)));
    if ($rc > 1 || !is_file($tar)) { @unlink($tar); return ["$real couldn't be read: " . substr($o, 0, 300), null]; }
    if (filesize($tar) > CUSTOMS_MAX_PUT + 1048576) { @unlink($tar); return ["$real is larger than 64 MB.", null]; }
    chmod($tar, 0600);
    $entries = customs_archive_list($tar, 'tar archive') ?? [];
    if (count($entries) > CUSTOMS_MAX_ENTRIES) { @unlink($tar); return ["$real has more than " . CUSTOMS_MAX_ENTRIES . ' entries.', null]; }
    $base = rtrim(dirname($real), '/') . '/';
    $sensitive = [];
    foreach ($entries as $e) {
        if (in_array($e['type'], ['c', 'b', 'p', 's'], true)) {
            @unlink($tar);
            return ["$real holds device or special files ($base{$e['name']}); get takes files, folders and links only.", null];
        }
        $p = rtrim($base . $e['name'], '/');
        if (preg_match(CUSTOMS_SENSITIVE, $p)) $sensitive[] = $p;
    }
    $x = customs_tmpdir();
    customs_unpack($tar, 'tar archive', $x);
    $members = customs_members($x, null);
    unbox_sh('rm -rf ' . escapeshellarg($x));
    foreach ($members as &$m) $m['server'] = $base . $m['path'];
    unset($m);
    return [null, ['real' => $real, 'dir' => is_dir($real), 'size' => $size, 'count' => count($entries), 'sha256' => hash_file('sha256', $tar),
                   'entries' => $entries, 'members' => $members, 'sensitive' => $sensitive]];
}

// Whether the files waiting in staging together reached the limit (/tmp is RAM).
function customs_stage_full() {
    $total = 0;
    foreach (array_merge(glob(CUSTOMS_STAGE . '/*/*/file') ?: [], glob(CUSTOMS_STAGE . '/*/*/get.tar') ?: []) as $f) $total += filesize($f);
    return $total > CUSTOMS_MAX_STAGE;
}

// A file or folder on the server as it is now, for the window's "view" links.
// $tail: only the last lines of a text file (0: all of it, if it isn't too big to show)
function customs_file_view($p, $tail = 0) {
    if (!customs_clean_path($p)) return ['ok' => false, 'message' => 'Not a clean absolute path.'];
    $s = customs_file_state($p);
    $v = ['ok' => true, 'path' => $p, 'state' => $s, 'real' => realpath($p) ?: null, 'text' => null, 'listing' => null,
          'kind' => null, 'lines' => null];
    $r = $v['real'];
    if ($r !== null && is_dir($r)) {
        [, $v['listing']] = unbox_sh('ls -la -- ' . escapeshellarg($r) . ' | head -c ' . CUSTOMS_MAX_MEMBER);
    } elseif ($r !== null && is_file($r)) {
        $data = (string)file_get_contents($r, false, null, 0, CUSTOMS_MAX_SHOW + 1);
        $text = !str_contains($data, "\0") && mb_check_encoding(substr($data, 0, 65536), 'UTF-8');
        $v['kind'] = $text ? 'text' : customs_kind($data);
        $v['size'] = filesize($r);
        $v['sha256'] = hash_file('sha256', $r);
        if ($text) $v['lines'] = customs_lines($r);
        if ($text && $tail > 0) {
            [, $t] = unbox_sh('tail -n ' . (int)$tail . ' -- ' . escapeshellarg($r) . ' | head -c ' . CUSTOMS_MAX_SHOW);
            $v['text'] = mb_scrub($t, 'UTF-8');
        } elseif ($text && strlen($data) <= CUSTOMS_MAX_SHOW && mb_check_encoding($data, 'UTF-8')) $v['text'] = $data;
    }
    return $v;
}

// Where a path really leads on the server: the deepest existing folder resolved (symlinks
// in the path followed), the folders that would be created, and what is there now.
function customs_target($dst) {
    $parts = explode('/', substr(dirname($dst), 1));
    if ($parts === ['']) $parts = [];
    $have = '/';
    $missing = [];
    foreach ($parts as $i => $p) {
        $next = rtrim($have, '/') . "/$p";
        if (!file_exists($next) && !is_link($next)) { $missing = array_slice($parts, $i); break; }
        $have = $next;
    }
    $real = realpath($have);
    $err = null;
    if ($real === false || !is_dir($real)) $err = "$have is not a folder.";
    $dir = rtrim((string)$real, '/') . ($missing ? '/' . implode('/', $missing) : '');
    $creates = [];
    foreach ($missing as $i => $p) $creates[] = rtrim((string)$real, '/') . '/' . implode('/', array_slice($missing, 0, $i + 1));
    $target = rtrim($dir, '/') . '/' . basename($dst);
    return ['target' => $target, 'creates' => $creates, 'error' => $err, 'old' => customs_file_state($target)];
}

// A file on the server as it is now (not following a symlink at the end).
function customs_file_state($p) {
    clearstatcache(true, $p);
    $s = ['exists' => false, 'link' => null, 'dir' => false, 'sha256' => null, 'size' => null, 'mode' => null,
          'owner' => null, 'text' => false];
    if (is_link($p)) return ['exists' => true, 'link' => (string)readlink($p)] + $s;
    if (!file_exists($p)) return $s;
    if (is_dir($p)) return ['exists' => true, 'dir' => true] + $s;
    $st = stat($p);
    $head = (string)@file_get_contents($p, false, null, 0, 65536);
    $text = !str_contains($head, "\0") && mb_check_encoding($head, 'UTF-8');
    return ['exists' => true, 'sha256' => hash_file('sha256', $p), 'size' => $st['size'],
            'mode' => sprintf('%o', $st['mode'] & 07777),
            'owner' => (posix_getpwuid($st['uid'])['name'] ?? $st['uid']) . ':' . (posix_getgrgid($st['gid'])['name'] ?? $st['gid']),
            'text' => $text, 'lines' => $text && is_file($p) ? customs_lines($p) : null] + $s;
}

// The number of lines of a file (a last line without a newline counts).
function customs_lines($p) {
    [$rc, $n] = unbox_sh('wc -l < ' . escapeshellarg($p));
    if ($rc !== 0) return null;
    $size = filesize($p);
    $last = $size ? (string)file_get_contents($p, false, null, $size - 1, 1) : "\n";
    return (int)trim($n) + ($last === "\n" ? 0 : 1);
}

// A binary's kind, from its first bytes.
function customs_kind($d) {
    foreach (["\x7fELF" => 'ELF program or library', "\x1f\x8b" => 'gzip archive', "\xfd7zXZ\x00" => 'xz archive',
              "PK\x03\x04" => 'zip archive', 'BZh' => 'bzip2 archive', "\x28\xb5\x2f\xfd" => 'zstd archive',
              "\x89PNG" => 'PNG image', "\xff\xd8\xff" => 'JPEG image', '%PDF' => 'PDF'] as $m => $k)
        if (str_starts_with($d, $m)) return $k;
    return substr($d, 257, 5) === 'ustar' ? 'tar archive' : 'binary';
}

// ---------- the window ----------

// All declarations of a sandbox, without the bulky parts (file contents, diffs, scripts,
// output): the window polls this every 2 seconds and fetches those with customs_item.
function customs_list($name) {
    if (!customs_sandbox($name)) return ['ok' => false, 'message' => "$name is not a sandbox."];
    if (is_dir(customs_dir($name))) touch(customs_dir($name) . '/window');   // the window is open: see customs_notify_due
    $items = [];
    foreach (glob(CUSTOMS_STAGE . "/$name/*", GLOB_ONLYDIR) ?: [] as $d) {
        $item = customs_item_read($name, basename($d));
        if (!$item) continue;
        foreach (['script', 'text', 'diff', 'archive', 'entries', 'members'] as $k) unset($item['request']['view'][$k]);
        foreach ($item['request']['view']['steps'] ?? [] as $i => $s) unset($item['request']['view']['steps'][$i]['script']);
        if (isset($item['result'])) unset($item['result']['stdout'], $item['result']['stderr']);
        $items[] = $item;
    }
    usort($items, fn($a, $b) => ($a['state']['at'] ?? 0) <=> ($b['state']['at'] ?? 0));
    return ['ok' => true, 'name' => $name] + customs_status($name) + ['held' => customs_cmds_hold(), 'items' => $items];
}

function customs_item_read($name, $id) {
    $d = customs_stage($name, $id);
    $st = customs_read("$d/state.json");
    if (!$st) return null;
    $item = ['id' => $id, 'state' => $st, 'request' => customs_read("$d/request.json")];
    if (is_file("$d/result.json")) $item['result'] = customs_read("$d/result.json");
    return $item;
}

function customs_item($name, $id) {
    if (!customs_sandbox($name)) return ['ok' => false, 'message' => "$name is not a sandbox."];
    if (!is_string($id) || !preg_match(CUSTOMS_ID, $id)) return ['ok' => false, 'message' => 'Unknown declaration.'];
    $item = customs_item_read($name, $id);
    return $item ? ['ok' => true, 'item' => $item] : ['ok' => false, 'message' => 'Unknown declaration.'];
}

// Removes decided declarations from the window ($ids: a list, or 'all'). Waiting or
// running ones stay; the log keeps every one.
function customs_forget($name, $ids) {
    if (!customs_sandbox($name)) return [false, "$name is not a sandbox."];
    $n = 0;
    foreach (glob(CUSTOMS_STAGE . "/$name/*", GLOB_ONLYDIR) ?: [] as $d) {
        if ($ids !== 'all' && !in_array(basename($d), $ids, true)) continue;
        $st = customs_read("$d/state.json");
        if (!$st || in_array($st['state'], ['pending', 'approved', 'running'], true)) continue;
        unbox_sh('rm -rf ' . escapeshellarg($d));
        $n++;
    }
    return [true, "Removed $n."];
}

// The snapshot of a put or get goes once the declaration is decided (its hash stays on record).
function customs_drop_file($name, $id) {
    @unlink(customs_stage($name, $id) . '/file');
    @unlink(customs_stage($name, $id) . '/get.tar');
}

function customs_decide($name, $id, $decision, $note) {
    if (!customs_sandbox($name)) return [false, "$name is not a sandbox."];
    if (!is_string($id) || !preg_match(CUSTOMS_ID, $id) || !is_dir(customs_stage($name, $id))) return [false, 'Unknown declaration.'];
    // always: approve, and from now on run exactly this without a click (run only)
    // auto: approve, and set "auto" for this custom command (cmd only)
    if (!in_array($decision, ['approve', 'refuse', 'always', 'auto'], true)) return [false, 'Unknown decision.'];
    $req = customs_read(customs_stage($name, $id) . '/request.json');
    if ($decision === 'always' && ($req['type'] ?? '') !== 'run') return [false, 'Only a run can be always approved.'];
    if ($decision === 'auto') {
        if (($req['type'] ?? '') !== 'cmd') return [false, 'Only a custom command can be set to "auto".'];
        [$ok, $msg] = customs_cmd_set_auto($req['name']);
        if (!$ok) return [false, $msg];
    }
    $note = mb_substr(trim((string)$note), 0, 2000);
    $was = null;
    customs_state($name, $id, function ($s) use ($decision, $note, &$was) {
        $was = $s['state'];
        if ($s['state'] !== 'pending') return null;
        return ['state' => $decision === 'refuse' ? 'refused' : 'approved', 'note' => $note, 'decided' => time()]
            + ($decision === 'always' ? ['always' => true] : []) + $s;
    });
    if ($was !== 'pending') return [false, "This declaration is already $was."];
    customs_log($name, $id, $decision === 'refuse' ? 'refused' : 'approved', $note !== '' ? ['note' => $note] : []);
    if ($decision !== 'refuse') {
        if ($decision === 'always') customs_approved_add($name, $req, $id);
        customs_start_run($name, $id);
        return [true, ['always' => 'Approved, and from now on always.', 'auto' => "Approved; {$req['name']} runs without asking from now on."][$decision] ?? 'Approved.'];
    }
    customs_drop_file($name, $id);
    customs_reply($name, $id, ['status' => 'refused', 'note' => $note]);
    return [true, 'Refused.'];
}

// ---------- carrying out ----------

function customs_run($name, $id) {
    if (!customs_sandbox($name) || !preg_match(CUSTOMS_ID, $id)) exit(1);
    $dir = customs_stage($name, $id);
    $go = false;
    customs_state($name, $id, function ($s) use (&$go) {
        if ($s['state'] !== 'approved') return null;
        $go = true;
        return ['state' => 'running', 'started' => time()] + $s;
    });
    if (!$go) exit(0);
    $req = customs_read("$dir/request.json");
    $res = match ($req['type']) {
        'put' => customs_exec_put($req, "$dir/file"),
        'get' => customs_exec_get($name, $id, $req, "$dir/get.tar"),
        'cmd' => customs_exec_cmd($req),
        default => customs_exec($req),
    };
    customs_drop_file($name, $id);
    customs_write("$dir/result.json", $res);
    customs_state($name, $id, fn($s) => ['state' => $res['status'] === 'done' ? 'done' : 'error', 'ended' => time()] + $s);
    customs_log($name, $id, $res['status'], ['exit' => $res['exit'] ?? null, 'seconds' => $res['seconds'] ?? null,
        'stdout_bytes' => $res['stdout_bytes'] ?? 0, 'stderr_bytes' => $res['stderr_bytes'] ?? 0,
        'message' => $res['message'] ?? null]);
    customs_reply($name, $id, $res);
}

// Writes an approved "put" exactly as shown: the snapshot (same hash), to the same place,
// replacing what was there when it was reviewed (if that changed since, nothing is
// written). Atomic: a temporary file in the same folder, renamed over the target.
function customs_exec_put($req, $file) {
    $v = $req['view'];
    $fail = fn($m) => ['status' => 'error', 'message' => "$m Nothing was written."];
    if ($v['error']) return $fail($v['error']);
    if (!is_file($file) || hash_file('sha256', $file) !== $v['sha256']) return $fail('The snapshot is gone or changed.');
    $now = customs_target($req['dst']);
    if ($now['error']) return $fail($now['error']);
    if ($now['target'] !== $v['target'] || $now['creates'] !== $v['creates'])
        return $fail("The path to {$req['dst']} changed since you reviewed it.");
    $old = $v['old'];
    $cur = $now['old'];
    if ($cur['exists'] !== $old['exists'] || $cur['link'] !== $old['link'] || $cur['dir'] !== $old['dir'] || $cur['sha256'] !== $old['sha256'])
        return $fail("{$v['target']} changed since you reviewed it.");
    $start = microtime(true);
    foreach ($v['creates'] as $d) if (!is_dir($d) && !@mkdir($d, 0755)) return $fail("The folder $d couldn't be created.");
    $tmp = dirname($v['target']) . '/.' . basename($v['target']) . '.customs-' . bin2hex(random_bytes(4));
    if (!@copy($file, $tmp)) return $fail("{$v['target']} couldn't be written.");
    $warn = [];
    if (!@chmod($tmp, octdec($v['mode_new']))) $warn[] = "mode {$v['mode_new']} couldn't be set";
    [$u, $g] = explode(':', $v['owner_new']) + [1 => ''];
    if (!@chown($tmp, $u) || !@chgrp($tmp, $g)) $warn[] = "owner {$v['owner_new']} couldn't be set";
    if (!@rename($tmp, $v['target'])) { @unlink($tmp); return $fail("{$v['target']} couldn't be replaced."); }
    $out = "wrote {$v['target']} ({$v['size']} bytes, mode {$v['mode_new']}, owner {$v['owner_new']})\n";
    $err = $warn ? 'customs: ' . implode('; ', $warn) . " (e.g. on the flash drive, which has no owners or modes)\n" : '';
    return ['status' => 'done', 'exit' => 0, 'timed_out' => false, 'seconds' => round(microtime(true) - $start, 2),
            'stdout' => $out, 'stderr' => $err, 'stdout_bytes' => strlen($out), 'stderr_bytes' => strlen($err), 'truncated' => false];
}

// Hands an approved "get" to the sandbox exactly as shown: the snapshot (same hash),
// unpacked into ~/.customs/got/<id>/ as 99:100 (no setuid); Claude's helper moves it to
// dst as Claude's own user, so nothing is written into the sandbox as root.
function customs_exec_get($name, $id, $req, $tar) {
    $v = $req['view'];
    $fail = fn($m) => ['status' => 'error', 'message' => "$m Nothing was copied."];
    if (!is_file($tar) || hash_file('sha256', $tar) !== $v['sha256']) return $fail('The snapshot is gone or changed.');
    $c = customs_sandbox($name);
    $home = $c ? unbox_mount($c, CUSTOMS_HOME) : '';
    if ($home === '' || is_link("$home/.customs") || !is_dir("$home/.customs")
        || is_link("$home/.customs/got") || (file_exists("$home/.customs/got") && !is_dir("$home/.customs/got")))
        return $fail('~/.customs/got in the sandbox is not a folder.');
    $start = microtime(true);
    $t = customs_tmpdir();
    $to = "$t/.customs/got/$id";
    mkdir($to, 0700, true);
    foreach ([$t, "$t/.customs", "$t/.customs/got"] as $d) chmod($d, 0711);   // passable for nobody
    try {
        if (!customs_unpack($tar, 'tar archive', $to)) return $fail('The snapshot couldn\'t be unpacked.');
        chmod("$t/.customs/got", 0700);
        [$rc, $o] = unbox_sh('tar -C ' . escapeshellarg($t) . ' --owner=99 --group=100 --numeric-owner -cf - --no-recursion .customs/got'
            . ' --recursion ' . escapeshellarg(".customs/got/$id") . ' | docker cp - ' . escapeshellarg("$name:" . CUSTOMS_HOME));
        if ($rc !== 0) return $fail('docker cp failed: ' . substr($o, 0, 300));
    } finally {
        unbox_sh('rm -rf ' . escapeshellarg($t));
    }
    $out = "got {$v['real']} (" . ($v['dir'] ? "{$v['count']} entries, " : '') . "{$v['size']} bytes)\n";
    return ['status' => 'done', 'exit' => 0, 'timed_out' => false, 'seconds' => round(microtime(true) - $start, 2),
            'stdout' => $out, 'stderr' => '', 'stdout_bytes' => strlen($out), 'stderr_bytes' => 0, 'truncated' => false,
            'got' => ".customs/got/$id/" . basename($v['real']), 'dst' => $req['dst']];
}

// Runs an approved "run" declaration exactly as shown: the program resolved when it was
// declared (unchanged since: same path, same content), no shell, fixed environment,
// stdin closed, timeout, output capped.
function customs_exec($req) {
    $v = $req['view'];
    if (!$v['path']) return ['status' => 'error', 'message' => "The program {$req['argv'][0]} isn't on the server; nothing ran."];
    $r = customs_resolve($req['argv'][0]);
    if (!$r || $r[0] !== $v['path'] || $r[1] !== $v['real'] || $r[2] !== $v['sha256'])
        return ['status' => 'error', 'message' => 'The program changed or vanished since it was declared; nothing ran.'];
    if (!is_dir($req['cwd'])) return ['status' => 'error', 'message' => "The folder {$req['cwd']} doesn't exist; nothing ran."];
    $argv = $req['argv'];
    $argv[0] = $r[0];
    $env = ['PATH' => CUSTOMS_PATH, 'HOME' => '/root', 'USER' => 'root', 'LOGNAME' => 'root',
            'SHELL' => '/bin/bash', 'LANG' => 'C.UTF-8', 'TERM' => 'dumb'];
    $start = microtime(true);
    $p = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $req['cwd'], $env);
    if (!is_resource($p)) return ['status' => 'error', 'message' => 'The program could not be started.'];
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $buf = [1 => '', 2 => ''];
    $len = [1 => 0, 2 => 0];
    $open = [1 => true, 2 => true];
    $exit = null;
    $killed = false;
    $deadline = $start + $req['timeout'];
    $grace = null;      // after the program ended: read what's left for a moment
    while ($open[1] || $open[2] || $exit === null) {
        $read = [];
        foreach ([1, 2] as $i) if ($open[$i]) $read[] = $pipes[$i];
        $w = $e = null;
        if (!$read) usleep(200000);     // outputs closed, the program still runs
        elseif (@stream_select($read, $w, $e, 0, 200000) > 0) {
            foreach ($read as $s) {
                $i = $s === $pipes[1] ? 1 : 2;
                $chunk = fread($s, 65536);
                if ($chunk === '' || $chunk === false) { if (feof($s)) $open[$i] = false; continue; }
                $len[$i] += strlen($chunk);
                if (strlen($buf[$i]) < CUSTOMS_MAX_OUT) $buf[$i] .= substr($chunk, 0, CUSTOMS_MAX_OUT - strlen($buf[$i]));
            }
        }
        if ($exit === null) {
            $s = proc_get_status($p);
            if (!$s['running']) { $exit = $s['exitcode']; $grace = microtime(true) + 2; }
        }
        $now = microtime(true);
        if ($exit === null && $now > $deadline) {
            proc_terminate($p, 15);
            $killed = true;
            for ($k = 0; $k < 50 && proc_get_status($p)['running']; $k++) usleep(100000);
            if (proc_get_status($p)['running']) proc_terminate($p, 9);
            $exit = -1;
            $grace = $now + 2;
        }
        if ($grace !== null && $now > $grace) break;   // something it started keeps the pipes open
    }
    foreach ([1, 2] as $i) fclose($pipes[$i]);
    proc_close($p);
    return ['status' => 'done', 'exit' => $killed ? 124 : $exit, 'timed_out' => $killed,
            'seconds' => round(microtime(true) - $start, 2),
            'stdout' => $buf[1], 'stderr' => $buf[2], 'stdout_bytes' => $len[1], 'stderr_bytes' => $len[2],
            'truncated' => $len[1] > CUSTOMS_MAX_OUT || $len[2] > CUSTOMS_MAX_OUT];
}

// ---------- CLI ----------

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $cmd = $argv[1] ?? '';
    if ($cmd === 'watch' && isset($argv[2])) customs_watch($argv[2]);
    elseif ($cmd === 'run' && isset($argv[2], $argv[3])) customs_run($argv[2], $argv[3]);
    else { fwrite(STDERR, "usage: customs.php watch <name> | run <name> <id>\n"); exit(2); }
}
