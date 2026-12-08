<?php
/* Unbox Customs - custom commands, the always-approved list, batches.
 *
 * Custom commands (customs.json) are the user's own commands for Claude: one or more
 * steps, each a fixed argument list with {param} placeholders. A parameter value fills
 * (part of) one argument, never more, and is checked against its type before anything
 * is shown. "auto": true runs a command without a click (still shown and logged).
 *
 * The always-approved list (customs-approved.json) holds exact run commands the user
 * approved for good: argument list, folder, program and every file named in the
 * arguments, pinned by hash. Any change and Customs asks again.
 *
 * A batch is several declarations at once: each is shown and decided on its own, and
 * the batch is answered once all of them are.
 */

const CUSTOMS_CMDS     = '/boot/config/plugins/unbox/customs.json';
const CUSTOMS_APPROVED = '/boot/config/plugins/unbox/customs-approved.json';
// Set by a failed save: no custom command runs without asking ("auto" is held) until a
// save works or the user reloads the saved commands. On flash, so a reboot keeps it.
const CUSTOMS_HOLD     = '/boot/config/plugins/unbox/customs-hold';
const CUSTOMS_RESERVED = ['run', 'put', 'get', 'wait', 'status', 'help', 'list', 'batch'];
const CUSTOMS_MAX_BATCH = 20;

// What a new installation has: tail and grep for the logs, asking each time.
const CUSTOMS_CMDS_DEFAULT = <<<'JSON'
{
  "commands": {
    "tail-log": {
      "about": "The last lines of a log in /var/log",
      "params": {
        "file": { "type": "file", "dir": "/var/log", "about": "the log, relative to /var/log, e.g. syslog" },
        "lines": { "type": "int", "min": 1, "max": 5000, "default": 100 }
      },
      "steps": [ ["tail", "-n", "{lines}", "{file}"] ],
      "auto": false
    },
    "grep-log": {
      "about": "Search a log in /var/log (extended regular expression)",
      "params": {
        "file": { "type": "file", "dir": "/var/log", "about": "the log, relative to /var/log, e.g. syslog" },
        "pattern": { "type": "text", "max": 200, "dash": true }
      },
      "steps": [ ["grep", "-n", "-E", "-e", "{pattern}", "--", "{file}"] ],
      "auto": false
    }
  }
}
JSON;

// ---------- custom commands ----------

// The custom commands, checked and normalised: [commands, errors, raw text]. Read every
// time: the watcher runs for days, and the user saves new commands in between.
function customs_cmds() {
    static $cache = [];
    $text = is_file(CUSTOMS_CMDS) ? (string)file_get_contents(CUSTOMS_CMDS) : CUSTOMS_CMDS_DEFAULT;
    $key = hash('sha256', $text);
    if (!isset($cache[$key])) {
        [$cmds, $errors] = customs_cmds_check($text);
        $cache = [$key => [$errors ? [] : $cmds, $errors, $text]];
    }
    return $cache[$key];
}

// Checks customs.json. Returns [normalised commands, list of errors].
function customs_cmds_check($text) {
    $j = json_decode($text, true);
    if (!is_array($j)) return [[], ['It isn\'t valid JSON: ' . json_last_error_msg() . '.']];
    $e = [];
    $out = [];
    $cmds = $j['commands'] ?? null;
    if (!is_array($cmds) || ($cmds && array_is_list($cmds))) return [[], ['It needs an object "commands": { "name": { ... } }.']];
    foreach ($cmds as $name => $c) {
        $at = "Command \"$name\"";
        if (!preg_match('/^[a-z][a-z0-9-]{0,31}$/', (string)$name)) { $e[] = "$at: a name is a-z, 0-9 and -, starting with a letter, at most 32."; continue; }
        if (in_array($name, CUSTOMS_RESERVED, true)) { $e[] = "$at: that name is taken by customs itself."; continue; }
        if (!is_array($c) || array_is_list($c)) { $e[] = "$at: must be an object."; continue; }
        foreach (array_keys($c) as $k)
            if (!in_array($k, ['about', 'params', 'steps', 'auto', 'sandboxes', 'timeout'], true)) $e[] = "$at: unknown key \"$k\".";
        $about = $c['about'] ?? '';
        if (!is_string($about) || $about === '' || strlen($about) > 300) $e[] = "$at: \"about\" must be a text of 1 to 300 characters.";
        $auto = $c['auto'] ?? false;
        if (!is_bool($auto)) $e[] = "$at: \"auto\" must be true or false.";
        $sb = $c['sandboxes'] ?? [];
        if (!is_array($sb) || !array_is_list($sb) || array_filter($sb, fn($s) => !unbox_valid_name($s))) $e[] = "$at: \"sandboxes\" must be a list of sandbox names.";
        $timeout = $c['timeout'] ?? 300;
        if (!is_int($timeout) || $timeout < 1 || $timeout > 3600) { $e[] = "$at: \"timeout\" must be 1 to 3600 seconds."; $timeout = 300; }
        $params = [];
        $ps = $c['params'] ?? [];
        if (!is_array($ps) || ($ps && array_is_list($ps))) { $e[] = "$at: \"params\" must be an object."; $ps = []; }
        foreach ($ps as $pn => $p) {
            $err = customs_param_spec_check((string)$pn, $p);
            if ($err) $e[] = "$at, parameter \"$pn\": $err";
            else $params[$pn] = $p;
        }
        $steps = [];
        $ss = $c['steps'] ?? null;
        if (!is_array($ss) || !array_is_list($ss) || !$ss || count($ss) > 20) { $e[] = "$at: \"steps\" must be a list of 1 to 20 steps."; $ss = []; }
        foreach ($ss as $i => $s) {
            $sat = "$at, step " . ($i + 1);
            $argv = is_array($s) && array_is_list($s) ? $s : ($s['argv'] ?? null);
            if (!is_array($argv) || !array_is_list($argv) || !$argv || count($argv) > 256
                || array_filter($argv, fn($a) => !is_string($a) || str_contains($a, "\0"))) { $e[] = "$sat: needs an argument list (strings)."; continue; }
            if (str_contains($argv[0], '{')) { $e[] = "$sat: the program itself can't be a parameter."; continue; }
            $cwd = is_array($s) && !array_is_list($s) ? ($s['cwd'] ?? '/root') : '/root';
            if (!customs_clean_path($cwd)) $e[] = "$sat: \"cwd\" must be a clean absolute path.";
            $st = is_array($s) && !array_is_list($s) ? ($s['timeout'] ?? $timeout) : $timeout;
            if (!is_int($st) || $st < 1 || $st > 3600) { $e[] = "$sat: \"timeout\" must be 1 to 3600 seconds."; $st = $timeout; }
            $cont = is_array($s) && !array_is_list($s) ? ($s['continue'] ?? false) : false;
            if (!is_bool($cont)) $e[] = "$sat: \"continue\" must be true or false.";
            if (!array_is_list($s)) foreach (array_keys($s) as $k)
                if (!in_array($k, ['argv', 'cwd', 'timeout', 'continue'], true)) $e[] = "$sat: unknown key \"$k\".";
            $steps[] = ['argv' => $argv, 'cwd' => $cwd, 'timeout' => $st, 'continue' => $cont === true];
        }
        $out[$name] = ['about' => $about, 'params' => $params, 'steps' => $steps, 'auto' => $auto === true, 'sandboxes' => $sb];
    }
    return [$out, $e];
}

function customs_param_spec_check($pn, $p) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $pn)) return 'a name is a-z, 0-9 and _, starting with a letter.';
    if (!is_array($p)) return 'must be an object with a "type".';
    $type = $p['type'] ?? '';
    $known = ['type', 'about', 'default'];
    switch ($type) {
    case 'int':
        $known = array_merge($known, ['min', 'max']);
        if (!is_int($p['min'] ?? null) || !is_int($p['max'] ?? null) || $p['min'] > $p['max']) return 'an int needs whole numbers "min" and "max".';
        break;
    case 'enum':
        $known[] = 'values';
        $v = $p['values'] ?? null;
        if (!is_array($v) || !array_is_list($v) || !$v || array_filter($v, fn($x) => !is_string($x) || preg_match('/\p{C}/u', $x) !== 0))
            return 'an enum needs "values", a list of texts.';
        break;
    case 'text':
        $known = array_merge($known, ['max', 'dash']);
        if (!is_int($p['max'] ?? null) || $p['max'] < 1 || $p['max'] > 4000) return 'a text needs "max", 1 to 4000.';
        if (isset($p['dash']) && !is_bool($p['dash'])) return '"dash" must be true or false.';
        break;
    case 'file':
        $known[] = 'dir';
        if (!customs_clean_path($p['dir'] ?? null)) return 'a file needs "dir", a clean absolute path.';
        break;
    case 'path':
        $known[] = 'prefixes';
        $v = $p['prefixes'] ?? null;
        if (!is_array($v) || !array_is_list($v) || !$v || array_filter($v, fn($x) => !customs_clean_path($x)))
            return 'a path needs "prefixes", a list of clean absolute paths.';
        break;
    default:
        return '"type" must be int, enum, text, file or path.';
    }
    foreach (array_keys($p) as $k) if (!in_array($k, $known, true)) return "unknown key \"$k\".";
    if (isset($p['about']) && (!is_string($p['about']) || strlen($p['about']) > 300)) return '"about" must be a text.';
    if (array_key_exists('default', $p) && !is_string($p['default']) && !is_int($p['default'])) return '"default" must be a text or a number.';
    return null;
}

// One parameter value from Claude, checked against its type: [error, the value to insert].
function customs_param($pn, $p, $raw) {
    $bad = fn($why) => ["$pn: $why", null];
    if (!is_string($raw) || preg_match('/\p{C}/u', $raw) !== 0) return $bad('control characters, invisible characters and invalid UTF-8 aren\'t allowed.');
    switch ($p['type']) {
    case 'int':
        if (!preg_match('/^-?[0-9]{1,18}$/', $raw)) return $bad('must be a whole number.');
        $n = (int)$raw;
        if ($n < $p['min'] || $n > $p['max']) return $bad("must be {$p['min']} to {$p['max']}.");
        return [null, (string)$n];
    case 'enum':
        return in_array($raw, $p['values'], true) ? [null, $raw] : $bad('must be one of: ' . implode(', ', $p['values']) . '.');
    case 'text':
        if (mb_strlen($raw) > $p['max']) return $bad("must be at most {$p['max']} characters.");
        if (str_starts_with($raw, '-') && empty($p['dash'])) return $bad('must not start with "-".');
        return [null, $raw];
    case 'file':
        if ($raw === '' || $raw[0] === '/' || array_intersect(explode('/', $raw), ['', '.', '..'])) return $bad("must be a name relative to {$p['dir']}, without \".\" or \"..\".");
        $dir = realpath($p['dir']);
        $real = realpath($p['dir'] . '/' . $raw);
        if ($dir === false || $real === false || !str_starts_with($real, rtrim($dir, '/') . '/')) return $bad("must be a file in {$p['dir']}.");
        if (!is_file($real)) return $bad("must be a file in {$p['dir']} (not a folder).");
        return [null, $real];
    case 'path':
        if (!customs_clean_path($raw)) return $bad('must be a clean absolute path.');
        $under = function ($x) use ($p) {
            foreach ($p['prefixes'] as $pre) if ($x === $pre || str_starts_with($x, rtrim($pre, '/') . '/')) return true;
            return false;
        };
        if (!$under($raw)) return $bad('must be under ' . implode(' or ', $p['prefixes']) . '.');
        if (file_exists($raw) || is_link($raw)) {
            $real = realpath($raw);
            if ($real === false || !$under($real)) return $bad('leads outside ' . implode(' or ', $p['prefixes']) . ' (a link).');
        }
        return [null, $raw];
    }
    return $bad('unknown type.');
}

// A declared custom command, expanded: its steps with the checked values in. [error, request].
function customs_cmd_expand($name, $req) {
    [$cmds, $errors] = customs_cmds();
    if ($errors) return ['The custom commands file has errors; the user has to fix it first.', null];
    $c = $cmds[$req['name']] ?? null;
    if (!$c || ($c['sandboxes'] && !in_array($name, $c['sandboxes'], true)))
        return ["There's no custom command \"{$req['name']}\" for this sandbox; customs list shows them.", null];
    foreach (array_keys($req['args']) as $k)
        if (!isset($c['params'][$k])) return ["{$req['name']} has no parameter \"$k\" (customs list shows them).", null];
    $vals = [];
    foreach ($c['params'] as $k => $p) {
        if (array_key_exists($k, $req['args'])) $raw = $req['args'][$k];
        elseif (array_key_exists('default', $p)) $raw = (string)$p['default'];
        else return ["$k is missing (customs list shows the parameters).", null];
        [$err, $vals[$k]] = customs_param($k, $p, $raw);
        if ($err) return [$err, null];
    }
    $req['steps'] = [];
    foreach ($c['steps'] as $s) {
        // one pass: a value is never expanded again, and stays within its argument
        $argv = array_map(fn($a) => preg_replace_callback('/\{([a-z][a-z0-9_]*)\}/',
            fn($m) => array_key_exists($m[1], $vals) ? $vals[$m[1]] : $m[0], $a), $s['argv']);
        $req['steps'][] = ['argv' => $argv, 'cwd' => $s['cwd'], 'timeout' => $s['timeout'], 'continue' => $s['continue']];
    }
    $req['values'] = $vals;
    $req['auto'] = $c['auto'];
    $req['about'] = $c['about'];
    return [null, $req];
}

// Runs the steps of an approved custom command, one after the other; the first that
// fails stops the rest, unless it says "continue". Each step's output under a heading.
function customs_exec_cmd($req) {
    $out = $err = '';
    $len = [0, 0];
    $res = ['status' => 'done', 'exit' => 0, 'timed_out' => false, 'truncated' => false, 'steps' => []];
    $start = microtime(true);
    $n = count($req['steps']);
    foreach ($req['steps'] as $i => $s) {
        $r = customs_exec($s + ['view' => $req['view']['steps'][$i]]);
        $head = '== step ' . ($i + 1) . "/$n: " . implode(' ', array_map('customs_quote', $s['argv']));
        if ($r['status'] !== 'done') {
            $exit = 126;
            $err .= "$head: couldn't run: {$r['message']}\n";
        } else {
            $exit = $r['exit'];
            $out .= "$head (exit $exit)\n" . $r['stdout'];
            if ($r['stdout'] !== '' && !str_ends_with($r['stdout'], "\n")) $out .= "\n";
            if ($r['stderr'] !== '') $err .= "$head\n" . $r['stderr'] . (str_ends_with($r['stderr'], "\n") ? '' : "\n");
            $res['timed_out'] = $res['timed_out'] || $r['timed_out'];
            $res['truncated'] = $res['truncated'] || $r['truncated'];
        }
        $res['steps'][] = ['exit' => $exit, 'seconds' => $r['seconds'] ?? 0, 'message' => $r['message'] ?? null];
        $res['exit'] = $exit;
        if ($exit !== 0 && !$s['continue']) {
            if ($i + 1 < $n) $err .= '== steps ' . ($i + 2) . "-$n didn't run: step " . ($i + 1) . " failed\n";
            break;
        }
    }
    foreach (['out', 'err'] as $k => $v) {
        $len[$k] = strlen($$v);
        if ($len[$k] > CUSTOMS_MAX_OUT) { $$v = substr($$v, 0, CUSTOMS_MAX_OUT); $res['truncated'] = true; }
    }
    return $res + ['seconds' => round(microtime(true) - $start, 2), 'stdout' => $out, 'stderr' => $err,
                   'stdout_bytes' => $len[0], 'stderr_bytes' => $len[1]];
}

// Sets "auto": true for one custom command in customs.json (saved like the editor does).
function customs_cmd_set_auto($cn) {
    [, $errors, $text] = customs_cmds();
    if ($errors) return [false, 'The custom commands file has errors; fix it first.'];
    $j = json_decode($text, true);
    if (!isset($j['commands'][$cn])) return [false, "There's no custom command \"$cn\" any more."];
    if (($j['commands'][$cn]['auto'] ?? false) === true) return [true, 'Already "auto".'];
    $j['commands'][$cn]['auto'] = true;
    $out = json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    // indented by 2 like the editor's own JSON
    $out = preg_replace_callback('/^(?: {4})+/m', function ($m) { return substr($m[0], 0, strlen($m[0]) / 2); }, $out);
    $r = customs_cmds_save($out . "\n", false);
    if ($r[0]) customs_log('', '', 'command-auto', ['name' => $cn]);
    return $r;
}

// One argument as a shell would need it quoted: for reading only, nothing goes through a shell.
function customs_quote($a) {
    return preg_match('/^[A-Za-z0-9_\/.,:=+@%-]+$/', $a) ? $a : escapeshellarg($a);
}

// Saves customs.json from the window (only if it checks out) and tells every sandbox
// with Customs open.
// $editor: a save from the editor; a failed one holds "auto", a working one ends the hold.
function customs_cmds_save($text, $editor = true) {
    $fail = function ($msg) use ($editor) {
        if ($editor) customs_cmds_hold(true);
        return [false, $msg];
    };
    if (!is_string($text) || strlen($text) > 262144) return $fail('Too long.');
    [, $errors] = customs_cmds_check($text);
    if ($errors) return $fail(implode("\n", $errors));
    @mkdir(dirname(CUSTOMS_CMDS), 0777, true);
    if (file_put_contents(CUSTOMS_CMDS . '.tmp', $text) === false || !rename(CUSTOMS_CMDS . '.tmp', CUSTOMS_CMDS))
        return $fail('It couldn\'t be saved to ' . CUSTOMS_CMDS . '.');
    customs_log('', '', 'commands-saved', ['sha256' => hash('sha256', $text)]);
    if ($editor) customs_cmds_hold(false);
    foreach (glob(CUSTOMS_RUN . '/*/open') ?: [] as $f) {
        $sb = basename(dirname($f));
        customs_put($sb, ['.customs/COMMANDS.md' => [customs_commands_md($sb, customs_cmds_check($text)[0]), 0644]]);
    }
    return [true, 'Saved. Sandboxes with Customs open have the new list.'];
}

// Whether "auto" is held; with $on, sets or ends the hold.
function customs_cmds_hold($on = null) {
    if ($on === null) return is_file(CUSTOMS_HOLD);
    if ($on === is_file(CUSTOMS_HOLD)) return $on;
    if ($on) @file_put_contents(CUSTOMS_HOLD, date('c') . "\n"); else @unlink(CUSTOMS_HOLD);
    customs_log('', '', $on ? 'commands-auto-held' : 'commands-auto-released');
    return $on;
}

// ~/.customs/COMMANDS.md: what Claude can call in this sandbox.
function customs_commands_md($name, $cmds = null) {
    $cmds ??= customs_cmds()[0];
    $md = "# Custom commands\n\nThe user's own commands for this server. Call one by name:\n\n"
        . "    customs NAME [--why TEXT] key=value ...\n\n"
        . "It runs its steps as root on the server, after the user approved it (or without\n"
        . "asking, where it says so). Values are checked against the parameter's type and fill\n"
        . "exactly the places shown in the steps, never more. Output comes per step.\n";
    $mine = array_filter($cmds, fn($c) => !$c['sandboxes'] || in_array($name, $c['sandboxes'], true));
    if (!$mine) return $md . "\nThere are none yet. If you keep declaring the same thing, suggest one to the user.\n";
    foreach ($mine as $cn => $c) {
        $md .= "\n## $cn\n\n" . rtrim($c['about'], '.') . '.' . ($c['auto'] ? ' Runs without asking.' : '') . "\n\n    customs $cn";
        foreach ($c['params'] as $pn => $p) $md .= array_key_exists('default', $p) ? " [$pn=" . $p['default'] . ']' : " $pn=" . strtoupper($pn);
        $md .= "\n\n";
        foreach ($c['params'] as $pn => $p) {
            $what = match ($p['type']) {
                'int' => "a whole number, {$p['min']} to {$p['max']}",
                'enum' => 'one of: ' . implode(', ', $p['values']),
                'text' => "a text, at most {$p['max']} characters" . (empty($p['dash']) ? ', not starting with "-"' : ''),
                'file' => "a file in {$p['dir']}, by its name relative to it",
                'path' => 'an absolute path under ' . implode(' or ', $p['prefixes']),
            };
            $md .= "- `$pn`: $what" . (isset($p['about']) ? " ({$p['about']})" : '') . "\n";
        }
        $md .= ($c['params'] ? "\n" : '') . "Steps:\n\n";
        foreach ($c['steps'] as $s) $md .= '    ' . implode(' ', array_map(fn($a) => preg_match('/^[A-Za-z0-9_\/.,:=+@%{}-]+$/', $a) ? $a : escapeshellarg($a), $s['argv']))
            . ($s['continue'] ? '    (goes on if it fails)' : '') . "\n";
    }
    return $md;
}

// ---------- always approved ----------

function customs_approved_all() {
    $j = json_decode((string)@file_get_contents(CUSTOMS_APPROVED), true);
    return is_array($j) ? $j : [];
}

function customs_approved_save($all) {
    @mkdir(dirname(CUSTOMS_APPROVED), 0777, true);
    file_put_contents(CUSTOMS_APPROVED . '.tmp', json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    rename(CUSTOMS_APPROVED . '.tmp', CUSTOMS_APPROVED);
}

// What an always-approved run pins: argument list, folder, program, and every path named
// in the arguments (files by hash; a folder by its path only).
function customs_pin($req) {
    $v = $req['view'];
    $files = [];
    foreach ($v['files'] ?? [] as $f) {
        $real = realpath($f['path']) ?: null;
        $files[] = ['path' => $f['path'], 'real' => $real, 'sha256' => $real && is_file($real) ? hash_file('sha256', $real) : null];
    }
    return ['argv' => $req['argv'], 'cwd' => $req['cwd'], 'program' => $v['real'], 'sha256' => $v['sha256'], 'files' => $files];
}

// The always-approved entry this run declaration matches exactly, if any.
function customs_approved_match($name, $req) {
    if (!$req['view']['path']) return null;
    $now = customs_pin($req);
    foreach (customs_approved_all()[$name] ?? [] as $e)
        if ($e['argv'] === $now['argv'] && $e['cwd'] === $now['cwd'] && $e['program'] === $now['program']
            && $e['sha256'] === $now['sha256'] && $e['files'] === $now['files']) return $e;
    return null;
}

function customs_approved_add($name, $req, $id) {
    $all = customs_approved_all();
    $pin = customs_pin($req);
    $pin['key'] = substr(hash('sha256', json_encode([$pin['argv'], $pin['cwd']])), 0, 16);
    $pin['added'] = time();
    $pin['from'] = $id;
    $all[$name] = array_values(array_filter($all[$name] ?? [], fn($e) => $e['key'] !== $pin['key']));
    $all[$name][] = $pin;
    customs_approved_save($all);
    customs_log($name, $id, 'always-approved', ['argv' => $pin['argv'], 'cwd' => $pin['cwd'], 'files' => count($pin['files'])]);
}

function customs_approved_list($name) {
    if (!customs_sandbox($name)) return ['ok' => false, 'message' => "$name is not a sandbox."];
    return ['ok' => true, 'entries' => customs_approved_all()[$name] ?? []];
}

function customs_approved_remove($name, $key) {
    $all = customs_approved_all();
    $before = count($all[$name] ?? []);
    $all[$name] = array_values(array_filter($all[$name] ?? [], fn($e) => $e['key'] !== $key));
    if (count($all[$name]) === $before) return [false, 'No such entry.'];
    if (!$all[$name]) unset($all[$name]);
    customs_approved_save($all);
    customs_log($name, '', 'always-removed', ['key' => $key]);
    return [true, 'Removed.'];
}

// ---------- batches ----------

// Answers a batch once every declaration in it is decided and carried out: one answer
// with each one's outcome, in order.
function customs_batch_reply($name, $batch) {
    $st0 = null;
    $items = [];
    foreach (glob(CUSTOMS_STAGE . "/$name/$batch-*", GLOB_ONLYDIR) ?: [] as $d) {
        $st = customs_read("$d/state.json");
        if (!$st || in_array($st['state'], ['pending', 'approved', 'running'], true)) return;
        $st0 ??= $st;
        $req = customs_read("$d/request.json") ?? [];
        $res = customs_read("$d/result.json") ?? [];
        $items[$st['n']] = ['n' => $st['n'], 'id' => basename($d), 'type' => $req['type'] ?? null, 'status' => match ($st['state']) {
            'done' => 'done', 'refused' => 'refused', 'invalid' => 'invalid', default => 'error' },
            'note' => $st['note'] ?? null, 'message' => $st['message'] ?? $res['message'] ?? null] + array_intersect_key($res,
            array_flip(['exit', 'timed_out', 'truncated', 'stdout', 'stderr', 'got', 'dst']));
    }
    if (!$st0 || count($items) !== $st0['of']) return;
    // only one caller answers
    if (!@mkdir(CUSTOMS_STAGE . "/$name/.$batch.answered", 0700)) return;
    ksort($items);
    $ok = customs_answer($name, $batch, ['status' => 'batch', 'items' => array_values($items)]);
    if ($ok) foreach ($items as $it) customs_state($name, $it['id'], fn($s) => ['answered' => time()] + $s);
    customs_log($name, $batch, 'batch-answered', ['items' => count($items)]);
}
