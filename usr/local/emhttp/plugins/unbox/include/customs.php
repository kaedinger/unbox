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
const CUSTOMS_KEEP        = 7 * 86400; // finished declarations kept this long
const CUSTOMS_URL         = '/plugins/unbox/Customs.php?name=';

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
                customs_answer($name, $id, ['status' => 'refused', 'note' => 'Customs was closed.']);
                customs_state($name, $id, fn($s) => ['answered' => time()] + $s);
            }
        }
        customs_deliver($name, 'closed');
        customs_log($name, '', 'closed');
        return [true, "Customs is closed for $name."];
    }
    return [false, 'Unknown action.'];
}

// Puts the helper, its README and the state into the sandbox's home, and the rules into
// the managed CLAUDE.md (root-owned, in the container: Claude can read but not change it).
function customs_deliver($name, $state) {
    $files = [".customs/state" => ["$state\n", 0644]];
    if ($state === 'open') {
        $files['.customs/customs']   = [file_get_contents(__DIR__ . '/customs-helper.sh'), 0755];
        $files['.customs/README.md'] = [file_get_contents(__DIR__ . '/customs-README.md'), 0644];
        $files['.local/bin/customs'] = [file_get_contents(__DIR__ . '/customs-helper.sh'), 0755];
    }
    $r = customs_put($name, $files, ['.customs' => 0700, '.customs/in' => 0700, '.customs/out' => 0700]);
    if ($r[0] && $state === 'open')
        customs_put($name, ['CLAUDE.md' => [file_get_contents(__DIR__ . '/customs-CLAUDE.md'), 0644]], [],
                    '/etc/claude-code', '0:0');
    return $r;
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
        customs_poll($name);
        if ($n++ % 900 === 0) customs_cleanup($name);  // about every 30 minutes
        sleep(2);
    }
}

// Fetches ~/.customs/in, snapshots every new declaration, answers invalid ones at once.
function customs_poll($name) {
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
            if (preg_match('#^in/([0-9a-z][0-9a-z-]{0,47})\.json$#', $m, $x) && !is_dir(customs_stage($name, $x[1])))
                $want[$x[1]] = $m;
        if (!$want) return;
        mkdir("$t/x", 0700);
        unbox_sh('tar -xf ' . escapeshellarg("$t/in.tar") . ' -C ' . escapeshellarg("$t/x")
            . ' --no-same-owner --no-same-permissions -- ' . implode(' ', array_map('escapeshellarg', $want)));
        $pending = customs_status($name)['pending'];
        $acks = [];
        foreach ($want as $id => $m) {
            $f = "$t/x/$m";
            $err = null;
            // a symlink (or anything else that isn't a plain file) is never read
            if (is_link($f) || !is_file($f)) $err = 'The declaration is not a regular file.';
            elseif (filesize($f) > CUSTOMS_MAX_REQ) $err = 'The declaration is larger than 256 KB.';
            elseif ($pending >= CUSTOMS_MAX_PENDING) $err = 'Too many declarations are waiting (20); wait for the user.';
            $req = $err ? null : customs_validate(json_decode((string)file_get_contents($f), true), $err);
            customs_take($name, $id, $req, $err);
            if (!$err) $pending++;
            $acks[".customs/out/$id.ack"] = ["received\n", 0600];
        }
        if ($acks) customs_put($name, $acks);
        if ($pending > 0 && count($acks)) customs_notify($name, $pending);
    } finally {
        unbox_sh('rm -rf ' . escapeshellarg($t));
    }
}

// Stages one declaration (or its rejection, which is answered right away).
function customs_take($name, $id, $req, $err) {
    $dir = customs_stage($name, $id);
    @mkdir(CUSTOMS_STAGE . "/$name", 0700, true);
    if (!@mkdir($dir, 0700)) return;
    if ($err) {
        customs_write("$dir/state.json", ['state' => 'invalid', 'message' => $err, 'at' => time(), 'answered' => time()]);
        customs_answer($name, $id, ['status' => 'invalid', 'message' => $err]);
        customs_log($name, $id, 'invalid', ['message' => $err]);
        return;
    }
    $req['view'] = customs_view($req);
    customs_write("$dir/request.json", $req);
    customs_write("$dir/state.json", ['state' => 'pending', 'at' => time(), 'answered' => 0]);
    customs_log($name, $id, 'declared', ['type' => $req['type'], 'argv' => $req['argv'], 'cwd' => $req['cwd'],
        'why' => $req['why'], 'program' => $req['view']['real'], 'sha256' => $req['view']['sha256']]);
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
}

// ---------- declarations ----------

// A declaration as Claude's helper writes it, checked and normalised; null with $err set
// if it can't be taken.
function customs_validate($j, &$err) {
    if (!is_array($j)) { $err = 'The declaration is not valid JSON.'; return null; }
    $type = $j['type'] ?? '';
    if ($type !== 'run') { $err = "Unknown type \"" . (is_string($type) ? substr($type, 0, 20) : '?') . "\"; this Customs knows: run."; return null; }
    $argv = $j['argv'] ?? null;
    if (!is_array($argv) || !array_is_list($argv) || !$argv || count($argv) > 256) { $err = 'argv must be a list of 1 to 256 strings.'; return null; }
    foreach ($argv as $a) if (!is_string($a) || str_contains($a, "\0")) { $err = 'argv must be a list of strings without NUL.'; return null; }
    if ($argv[0] === '') { $err = 'The command (argv[0]) is empty.'; return null; }
    $cwd = $j['cwd'] ?? '/root';
    if (!is_string($cwd) || $cwd === '' || $cwd[0] !== '/' || str_contains($cwd, "\0") || strlen($cwd) > 4096) { $err = 'cwd must be an absolute path.'; return null; }
    $why = $j['why'] ?? '';
    if (!is_string($why) || strlen($why) > 4000) { $err = 'why must be a text of at most 4000 bytes.'; return null; }
    $timeout = $j['timeout'] ?? 300;
    if (!is_int($timeout) || $timeout < 1 || $timeout > 3600) { $err = 'timeout must be 1 to 3600 seconds.'; return null; }
    return ['type' => 'run', 'argv' => $argv, 'cwd' => $cwd, 'why' => $why, 'timeout' => $timeout];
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
    return $v;
}

// ---------- the window ----------

function customs_list($name) {
    if (!customs_sandbox($name)) return ['ok' => false, 'message' => "$name is not a sandbox."];
    $items = [];
    foreach (glob(CUSTOMS_STAGE . "/$name/*", GLOB_ONLYDIR) ?: [] as $d) {
        $st = customs_read("$d/state.json");
        if (!$st) continue;
        $item = ['id' => basename($d), 'state' => $st] + ['request' => customs_read("$d/request.json")];
        if (is_file("$d/result.json")) $item['result'] = customs_read("$d/result.json");
        $items[] = $item;
    }
    usort($items, fn($a, $b) => ($a['state']['at'] ?? 0) <=> ($b['state']['at'] ?? 0));
    return ['ok' => true, 'name' => $name] + customs_status($name) + ['items' => $items];
}

function customs_decide($name, $id, $decision, $note) {
    if (!customs_sandbox($name)) return [false, "$name is not a sandbox."];
    if (!is_string($id) || !preg_match(CUSTOMS_ID, $id) || !is_dir(customs_stage($name, $id))) return [false, 'Unknown declaration.'];
    if (!in_array($decision, ['approve', 'refuse'], true)) return [false, 'Unknown decision.'];
    $note = mb_substr(trim((string)$note), 0, 2000);
    $was = null;
    customs_state($name, $id, function ($s) use ($decision, $note, &$was) {
        $was = $s['state'];
        if ($s['state'] !== 'pending') return null;
        return ['state' => $decision === 'approve' ? 'approved' : 'refused', 'note' => $note, 'decided' => time()] + $s;
    });
    if ($was !== 'pending') return [false, "This declaration is already $was."];
    customs_log($name, $id, $decision === 'approve' ? 'approved' : 'refused', $note !== '' ? ['note' => $note] : []);
    if ($decision === 'approve') {
        exec('setsid php ' . escapeshellarg(__FILE__) . ' run ' . escapeshellarg($name) . ' ' . escapeshellarg($id) . ' >/dev/null 2>&1 &');
        return [true, 'Approved.'];
    }
    if (customs_answer($name, $id, ['status' => 'refused', 'note' => $note]))
        customs_state($name, $id, fn($s) => ['answered' => time()] + $s);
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
    $res = customs_exec($req);
    customs_write("$dir/result.json", $res);
    customs_state($name, $id, fn($s) => ['state' => $res['status'] === 'done' ? 'done' : 'error', 'ended' => time()] + $s);
    customs_log($name, $id, $res['status'], ['exit' => $res['exit'] ?? null, 'seconds' => $res['seconds'] ?? null,
        'stdout_bytes' => $res['stdout_bytes'] ?? 0, 'stderr_bytes' => $res['stderr_bytes'] ?? 0,
        'message' => $res['message'] ?? null]);
    if (customs_answer($name, $id, $res)) customs_state($name, $id, fn($s) => ['answered' => time()] + $s);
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
