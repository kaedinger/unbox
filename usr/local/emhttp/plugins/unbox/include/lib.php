<?php
/* Unbox - shared helpers: config, sandbox discovery, create/remove.
 * Sandboxes are containers from the unbox-sandbox image, recognised by its label;
 * everything about an existing sandbox is read from the container itself.
 */

const UNBOX_CFG       = '/boot/config/plugins/unbox/unbox.cfg';
const UNBOX_DEFAULTS  = __DIR__ . '/../unbox.cfg.default';
const UNBOX_LABEL     = 'net.unraid.unbox.sandbox';
const UNBOX_TEMPLATES = '/boot/config/plugins/dockerMan/templates-user';
const UNBOX_AUTOSTART = '/var/lib/docker/unraid-autostart';
const UNBOX_ICON      = '/usr/local/emhttp/plugins/unbox/images/sandbox.png';
const UNBOX_ICON_DIRS = ['/var/lib/docker/unraid/images',
                         '/usr/local/emhttp/state/plugins/dynamix.docker.manager/images'];
const UNBOX_HA        = __DIR__ . '/host-access.sh';   // only switches old host access off, see there
const UNBOX_HA_DONE   = '/tmp/unbox-ha-off';           // containers checked: host access off
// The Customs rules, mounted read-only into every sandbox as its managed CLAUDE.md, from
// <share>/.unbox/: outside every sandbox's folders, and kept (a sandbox doesn't start
// while its mount source is missing), so not in RAM; the flash is root-only.
const UNBOX_RULES_FILE = '.unbox/customs-CLAUDE.md';
const UNBOX_RULES_IN   = '/etc/claude-code/CLAUDE.md';
const UNBOX_RULES_GONE = "# Unbox removed\n\nUnbox was removed from this server, and Unbox Customs with it: `customs` gets no\nanswer any more. The rules about host access in your own CLAUDE.md apply again.\n";
const UNBOX_REPO      = 'https://github.com/kaedinger/unbox';
const UNBOX_PLG       = '/boot/config/plugins/unbox.plg';
const CHANNEL_URLS    = [
    'stable' => UNBOX_REPO . '/releases/latest/download/unbox.plg',
    'beta'   => 'https://raw.githubusercontent.com/kaedinger/unbox/channel/unbox.plg',
];

// ---------- config ----------

function unbox_ini($file) {
    $v = @parse_ini_file($file, false, INI_SCANNER_RAW);
    return is_array($v) ? $v : [];
}

function unbox_cfg() {
    return array_merge(unbox_ini(UNBOX_DEFAULTS), unbox_ini(UNBOX_CFG));
}

function unbox_save_cfg($cfg) {
    @mkdir(dirname(UNBOX_CFG), 0755, true);
    $out = "# Unbox settings - managed by the settings page\n";
    foreach ($cfg as $k => $v) $out .= $k . '="' . str_replace('"', '', $v) . "\"\n";
    file_put_contents(UNBOX_CFG, $out);
}

// ---------- release channels ----------

function plg_info($file) {
    if (!is_file($file)) return null;
    // internal entities (&version;, &pluginURL;) are expanded; external ones are never
    // loaded: a downloaded .plg can't pull a local file or a URL into what is shown
    $text = @file_get_contents($file);
    if ($text === false) return null;
    libxml_set_external_entity_loader(fn() => null);
    $xml = @simplexml_load_string($text, 'SimpleXMLElement', LIBXML_NOENT | LIBXML_NONET);
    libxml_set_external_entity_loader(null);
    if (!$xml || !isset($xml['version'])) return null;
    return [
        'version' => (string)$xml['version'],
        'url'     => (string)$xml['pluginURL'],
        'changes' => trim((string)$xml->CHANGES),
    ];
}

// the installed version and the channel it updates from (the .plg on the flash)
function installed() {
    $info = plg_info(UNBOX_PLG);
    if (!$info) return ['version' => 'unknown', 'channel' => 'stable'];
    return ['version' => $info['version'], 'channel' => $info['url'] === CHANNEL_URLS['beta'] ? 'beta' : 'stable'];
}

// ---------- small helpers ----------

// Run a shell command; returns [exit code, combined output].
function unbox_sh($cmd) {
    $out = [];
    exec($cmd . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
}

function unbox_valid_name($n) {
    return is_string($n) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/', $n);
}

function unbox_valid_share($s) {
    return is_string($s) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_. -]{0,39}$/', $s);
}

function unbox_inspect($name) {
    [$rc, $out] = unbox_sh('docker inspect ' . escapeshellarg($name));
    if ($rc !== 0) return null;
    $j = json_decode($out, true);
    return $j[0] ?? null;
}

function unbox_is_sandbox($c) {
    return ($c['Config']['Labels'][UNBOX_LABEL] ?? '') === '1';
}

function unbox_mount($c, $dest) {
    foreach ($c['Mounts'] ?? [] as $m) if (($m['Destination'] ?? '') === $dest) return $m['Source'];
    return '';
}

function unbox_env($c, $key) {
    foreach ($c['Config']['Env'] ?? [] as $e)
        if (strncmp($e, "$key=", strlen($key) + 1) === 0) return substr($e, strlen($key) + 1);
    return '';
}

const UNBOX_CONT_DESC = 'yes: after a restart (container restart, image update, reboot) Claude continues the last conversation. no: it starts a new one each time.';

// SANDBOX_CONTINUE: Claude continues the last conversation after restarts. Unset (older
// containers) means the image default, yes; the same values count as "no" as in start.sh.
function unbox_continues($c) {
    return !preg_match('/^([Nn]|0$|[Ff]alse$|[Oo]ff$)/', unbox_env($c, 'SANDBOX_CONTINUE'));
}

// Backups (the image's sandbox-backup): SANDBOX_BACKUP_WORKSPACE and _SECRETS (on with the
// same values as there) and _KEEP (1-9999). Unset (older containers) means the image
// defaults: no workspace, no secrets, 7 kept. Older images ignore them.
const UNBOX_BK_KEEP      = 7;
const UNBOX_BK_WS_DESC   = 'yes: also a daily archive of /workspace, without dependencies, build output and caches.';
const UNBOX_BK_SEC_DESC  = 'yes: the home archive holds the whole home, secrets included (Claude\'s login, SSH keys, Git and GitHub credentials, other tokens); the archives are readable by everyone who can read the backup folder. no: memory, conversations and settings only.';
const UNBOX_BK_KEEP_DESC = 'How many daily archives of each kind (home, workspace) are kept.';

function unbox_on($v) { return (bool)preg_match('/^([Yy]|1$|[Tt]rue$|[Oo]n$)/', (string)$v); }

function unbox_backup_opts($c) {
    $k = unbox_env($c, 'SANDBOX_BACKUP_KEEP');
    return ['workspace' => unbox_on(unbox_env($c, 'SANDBOX_BACKUP_WORKSPACE')),
            'secrets'   => unbox_on(unbox_env($c, 'SANDBOX_BACKUP_SECRETS')),
            'keep'      => preg_match('/^[1-9][0-9]{0,3}$/', $k) ? (int)$k : UNBOX_BK_KEEP];
}

// The backup settings from the form: [settings, ''] or [null, error].
function unbox_backup_input($workspace, $secrets, $keep) {
    $keep = trim((string)$keep);
    if (!preg_match('/^[1-9][0-9]{0,3}$/', $keep)) return [null, 'Backups to keep: a number from 1 to 9999.'];
    return [['workspace' => $workspace === '1', 'secrets' => $secrets === '1', 'keep' => (int)$keep], ''];
}

// The template variables for them: Target => [Name, Default, Description, value].
function unbox_backup_vars($bk) {
    $bk ??= ['workspace' => false, 'secrets' => false, 'keep' => UNBOX_BK_KEEP];
    return [
        'SANDBOX_BACKUP_WORKSPACE' => ['Back up workspace', 'no|yes', UNBOX_BK_WS_DESC, $bk['workspace'] ? 'yes' : 'no'],
        'SANDBOX_BACKUP_SECRETS'   => ['Back up secrets', 'no|yes', UNBOX_BK_SEC_DESC, $bk['secrets'] ? 'yes' : 'no'],
        'SANDBOX_BACKUP_KEEP'      => ['Backups to keep', (string)UNBOX_BK_KEEP, UNBOX_BK_KEEP_DESC, (string)$bk['keep']],
    ];
}

// A sandbox's archives: home and workspace, named by sandbox (<name>-home-DATE.tar.gz)
// or, from older images, claude-home-DATE.tar.gz. Path => modification time.
function unbox_backup_files($dir) {
    $out = [];
    foreach (glob("$dir/*.tar.gz") ?: [] as $f)
        if (preg_match('/-(home|workspace)-\d{4}-\d\d-\d\d\.tar\.gz$/', $f) && is_file($f)) $out[$f] = filemtime($f);
    return $out;
}

// A renamed sandbox's archives take its new name, so the image (which names them by
// hostname) keeps counting them. One that would replace an existing file stays.
function unbox_backup_rename($dir, $from, $to) {
    $re = '/^' . preg_quote($from, '/') . '-((home|workspace)-\d{4}-\d\d-\d\d\.tar\.gz)$/';
    foreach (glob("$dir/*.tar.gz") ?: [] as $f)
        if (preg_match($re, basename($f), $m) && !file_exists("$dir/$to-$m[1]")) @rename($f, "$dir/$to-$m[1]");
}

// ---------- discovery ----------

// The Docker tab shows <name>-icon.png from its icon folders. Unraid makes it only for an
// icon URL, not for Unbox's local icon, so a sandbox brought back on the Docker tab has none.
// A copy that differs (an older Unbox icon) is replaced.
function unbox_icon_restore($name) {
    $want = md5_file(UNBOX_ICON);
    $missing = array_filter(UNBOX_ICON_DIRS, fn($d) => @md5_file("$d/$name-icon.png") !== $want);
    if (!$missing || unbox_template_icon(UNBOX_TEMPLATES . "/my-$name.xml") !== UNBOX_ICON) return;
    foreach ($missing as $d) { @mkdir($d, 0755, true); @copy(UNBOX_ICON, "$d/$name-icon.png"); }
}

// The icon a template names (<Icon>), '' if unreadable.
function unbox_template_icon($tmpl) {
    $x = is_file($tmpl) ? @simplexml_load_file($tmpl) : false;
    return $x ? trim((string)$x->Icon) : '';
}

function unbox_sandboxes() {
    [$rc, $out] = unbox_sh('docker ps -a --filter ' . escapeshellarg('label=' . UNBOX_LABEL . '=1') . ' --format "{{.Names}}"');
    if ($rc !== 0) return [];
    $list = [];
    foreach (array_filter(explode("\n", $out)) as $name) {
        $c = unbox_inspect($name);
        if (!$c || !unbox_is_sandbox($c)) continue;
        unbox_icon_restore($name);
        $backup = unbox_mount($c, '/backup');
        $last = 0; $lastf = '';
        if ($backup) foreach (unbox_backup_files($backup) as $f => $t)
            if ($t > $last) { $last = $t; $lastf = $f; }
        $home = unbox_mount($c, '/home/claude');
        $running = !empty($c['State']['Running']);
        // Read from the host side of the home mount: nothing in the sandbox is run.
        $auto = $home !== '' && is_file("$home/.autostart");
        $started = strtotime($c['State']['StartedAt'] ?? '') ?: 0;
        $list[] = [
            'name'      => $name,
            'id'        => $c['Id'] ?? '',
            'running'   => $running,
            'status'    => $c['State']['Status'] ?? '',
            'hostname'  => $c['Config']['Hostname'] ?? '',
            'image'     => $c['Config']['Image'] ?? '',
            'home'      => $home,
            'workspace' => unbox_mount($c, '/workspace'),
            'backup'    => $backup,
            'last_backup' => $last,
            'last_file' => $lastf,
            'allow'     => unbox_env($c, 'SANDBOX_ALLOW'),
            'continue'  => unbox_continues($c),
            'bk'        => unbox_backup_opts($c),
            'memory'    => (int)($c['HostConfig']['Memory'] ?? 0),
            'cpus'      => ($c['HostConfig']['NanoCpus'] ?? 0) / 1e9,
            'template'  => is_file(UNBOX_TEMPLATES . "/my-$name.xml"),
            'autostart' => unbox_autostart_has($name),
            // Claude set up = the first start finished (~/.autostart). Set up after
            // the container started: the loop starts only with a restart.
            'installed' => $auto,
            'needs_restart' => $auto && $running && $started && filemtime("$home/.autostart") > $started,
            'key'       => unbox_key_state($home),
            'claude'    => $auto && $running ? unbox_claude_state($c) : '',
            'update'    => unbox_needs_update($c),
        ];
    }
    usort($list, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $list;
}

// ---------- image updates ----------

const UNBOX_UPDATE_STATUS = '/var/lib/docker/unraid-update-status.json';

// An image reference as Unraid's update status keys it: with a tag.
function unbox_image_ref($image) {
    return preg_match('/:[^\/:\s]+$/', $image) || strpos($image, '@') !== false ? $image : "$image:latest";
}

// The local image an image reference points to now: its id ('' if not there) and its
// registry digests (cached per request).
function unbox_image_local($ref) {
    static $img = [];
    if (!isset($img[$ref])) {
        [$rc, $out] = unbox_sh('docker image inspect -f "{{.Id}} {{json .RepoDigests}}" ' . escapeshellarg($ref));
        [$id, $dig] = $rc === 0 ? explode(' ', trim($out), 2) + [1 => '[]'] : ['', '[]'];
        $img[$ref] = ['id' => $id, 'digests' => array_map(fn($d) => substr($d, strpos($d, '@') + 1),
                                                          json_decode($dig, true) ?: [])];
    }
    return $img[$ref];
}

// A newer image for this sandbox: one in the registry that isn't here yet (Unraid's update
// check), or a newer one already here. Unraid keeps its status per image, not per
// container, so a sandbox still running the old image looks up to date once its image was
// pulled for another sandbox (Docker tab update, Add): then the image name points
// elsewhere. Unraid's status can also be stale (an image pulled outside Unraid): its
// remote digest is already here then.
function unbox_needs_update($c) {
    static $status = null;
    $status ??= json_decode((string)@file_get_contents(UNBOX_UPDATE_STATUS), true) ?: [];
    $ref = unbox_image_ref($c['Config']['Image'] ?? '');
    $img = unbox_image_local($ref);
    $st = $status[$ref] ?? [];
    if (($st['status'] ?? '') === 'false' && !in_array($st['remote'] ?? '', $img['digests'], true)) return true;
    return $img['id'] !== '' && $img['id'] !== ($c['Image'] ?? '');
}

// Recreates a sandbox from its Docker template (the image name now points to the new
// image); it runs again if it ran. The old container is kept aside until the new one
// runs, so a failure leaves the sandbox as it was. Returns [ok, message].
function unbox_recreate($name) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c)) return [false, "$name is not a sandbox."];
    $tmpl = UNBOX_TEMPLATES . "/my-$name.xml";
    if (!is_file($tmpl)) return [false, "$name has no Docker template; update it on the Docker tab."];
    unbox_rules_sync();
    unbox_rules_templates([['name' => $name]]);
    [$cmd, $err] = unbox_docker_cmd($tmpl);
    if ($cmd === '') return [false, $err];
    $running = !empty($c['State']['Running']);
    $aside = "$name-unbox-old";
    unbox_sh('docker rm -f ' . escapeshellarg($aside));
    if ($running) unbox_sh('docker stop ' . escapeshellarg($name));
    [$rc, $out] = unbox_sh('docker rename ' . escapeshellarg($name) . ' ' . escapeshellarg($aside));
    if ($rc !== 0) {
        if ($running) unbox_sh('docker start ' . escapeshellarg($name));
        return [false, "Renaming the old container failed:\n$out"];
    }
    $back = function ($why) use ($name, $aside, $running) {
        unbox_sh('docker rm -f ' . escapeshellarg($name));
        unbox_sh('docker rename ' . escapeshellarg($aside) . ' ' . escapeshellarg($name));
        if ($running) unbox_sh('docker start ' . escapeshellarg($name));
        return [false, "$why\n$name is unchanged."];
    };
    [$rc, $out] = unbox_sh($cmd);
    if ($rc !== 0) return $back("Creating the new container failed:\n$out");
    if ($running) {
        [$rc, $out] = unbox_sh('docker start ' . escapeshellarg($name));
        if ($rc !== 0) return $back("Starting the new container failed:\n$out");
    }
    unbox_sh('docker rm -f ' . escapeshellarg($aside));
    return [true, $running ? "$name runs the new image." : "$name has the new image (stopped, as before)."];
}

// The SSH key an older Unbox made for host access: created (~/.ssh/id_ed25519.pub) and
// still in root's authorized keys (same key material, whatever the comment or options),
// so the page can say which line can go.
function unbox_key_state($home) {
    // The home is the sandbox's: only a plain small file is read (no FIFO, no link out).
    $f = "$home/.ssh/id_ed25519.pub";
    $pub = $home !== '' && is_file($f) && !is_link($f) && filesize($f) < 4096 ? @file_get_contents($f) : false;
    $key = $pub ? (preg_split('/\s+/', trim($pub))[1] ?? '') : '';
    $present = false; $label = '';
    if ($key !== '')
        foreach (@file('/root/.ssh/authorized_keys') ?: [] as $l) {
            $f = preg_split('/\s+/', trim($l));
            $i = array_search($key, $f, true);
            // The comment after the key is how the line shows up in Users › root.
            if ($i !== false) { $present = true; $label = implode(' ', array_slice($f, $i + 1)); break; }
        }
    return ['created' => $key !== '', 'present' => $present, 'label' => $label];
}

// ---------- host resources and input checks ----------

function unbox_host_info() {
    $mi = [];
    foreach (@file('/proc/meminfo') ?: [] as $l)
        if (preg_match('/^(\w+):\s+(\d+)/', $l, $m)) $mi[$m[1]] = $m[2] * 1024;
    [, $n] = unbox_sh('nproc');
    return ['mem_total' => $mi['MemTotal'] ?? 0, 'mem_avail' => $mi['MemAvailable'] ?? 0,
            'cpus' => max(1, (int)$n)];
}

// "6g", "512m", "1.5g" -> bytes; 0 if invalid.
function unbox_parse_mem($s) {
    if (!preg_match('/^([0-9]+(?:\.[0-9]+)?)([kmg])$/i', trim($s), $m)) return 0;
    return (int)($m[1] * [ 'k' => 1024, 'm' => 1048576, 'g' => 1073741824 ][strtolower($m[2])]);
}

// A plain number is GB, as on the page: "6" -> "6g".
function unbox_mem_unit($s) {
    $s = trim($s);
    return preg_match('/^[0-9]+(\.[0-9]+)?$/', $s) ? "{$s}g" : $s;
}

// Errors only; the page also shows warnings (free RAM, total of all limits).
function unbox_check_input($memory, $cpus, $allow) {
    $hi = unbox_host_info();
    $mem = unbox_parse_mem($memory);
    if (!$mem) return 'Memory: a number with m or g, e.g. 6g.';
    if ($mem < 512 * 1048576) return 'Memory: at least 512m.';
    if ($hi['mem_total'] && $mem > $hi['mem_total']) return 'Memory: more than the server has.';
    if (!preg_match('/^[0-9]+(\.[0-9]{1,2})?$/', $cpus) || $cpus < 0.01 || $cpus > $hi['cpus'])
        return "CPUs: 0.01 to {$hi['cpus']}, at most two decimals.";
    foreach (preg_split('/\s+/', trim($allow), -1, PREG_SPLIT_NO_EMPTY) as $e)
        if (!unbox_valid_allow($e)) return "LAN exceptions: \"$e\" is not IPv4:port or IPv4/prefix:port.";
    return '';
}

function unbox_valid_allow($e) {
    if (!preg_match('#^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?:/(\d{1,2}))?:(\d{1,5})$#', $e, $m)) return false;
    foreach ([1, 2, 3, 4] as $i) if ($m[$i] > 255) return false;
    if ($m[5] !== '' && $m[5] > 32) return false;
    return $m[6] >= 1 && $m[6] <= 65535;
}

// Names taken by containers or templates (a new sandbox can't reuse them).
function unbox_taken_names() {
    [, $out] = unbox_sh('docker ps -a --format "{{.Names}}"');
    $names = array_filter(explode("\n", $out));
    foreach (glob(UNBOX_TEMPLATES . '/my-*.xml') ?: [] as $f) $names[] = substr(basename($f, '.xml'), 3);
    return array_values(array_unique($names));
}

// ---------- shares and pools ----------

function unbox_shares() {
    $shares = [];
    foreach (glob('/boot/config/shares/*.cfg') ?: [] as $f) {
        $s = basename($f, '.cfg');
        $dir = "/mnt/user/$s";
        if (!is_dir($dir)) continue;
        $entries = array_diff(scandir($dir) ?: [], ['.', '..', dirname(UNBOX_RULES_FILE)]);
        $shares[$s] = count($entries);
    }
    ksort($shares, SORT_NATURAL | SORT_FLAG_CASE);
    return $shares;
}

// Shares new sandboxes may go to: empty, or already holding sandboxes (standard
// layout; other files next to them are fine). share => number of sandboxes in it.
function unbox_usable_shares() {
    $count = [];
    foreach (unbox_sandboxes() as $b)
        if (($d = unbox_sandbox_dir($b['name'], $b['home'], $b['workspace'], $b['backup'])) !== '')
            $count[basename(dirname($d))] = ($count[basename(dirname($d))] ?? 0) + 1;
    $usable = [];
    foreach (unbox_shares() as $s => $entries)
        if ($entries === 0 || isset($count[$s])) $usable[$s] = $count[$s] ?? 0;
    return $usable;
}

// Pools a share can live on (as in Unraid's share form: with devices, shares enabled).
function unbox_pools() {
    $disks = @parse_ini_file('/var/local/emhttp/disks.ini', true) ?: [];
    return array_values(array_filter(array_map(fn($f) => basename($f, '.cfg'), glob('/boot/config/pools/*.cfg') ?: []),
        fn($p) => !isset($disks[$p]) || (($disks[$p]['devices'] ?? 0) && ($disks[$p]['shareEnabled'] ?? 'yes') === 'yes')));
}

// New share, not exported over SMB/NFS. On a pool: prefer it, array as overflow.
// $pool '' = on the array only.
function unbox_create_share($share, $pool) {
    // Unraid's rules for new share names (ShareEdit.page).
    if (!preg_match('/^[A-Za-z][A-Za-z0-9._-]{0,39}$/', $share) || substr($share, -1) === '.')
        return [false, 'Share name: up to 40 letters, digits, ".", "_" and "-", starting with a letter, not ending with ".".'];
    $reserved = explode(',', unbox_ini('/var/local/emhttp/var.ini')['reservedNames'] ?? '');
    if (in_array($share, $reserved, true) || in_array($share, unbox_pools(), true))
        return [false, "$share is reserved by Unraid."];
    if ($pool !== '' && !in_array($pool, unbox_pools(), true)) return [false, 'Unknown pool.'];
    // Unraid compares share names case-insensitively.
    foreach (array_keys(unbox_shares()) as $s)
        if (strcasecmp($s, $share) === 0) return [false, "Share $s already exists."];
    if (is_file("/boot/config/shares/$share.cfg") || file_exists("/mnt/user/$share"))
        return [false, "Share $share already exists."];
    $q = http_build_query([
        'shareNameOrig' => '', 'shareName' => $share, 'shareComment' => 'Claude sandboxes (Unbox)',
        'shareUseCache' => $pool === '' ? 'no' : 'prefer', 'shareCachePool' => $pool, 'shareCachePool2' => '',
        'shareAllocator' => 'highwater', 'shareSplitLevel' => '', 'shareFloor' => '',
        // "Add Share", as the Add Share button sends: "Apply" means rename/edit an existing share.
        'shareInclude' => '', 'shareExclude' => '', 'shareCOW' => 'auto', 'cmdEditShare' => 'Add Share',
    ]);
    [$rc, $out] = unbox_sh('/usr/local/sbin/emcmd ' . escapeshellarg($q));
    if ($rc !== 0) return [false, "Creating the share failed: $out"];
    $q = http_build_query(['shareName' => $share, 'shareExport' => '-', 'shareSecurity' => 'public',
                           'changeShareSecurity' => 'Apply']);
    unbox_sh('/usr/local/sbin/emcmd ' . escapeshellarg($q));
    $q = http_build_query(['shareName' => $share, 'shareExportNFS' => '-', 'shareSecurityNFS' => 'public',
                           'changeShareSecurityNFS' => 'Apply']);
    unbox_sh('/usr/local/sbin/emcmd ' . escapeshellarg($q));
    for ($i = 0; $i < 10 && !is_dir("/mnt/user/$share"); $i++) sleep(1);
    // Normally emhttpd makes the folder; if not, on the pool, or via shfs onto an array disk.
    if (!is_dir("/mnt/user/$share")) @mkdir($pool !== '' ? "/mnt/$pool/$share" : "/mnt/user/$share", 0777);
    clearstatcache();
    if (!is_dir("/mnt/user/$share")) return [false, "Share $share was not created."];
    return [true, "Share $share created " . ($pool === '' ? 'on the array.' : "on $pool.")];
}

// ---------- autostart ----------

function unbox_autostart_lines() {
    return array_values(array_filter(array_map('trim', @file(UNBOX_AUTOSTART) ?: [])));
}

function unbox_autostart_has($name) {
    foreach (unbox_autostart_lines() as $l) if (explode(' ', $l)[0] === $name) return true;
    return false;
}

// Display form of a host path: share/... instead of /mnt/user/share/...
function unbox_rel($p) {
    return preg_replace('#^/mnt/[^/]+/#', '', (string)$p);
}

function unbox_set_autostart($name, $on) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c)) return [false, "$name is not a sandbox."];
    unbox_autostart_set($name, $on);
    return [true, "Autostart for $name " . ($on ? 'on.' : 'off.')];
}

function unbox_autostart_set($name, $on) {
    $lines = array_filter(unbox_autostart_lines(), fn($l) => explode(' ', $l)[0] !== $name);
    if ($on) $lines[] = $name;
    file_put_contents(UNBOX_AUTOSTART, $lines ? implode("\n", $lines) . "\n" : '');
}

// Renamed sandbox: its autostart line keeps its place and its wait time.
function unbox_autostart_rename($old, $new) {
    $lines = array_map(function ($l) use ($old, $new) {
        $p = explode(' ', $l, 2);
        return $p[0] === $old ? $new . (isset($p[1]) ? " $p[1]" : '') : $l;
    }, unbox_autostart_lines());
    file_put_contents(UNBOX_AUTOSTART, $lines ? implode("\n", $lines) . "\n" : '');
}

// ---------- Customs rules (managed CLAUDE.md) ----------

// Where the rules are kept: <share>/.unbox/customs-CLAUDE.md; '' without a share.
function unbox_rules_path() {
    $share = unbox_cfg()['SHARE'] ?? '';
    return $share !== '' && is_dir("/mnt/user/$share") ? "/mnt/user/$share/" . UNBOX_RULES_FILE : '';
}

// Every rules file in use: the current one, and those sandboxes still mount (made before
// the share changed). Only Unbox's own files.
function unbox_rules_files() {
    $files = [unbox_rules_path()];
    [$rc, $out] = unbox_sh('docker ps -aq --filter ' . escapeshellarg('label=' . UNBOX_LABEL . '=1'));
    $ids = $rc === 0 ? array_filter(explode("\n", $out)) : [];
    if ($ids) {
        $fmt = '{{range .Mounts}}{{if eq .Destination "' . UNBOX_RULES_IN . '"}}{{println .Source}}{{end}}{{end}}';
        [$rc, $out] = unbox_sh('docker inspect --format ' . escapeshellarg($fmt) . ' ' . implode(' ', array_map('escapeshellarg', $ids)));
        if ($rc === 0) $files = array_merge($files, explode("\n", $out));
    }
    return array_values(array_unique(array_filter($files, fn($f) => str_ends_with($f, '/' . UNBOX_RULES_FILE))));
}

// Written in place: a single-file bind mount stays on the inode it was made with, so a
// replaced file would go unseen.
// Returns whether it changed.
function unbox_rules_write($f, $text) {
    if (@file_get_contents($f) === $text) return false;
    @mkdir(dirname($f), 0755, true);
    $h = @fopen($f, 'c');
    if (!$h) return false;
    ftruncate($h, 0); fwrite($h, $text); fclose($h);
    chmod($f, 0644);
    return true;
}

// The rules as this plugin version has them, in every rules file in use. A changed file
// waits for a restart of every Claude that mounts it.
function unbox_rules_sync() {
    $text = (string)@file_get_contents(__DIR__ . '/customs-CLAUDE.md');
    if ($text === '') return;
    $changed = array_filter(unbox_rules_files(), fn($f) => unbox_rules_write($f, $text));
    if (!$changed) return;
    foreach (unbox_sandboxes() as $b) {
        $c = unbox_inspect($b['name']);
        foreach ($c['Mounts'] ?? [] as $m)
            if (($m['Destination'] ?? '') === UNBOX_RULES_IN && in_array($m['Source'] ?? '', $changed, true))
                unbox_apply_note($b['name'], UNBOX_APPLY_RULES);
    }
}

// A template's Path entries for the managed CLAUDE.md (DOMXPath); $ours: only Unbox's.
function unbox_rules_nodes($x, $ours = true) {
    return iterator_to_array($x->query('/Container/Config[@Type="Path"][@Target="' . UNBOX_RULES_IN . '"]'
                                       . ($ours ? '[@Name="Customs rules"]' : '')));
}

// A template with the rules' Path entry on the current rules file, added or moved if
// needed (DOMDocument). Never on a missing file (the sandbox wouldn't start), and not
// where the user mounts a CLAUDE.md of their own there.
function unbox_rules_entry($d) {
    $src = unbox_rules_path();
    if ($src === '' || !is_file($src)) return false;
    $n = unbox_rules_nodes(new DOMXPath($d), false)[0] ?? null;
    if ($n && $n->getAttribute('Name') !== 'Customs rules') return false;
    if ($n && $n->textContent === $src && $n->getAttribute('Default') === $src) return false;
    if (!$n) {   // on a line of its own, like the other entries
        $root = $d->documentElement;
        $last = $root->lastChild;
        if ($last instanceof DOMText && trim($last->data) === '') $last->data = rtrim($last->data, ' ') . '  ';
        else $root->appendChild($d->createTextNode("\n  "));
        $n = $root->appendChild($d->createElement('Config'));
        $root->appendChild($d->createTextNode("\n"));
    }
    foreach (['Name' => 'Customs rules', 'Target' => UNBOX_RULES_IN, 'Default' => $src, 'Mode' => 'ro',
              'Description' => 'Unbox Customs rules for Claude (its managed CLAUDE.md), read-only. Kept current by Unbox.',
              'Type' => 'Path', 'Display' => 'advanced', 'Required' => 'false', 'Mask' => 'false'] as $k => $v)
        $n->setAttribute($k, $v);
    $n->textContent = $src;
    return true;
}

// Every sandbox's template gets the entry, so the mount also comes with an update on the
// Docker tab (the running container is unchanged until then).
function unbox_rules_templates($boxes) {
    foreach ($boxes as $b) {
        $t = UNBOX_TEMPLATES . "/my-{$b['name']}.xml";
        $d = new DOMDocument();
        if (is_file($t) && @$d->load($t) && unbox_rules_entry($d)) file_put_contents($t, $d->saveXML());
    }
}

// Unbox's removal: the rules files say that Customs is gone (sandboxes mount them until
// they're recreated and only start while they exist), and the templates lose the entry,
// so a sandbox's next recreate drops the mount.
function unbox_rules_remove() {
    foreach (unbox_rules_files() as $f) if (is_file($f)) unbox_rules_write($f, UNBOX_RULES_GONE);
    foreach (glob(UNBOX_TEMPLATES . '/my-*.xml') ?: [] as $t) {
        $d = new DOMDocument();
        if (!@$d->load($t)) continue;
        $nodes = unbox_rules_nodes(new DOMXPath($d));
        foreach ($nodes as $n) {   // with the indent before it
            $p = $n->previousSibling;
            if ($p instanceof DOMText && trim($p->data) === '') $p->parentNode->removeChild($p);
            $n->parentNode->removeChild($n);
        }
        if ($nodes) file_put_contents($t, $d->saveXML());
    }
}

// Whether the container has the rules mounted.
function unbox_rules_mounted($c) {
    foreach ($c['Mounts'] ?? [] as $m) if (($m['Destination'] ?? '') === UNBOX_RULES_IN) return true;
    return false;
}

// ---------- create / remove ----------

function unbox_template_xml($name, $image, $dir, $allow, $memory, $cpus, $cont = true, $bk = null) {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES);
    $path = fn($label, $target, $desc, $req) =>
        "  <Config Name=\"$label\" Target=\"$target\" Default=\"{$e("$dir/" . strtolower($label))}\" Mode=\"rw\" Description=\"{$e($desc)}\" Type=\"Path\" Display=\"always\" Required=\"$req\" Mask=\"false\">{$e("$dir/" . strtolower($label))}</Config>\n";
    $extra = "--cap-add=NET_ADMIN --hostname=$name --memory=$memory --cpus=$cpus --pids-limit 4096";
    $backupVars = '';
    foreach (unbox_backup_vars($bk) as $t => [$label, $default, $desc, $value])
        $backupVars .= "  <Config Name=\"{$e($label)}\" Target=\"$t\" Default=\"{$e($default)}\" Mode=\"\" Description=\"{$e($desc)}\" Type=\"Variable\" Display=\"always\" Required=\"false\" Mask=\"false\">{$e($value)}</Config>\n";
    $xml = "<?xml version=\"1.0\"?>\n<Container version=\"2\">\n"
        . "  <Name>{$e($name)}</Name>\n"
        . "  <Repository>{$e($image)}</Repository>\n"
        . "  <Registry/>\n  <Network>bridge</Network>\n  <MyIP/>\n  <Shell>bash</Shell>\n  <Privileged>false</Privileged>\n"
        . "  <Support/>\n  <Project/>\n"
        . "  <Overview>Claude sandbox, managed by Unbox (Utilities &gt; Unbox). The hostname is also its Remote Control name.</Overview>\n"
        . "  <Category>Tools:</Category>\n  <WebUI/>\n  <TemplateURL/>\n"
        . "  <Icon>" . UNBOX_ICON . "</Icon>\n"
        . "  <ExtraParams>{$e($extra)}</ExtraParams>\n  <PostArgs/>\n  <CPUset/>\n"
        . "  <DateInstalled>" . time() . "</DateInstalled>\n  <DonateText/>\n  <DonateLink/>\n  <Requires/>\n"
        . $path('Workspace', '/workspace', 'Projects Claude works on', 'true')
        . $path('Home', '/home/claude', 'Claude Code install, login and settings', 'true')
        . $path('Backup', '/backup', 'Daily archives of the home and, optionally, the workspace', 'false')
        . "  <Config Name=\"LAN exceptions\" Target=\"SANDBOX_ALLOW\" Default=\"\" Mode=\"\" Description=\"Space-separated host:port (TCP) the sandbox may reach in your LAN\" Type=\"Variable\" Display=\"always\" Required=\"false\" Mask=\"false\">{$e($allow)}</Config>\n"
        . "  <Config Name=\"Continue conversation\" Target=\"SANDBOX_CONTINUE\" Default=\"yes|no\" Mode=\"\" Description=\"{$e(UNBOX_CONT_DESC)}\" Type=\"Variable\" Display=\"always\" Required=\"false\" Mask=\"false\">" . ($cont ? 'yes' : 'no') . "</Config>\n"
        . $backupVars
        . "  <Config Name=\"Extra blocked ranges\" Target=\"SANDBOX_BLOCK\" Default=\"\" Mode=\"\" Description=\"Additional IPv4 CIDRs to block\" Type=\"Variable\" Display=\"advanced\" Required=\"false\" Mask=\"false\"></Config>\n"
        . "  <Config Name=\"PUID\" Target=\"PUID\" Default=\"99\" Mode=\"\" Description=\"\" Type=\"Variable\" Display=\"advanced\" Required=\"true\" Mask=\"false\">99</Config>\n"
        . "  <Config Name=\"PGID\" Target=\"PGID\" Default=\"100\" Mode=\"\" Description=\"\" Type=\"Variable\" Display=\"advanced\" Required=\"true\" Mask=\"false\">100</Config>\n"
        . "</Container>\n";
    $d = new DOMDocument();
    $d->loadXML($xml);
    unbox_rules_entry($d);
    return $d->saveXML();
}

// The image new sandboxes come from: downloaded or not, and its version label.
function unbox_image_info() {
    $image = unbox_cfg()['IMAGE'] ?? '';
    [$rc, $out] = unbox_sh('docker image inspect ' . escapeshellarg($image));
    $j = $rc === 0 ? (json_decode($out, true)[0] ?? null) : null;
    return [
        'image'   => $image,
        'present' => $j !== null,
        'version' => $j['Config']['Labels']['org.opencontainers.image.version'] ?? '',
        'size'    => $j['Size'] ?? 0,
    ];
}

// Unraid's Docker dialog (StartCommand.php): one update_container or Unbox script at a time.
function unbox_docker_busy() {
    // [u]: the pattern doesn't match the shell that runs pgrep, whose command line holds it
    return trim(shell_exec("pgrep -f 'dynamix.docker.manager/scripts/[u]pdate_container|plugins/unbox/scripts/[u]nbox_'") ?? '') !== '';
}

// A new sandbox is prepared here (folders, icon, template), then pulled, created and
// started by scripts/unbox_add in the Docker dialog, like CA installs.
// The marker in UNBOX_PENDING holds its folder until the outcome is settled.
const UNBOX_PENDING = '/var/run/unbox/pending';

function unbox_create($name, $allow, $memory, $cpus, $cont = true, $bk = null) {
    unbox_settle_pending();
    $cfg = unbox_cfg();
    $share = $cfg['SHARE'] ?? '';
    if ($share === '' || !is_dir("/mnt/user/$share")) return [false, 'Set up a share first.'];
    if (!unbox_valid_name($name)) return [false, 'Name: letters, digits, "-", "_" and "." only, starting with a letter or digit.'];
    if (($err = unbox_check_input($memory, $cpus, $allow)) !== '') return [false, $err];
    $allow = implode(' ', preg_split('/\s+/', trim($allow), -1, PREG_SPLIT_NO_EMPTY));
    $memory = strtolower($memory);
    if (unbox_docker_busy()) return [false, 'The Docker dialog is busy (a container update is running). Try again when it is done.'];
    if (unbox_inspect($name)) return [false, "A container named $name already exists."];
    $tmpl = UNBOX_TEMPLATES . "/my-$name.xml";
    if (is_file($tmpl)) return [false, "A Docker template my-$name.xml already exists."];
    $dir = "/mnt/user/$share/$name";
    if (file_exists($dir) && array_diff(scandir($dir) ?: [], ['.', '..']))
        return [false, "Folder $dir already exists and isn't empty."];

    foreach (['', '/home', '/workspace', '/backup'] as $sub) {
        @mkdir("$dir$sub", 0755, true);
        @chown("$dir$sub", 99); @chgrp("$dir$sub", 100); @chmod("$dir$sub", 0755);
    }
    foreach (UNBOX_ICON_DIRS as $d) { @mkdir($d, 0755, true); @copy(UNBOX_ICON, "$d/$name-icon.png"); }
    @mkdir(UNBOX_TEMPLATES, 0755, true);
    unbox_rules_sync();
    file_put_contents($tmpl, unbox_template_xml($name, $cfg['IMAGE'], $dir, trim($allow), $memory, $cpus, $cont, $bk));

    // the template must make a valid command before the dialog runs it
    [$cmd, $err] = unbox_docker_cmd($tmpl);
    if ($cmd === '') { unbox_undo_create($name, $dir); return [false, $err]; }
    @mkdir(UNBOX_PENDING, 0755, true);
    file_put_contents(UNBOX_PENDING . "/$name", $dir);
    return [true, $name];
}

// Removes what unbox_create prepared for a sandbox whose container never came.
function unbox_undo_create($name, $dir) {
    @unlink(UNBOX_TEMPLATES . "/my-$name.xml");
    foreach (UNBOX_ICON_DIRS as $d) @unlink("$d/$name-icon.png");
    foreach (['/home', '/workspace', '/backup', ''] as $sub) @rmdir("$dir$sub");  // only if empty
}

// Settles prepared sandboxes once the Docker dialog is done: the container exists →
// autostart on; it doesn't (pull or run failed, dialog never started) → undone.
// Returns name => [ok, message].
function unbox_settle_pending() {
    $res = [];
    $files = glob(UNBOX_PENDING . '/*') ?: [];
    if (!$files || unbox_docker_busy()) return $res;
    foreach ($files as $f) {
        $name = basename($f);
        $dir = trim((string)@file_get_contents($f));
        if (unbox_inspect($name)) {
            unbox_autostart_set($name, true);
            $res[$name] = [true, "Sandbox $name created in " . unbox_rel($dir) . "."];
        } else {
            unbox_undo_create($name, $dir);
            $res[$name] = [false, "Sandbox $name was not created; see the Docker dialog's messages. Nothing of it is left."];
        }
        @unlink($f);
    }
    return $res;
}

// After the Docker dialog for $name: its outcome.
function unbox_create_done($name) {
    if (!unbox_valid_name($name)) return [false, 'Unknown sandbox.'];
    if (unbox_docker_busy()) return [false, 'The Docker dialog is still running; reload the page when it is done.'];
    $res = unbox_settle_pending();
    if (isset($res[$name])) return $res[$name];
    return unbox_inspect($name) ? [true, "Sandbox $name created."] : [false, "Sandbox $name was not created."];
}

// The image a template names (<Repository>), '' if unreadable.
function unbox_template_image($tmpl) {
    $x = @simplexml_load_file($tmpl);
    return $x ? trim((string)$x->Repository) : '';
}

// The "docker create" command dockerMan builds for a template: [cmd, ''] or ['', error].
function unbox_docker_cmd($tmpl) {
    $docroot = '/usr/local/emhttp';
    $GLOBALS['docroot'] = $docroot;
    require_once "$docroot/plugins/dynamix.docker.manager/include/DockerClient.php";
    $GLOBALS['var'] = unbox_ini('/var/local/emhttp/var.ini');
    $GLOBALS['driver'] = DockerUtil::driver();
    $GLOBALS['subnet'] = DockerUtil::network(DockerUtil::custom());
    try {
        [$cmd] = xmlToCommand($tmpl);
    } catch (Throwable $t) {
        return ['', 'Building the docker command failed: ' . $t->getMessage()];
    }
    return [$cmd, ''];
}

// ---------- edit ----------

// The sandbox's template with new values, patched in place so that anything set on
// the Docker tab stays. $dir: new folder (rename), or null to keep the paths.
function unbox_patch_template($xml, $name, $dir, $allow, $memory, $cpus, $cont, $bk) {
    $d = new DOMDocument();
    if (!@$d->loadXML($xml)) return null;
    $x = new DOMXPath($d);
    $root = $d->documentElement;
    $one = function ($q, $tag) use ($x, $d, $root) {
        $n = $x->query($q)->item(0);
        if (!$n) { $n = $d->createElement($tag); $root->appendChild($n); }
        return $n;
    };
    $one('/Container/Name', 'Name')->textContent = $name;
    $ep = $one('/Container/ExtraParams', 'ExtraParams');
    $p = $ep->textContent;
    foreach (['hostname' => $name, 'memory' => $memory, 'cpus' => $cpus] as $k => $v) {
        $re = "/--$k(=|\s+)\S+/";
        $p = preg_match($re, $p) ? preg_replace($re, "--$k=$v", $p) : trim("$p --$k=$v");
    }
    $ep->textContent = $p;
    // A variable's Config, created if the template doesn't have it yet.
    $var = function ($target, $label, $default, $desc, $value) use ($x, $d, $root) {
        $n = $x->query("/Container/Config[@Target=\"$target\"]")->item(0);
        if (!$n) {
            $n = $d->createElement('Config');
            foreach (['Name' => $label, 'Target' => $target, 'Default' => $default, 'Mode' => '', 'Description' => $desc,
                      'Type' => 'Variable', 'Display' => 'always', 'Required' => 'false', 'Mask' => 'false'] as $k => $v)
                $n->setAttribute($k, $v);
            $root->appendChild($n);
        }
        $n->textContent = $value;
    };
    $var('SANDBOX_ALLOW', 'LAN exceptions', '', 'Space-separated host:port (TCP) the sandbox may reach in your LAN', $allow);
    $var('SANDBOX_CONTINUE', 'Continue conversation', 'yes|no', UNBOX_CONT_DESC, $cont ? 'yes' : 'no');
    foreach (unbox_backup_vars($bk) as $t => [$label, $default, $desc, $value]) $var($t, $label, $default, $desc, $value);
    if ($dir !== null)
        foreach (['/home/claude' => 'home', '/workspace' => 'workspace', '/backup' => 'backup'] as $t => $sub)
            foreach ($x->query("/Container/Config[@Type=\"Path\"][@Target=\"$t\"]") as $n) {
                $n->textContent = "$dir/$sub";
                $n->setAttribute('Default', "$dir/$sub");
            }
    unbox_rules_entry($d);
    return $d->saveXML();
}

// What an edit would do, for the page: 'none', 'live' (memory/CPUs via docker
// update) or 'recreate' (name, LAN exceptions, conversation, backups: the container is made anew).
function unbox_edit_kind($c, $new, $allow, $memory, $cpus, $cont, $bk) {
    $allow = implode(' ', preg_split('/\s+/', trim($allow), -1, PREG_SPLIT_NO_EMPTY));
    if ($new !== ltrim($c['Name'] ?? '', '/') || $allow !== unbox_env($c, 'SANDBOX_ALLOW')
        || $cont !== unbox_continues($c) || $bk != unbox_backup_opts($c)) return 'recreate';
    $mem = unbox_parse_mem($memory);
    $nano = (int)round((float)$cpus * 1e9);
    if ($mem !== (int)($c['HostConfig']['Memory'] ?? 0) || $nano !== (int)($c['HostConfig']['NanoCpus'] ?? 0)) return 'live';
    return 'none';
}

function unbox_edit($old, $new, $allow, $memory, $cpus, $cont, $bk) {
    $c = unbox_inspect($old);
    if (!$c || !unbox_is_sandbox($c)) return [false, "$old is not a sandbox."];
    if (!unbox_valid_name($new)) return [false, 'Name: letters, digits, "-", "_" and "." only, starting with a letter or digit.'];
    if (($err = unbox_check_input($memory, $cpus, $allow)) !== '') return [false, $err];
    $allow = implode(' ', preg_split('/\s+/', trim($allow), -1, PREG_SPLIT_NO_EMPTY));
    $memory = strtolower($memory);
    $kind = unbox_edit_kind($c, $new, $allow, $memory, $cpus, $cont, $bk);
    if ($kind === 'none') return [true, 'Nothing changed.'];
    unbox_rules_sync();   // the template gets the rules entry only while the file exists
    $tmpl = UNBOX_TEMPLATES . "/my-$old.xml";
    $oldxml = is_file($tmpl) ? file_get_contents($tmpl) : null;

    // Memory and CPUs only: changed on the running container, nothing restarts.
    if ($kind === 'live') {
        [$rc, $out] = unbox_sh('docker update --memory ' . escapeshellarg($memory) . ' --cpus ' . escapeshellarg($cpus)
                               . ' ' . escapeshellarg($old));
        if ($rc !== 0) return [false, "Changing the limits failed:\n$out"];
        if ($oldxml !== null && ($xml = unbox_patch_template($oldxml, $old, null, $allow, $memory, $cpus, $cont, $bk)) !== null)
            file_put_contents($tmpl, $xml);
        return [true, "$old's limits changed; nothing was restarted."];
    }

    // Name or LAN exceptions: a new container with the same folders.
    $rename = $new !== $old;
    $running = !empty($c['State']['Running']);
    [$home, $ws, $bak] = [unbox_mount($c, '/home/claude'), unbox_mount($c, '/workspace'), unbox_mount($c, '/backup')];
    $dir = unbox_sandbox_dir($old, $home, $ws, $bak);
    $newdir = $dir;
    if ($rename) {
        if ($running) return [false, "Stop $old first: a sandbox is only renamed while it's stopped."];
        if (in_array($new, unbox_taken_names(), true)) return [false, "A container or Docker template named $new already exists."];
        if ($dir === '') return [false, "$old's folders aren't in one folder of its own (<share>/$old), so it can't be renamed."];
        $newdir = dirname($dir) . "/$new";
        if (file_exists($newdir)) return [false, unbox_rel($newdir) . ' already exists.'];
    }
    if ($oldxml !== null) {
        $xml = unbox_patch_template($oldxml, $new, $rename ? $newdir : null, $allow, $memory, $cpus, $cont, $bk);
        if ($xml === null) return [false, "Can't read the Docker template my-$old.xml."];
    } else {
        // Made without Unbox (e.g. by a script): from now on it gets a template.
        if ($dir === '') return [false, "$old has no Docker template and its folders aren't in one folder of its own, so it can't be recreated."];
        $xml = unbox_template_xml($new, $c['Config']['Image'] ?? '', $newdir, $allow, $memory, $cpus, $cont, $bk);
    }
    // A restart policy (scripted container) becomes Unraid's autostart.
    $policy = $c['HostConfig']['RestartPolicy']['Name'] ?? '';
    $auto = unbox_autostart_has($old) || in_array($policy, ['always', 'unless-stopped'], true);

    $newtmpl = UNBOX_TEMPLATES . "/my-$new.xml";
    @mkdir(UNBOX_TEMPLATES, 0755, true);
    file_put_contents($newtmpl, $xml);
    [$cmd, $err] = unbox_docker_cmd($newtmpl);
    $restore = function () use ($oldxml, $tmpl, $newtmpl, $rename) {
        if ($oldxml !== null) file_put_contents($tmpl, $oldxml);
        elseif (!$rename) @unlink($tmpl);
        if ($rename) @unlink($newtmpl);
    };
    if ($cmd === '') { $restore(); return [false, $err]; }

    // The old container is kept aside until the new one exists, so a failure can be undone.
    $aside = "$old-unbox-old";
    unbox_sh('docker rm -f ' . escapeshellarg($aside));
    if ($running) unbox_sh('docker stop ' . escapeshellarg($old));
    [$rc, $out] = unbox_sh('docker rename ' . escapeshellarg($old) . ' ' . escapeshellarg($aside));
    if ($rc !== 0) {
        $restore();
        if ($running) unbox_sh('docker start ' . escapeshellarg($old));
        return [false, "Renaming the old container failed:\n$out"];
    }
    $back = function ($why) use ($old, $aside, $running, $restore, $rename, $dir, $newdir, $new) {
        unbox_sh('docker rm -f ' . escapeshellarg($new));
        if ($rename && is_dir($newdir) && !file_exists($dir)) {
            unbox_backup_rename("$newdir/backup", $new, $old);
            @rename($newdir, $dir);
        }
        unbox_sh('docker rename ' . escapeshellarg($aside) . ' ' . escapeshellarg($old));
        $restore();
        if ($running) unbox_sh('docker start ' . escapeshellarg($old));
        return [false, "$why\n$old is unchanged."];
    };
    if ($rename && !@rename($dir, $newdir)) return $back('Renaming the folder ' . unbox_rel($dir) . ' failed.');
    // before the new container's first backup, which would otherwise start a new count
    if ($rename) unbox_backup_rename("$newdir/backup", $old, $new);
    [$rc, $out] = unbox_sh($cmd);
    if ($rc !== 0) return $back("Creating the new container failed:\n$out");
    if ($running || $rename) {
        // Renamed while stopped: started, like after Add. Otherwise as it was.
        [$rc, $out] = unbox_sh('docker start ' . escapeshellarg($new));
        if ($rc !== 0) return $back("Starting the new container failed:\n$out");
    }
    unbox_sh('docker rm -f ' . escapeshellarg($aside));

    if ($rename) {
        if ($oldxml !== null) @unlink($tmpl);
        foreach (UNBOX_ICON_DIRS as $d) {
            if (is_file("$d/$old-icon.png")) @rename("$d/$old-icon.png", "$d/$new-icon.png");
            elseif (!is_file("$d/$new-icon.png")) { @mkdir($d, 0755, true); @copy(UNBOX_ICON, "$d/$new-icon.png"); }
        }
        unbox_autostart_has($old) ? unbox_autostart_rename($old, $new) : unbox_autostart_set($new, $auto);
        return [true, "$old is now $new, in " . unbox_rel($newdir) . '.'];
    }
    if ($auto && !unbox_autostart_has($new)) unbox_autostart_set($new, true);
    return [true, "$new was recreated with the new settings" . ($running ? ' and started; Claude ' . ($cont ? 'continues the conversation.' : 'starts a new conversation.') : '.')];
}

// The sandbox's own folder, if it has the standard layout: /mnt/user/<share>/<name>
// holding exactly its home, workspace and backup mounts. Taken from the container's
// mounts, so it also works for sandboxes in a share other than the current one.
// '' if not standard: then nothing is ever deleted.
function unbox_sandbox_dir($name, $home, $workspace, $backup) {
    $dir = dirname($home);
    if ($home === '' || $home !== "$dir/home" || $workspace !== "$dir/workspace" || $backup !== "$dir/backup") return '';
    if (basename($dir) !== $name || !preg_match('#^/mnt/user/[^/]+$#', dirname($dir))) return '';
    if (!unbox_valid_share(basename(dirname($dir))) || !is_dir($dir) || is_link($dir)) return '';
    return $dir;
}

function unbox_remove($name, $delete_data) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c)) return [false, "$name is not a sandbox."];
    [$home, $ws, $bak] = [unbox_mount($c, '/home/claude'), unbox_mount($c, '/workspace'), unbox_mount($c, '/backup')];
    $mounts = array_filter([$home, $ws, $bak]);
    $dir = unbox_sandbox_dir($name, $home, $ws, $bak);
    [$rc, $out] = unbox_sh('docker rm -f ' . escapeshellarg($name));
    if ($rc !== 0) return [false, "Removing the container failed:\n$out"];
    @unlink(UNBOX_TEMPLATES . "/my-$name.xml");
    unbox_autostart_set($name, false);
    foreach (UNBOX_ICON_DIRS as $d) @unlink("$d/$name-icon.png");
    if (!$delete_data) return [true, "Sandbox $name removed. Its data is kept:\n" . implode("\n", array_map('unbox_rel', $mounts))];

    // Only the standard layout is deleted (see unbox_sandbox_dir).
    if ($dir === '') {
        $parents = array_unique(array_map('dirname', $mounts));
        return [true, "Sandbox $name removed. " . (count($parents) === 1
            ? 'Unrecognized layout in ' . unbox_rel(reset($parents)) . ', not deleted.'
            : "Unrecognized layout, not deleted:\n" . implode("\n", array_map('unbox_rel', $mounts)))];
    }
    [$rc, $out] = unbox_sh('rm -rf --one-file-system ' . escapeshellarg($dir));
    return $rc === 0 ? [true, "Sandbox $name and its folder " . unbox_rel($dir) . " removed."]
                     : [false, "Container removed, but deleting $dir failed:\n$out"];
}

function unbox_start_stop($name, $start) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c)) return [false, "$name is not a sandbox."];
    [$rc, $out] = unbox_sh('docker ' . ($start ? 'start ' : 'stop ') . escapeshellarg($name));
    return [$rc === 0, $rc === 0 ? "$name " . ($start ? 'started.' : 'stopped.') : $out];
}

// ---------- host access ----------

// Host access is replaced by Customs. A sandbox that still has it on (switched on with
// an older Unbox) is switched off once: its firewall rule closed, the prompts' managed
// settings removed, Claude restarted in bypass mode. Nothing can switch it on again, so
// a container checked once stays done (by ID; a recreated one starts clean anyway).
// Checked and switched in the background (host-access.sh off does nothing when it is
// off already); <id> marks a container done, <id>.log keeps what the script said.
function unbox_ha_retire($boxes) {
    @mkdir(UNBOX_HA_DONE, 0700, true);
    foreach ($boxes as $b) {
        if (!$b['running']) continue;
        $id = $b['id'];
        $m = UNBOX_HA_DONE . "/$id";
        if (!preg_match('/^[0-9a-f]{64}$/', $id) || is_file($m) || is_file("$m.running")) continue;
        touch("$m.running");
        exec('nohup bash -c ' . escapeshellarg('bash "$1" "$2" off > "$3.log" 2>&1 && touch "$3"; rm -f "$3.running"')
             . ' _ ' . escapeshellarg(UNBOX_HA) . ' ' . escapeshellarg($b['name']) . ' ' . escapeshellarg($m)
             . ' > /dev/null 2>&1 &');
    }
}

// ---------- first start (install Claude) ----------

// Opens a ttyd terminal running the first-start script as the claude user (no
// firewall capability). The page opens it at /logterminal/unbox-<name>/.
function unbox_terminal($name) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c)) return [false, "$name is not a sandbox."];
    if (empty($c['State']['Running'])) {
        [$rc, $out] = unbox_sh('docker start ' . escapeshellarg($name));
        if ($rc !== 0) return [false, "Starting $name failed:\n$out"];
    }
    $script = @file_get_contents(__DIR__ . '/first-start.sh');
    if ($script === false) return [false, 'first-start.sh is missing.'];
    return unbox_ttyd("unbox-$name", 'docker exec -it -u claude -w /workspace ' . escapeshellarg($name)
         . ' bash -c ' . escapeshellarg($script) . ' first-start');
}

// Opens a ttyd terminal attached to Claude's tmux session (as the claude user), at
// /logterminal/unbox-<name>+claude/ ("+" can't occur in a name). Closing the window
// only detaches; Claude keeps running.
function unbox_attach($name) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c)) return [false, "$name is not a sandbox."];
    if (empty($c['State']['Running'])) return [false, "$name is not running."];
    $sh = 'tmux attach -t main || { echo "No Claude terminal to attach to."; sleep 10; }';
    return unbox_ttyd("unbox-$name+claude", 'docker exec -it -e TERM=xterm-256color -u claude '
         . escapeshellarg($name) . ' bash -c ' . escapeshellarg($sh));
}

// One ttyd per tag, for one client; it ends when the window closes.
function unbox_ttyd($tag, $cmd) {
    $sock = "/var/tmp/$tag.sock";
    unbox_sh('pkill -f ' . escapeshellarg('ttyd.* -i ' . preg_quote($sock) . ' '));
    @unlink($sock);
    unbox_sh('ttyd-exec -s9 -om1 -i ' . escapeshellarg($sock) . ' ' . $cmd);
    for ($i = 0; $i < 20 && !file_exists($sock); $i++) usleep(100000);
    return [true, "/logterminal/$tag/"];
}

// After the terminal closed: once the first start is done, restart so the loop starts.
function unbox_finish($name) {
    foreach (unbox_sandboxes() as $b) {
        if ($b['name'] !== $name) continue;
        if (!$b['needs_restart']) return [true, $b['installed'] ? 'Claude is running.' : 'Claude is not set up yet.'];
        [$rc, $out] = unbox_sh('docker restart ' . escapeshellarg($name));
        return [$rc === 0, $rc === 0 ? "$name restarted; Claude starts with Remote Control." : $out];
    }
    return [false, "$name is not a sandbox."];
}

// Claude's state from its own status file (~/.claude/sessions/<pid>.json, read from the
// host side of the home mount): the newest one written since the container started.
//   'prompt'  it waits for an answer before Remote Control is up (e.g. a startup dialog)
//   'login'   logged out of claude.ai (Remote Control needs the login)
//   'norc'    running for 30 s or more without Remote Control
//   'ends:N'  fine, but the login ends in N days (UNBOX_LOGIN_WARN at most)
//   ''        fine, or not known (not started yet, no file, a Claude Code without them)
const UNBOX_LOGIN_WARN = 3;
function unbox_claude_state($c) {
    $best = unbox_claude_session($c);
    if (!$best) return '';
    // logged out comes first: its own login dialog counts as waiting for an answer
    $login = unbox_claude_login($c);
    if ($login && $login['out']) return 'login';
    // a dialog can be open while Remote Control is already connected again
    if (!empty($best['waitingFor'])) return 'prompt';
    if (empty($best['bridgeSessionId']) && time() * 1000 - $best['startedAt'] >= 30000) return 'norc';
    $days = $login && $login['ends'] ? ($login['ends'] - microtime(true) * 1000) / 86400000 : INF;
    return $days <= UNBOX_LOGIN_WARN ? 'ends:' . max(1, (int)ceil($days)) : '';
}

// Remote Control is up and Claude waits for nothing.
function unbox_claude_fine($state) {
    return $state === '' || strncmp($state, 'ends:', 5) === 0;
}

// Claude's claude.ai login from ~/.claude/.credentials.json (host side of the home mount;
// the tokens themselves aren't used): 'out' logged out, 'ends' when the login ends (ms, 0:
// not known), 'sum' changes with every new login. null: not known (no file).
function unbox_claude_login($c) {
    $home = unbox_mount($c, '/home/claude');
    $f = "$home/.claude/.credentials.json";
    if ($home === '' || !is_file($f) || is_link($f) || filesize($f) > 65536) return null;
    $raw = (string)@file_get_contents($f);
    $j = json_decode($raw, true);
    if (!is_array($j)) return null;
    $o = is_array($j['claudeAiOauth'] ?? null) ? $j['claudeAiOauth'] : [];
    $now = microtime(true) * 1000;
    $ends = (int)($o['refreshTokenExpiresAt'] ?? 0);
    $access = ($o['accessToken'] ?? '') !== '' && ($o['expiresAt'] ?? 0) > $now;
    $refresh = ($o['refreshToken'] ?? '') !== '' && (!$ends || $ends > $now);
    return ['out' => !empty($o['loginEnded']) || (!$access && !$refresh), 'ends' => $ends, 'sum' => md5($raw)];
}

// The running Claude's status file: the newest interactive one started since $since (ms;
// default: the container's start). Stale files of killed processes are older.
function unbox_claude_session($c, $since = null) {
    $home = unbox_mount($c, '/home/claude');
    $since ??= (strtotime($c['State']['StartedAt'] ?? '') ?: 0) * 1000;
    $best = null;
    foreach ($home !== '' ? (glob("$home/.claude/sessions/*.json") ?: []) : [] as $f) {
        if (!is_file($f) || is_link($f) || filesize($f) > 65536) continue;
        $j = json_decode((string)@file_get_contents($f), true);
        if (!is_array($j) || ($j['kind'] ?? '') !== 'interactive' || ($j['startedAt'] ?? 0) < $since) continue;
        if (!$best || $j['startedAt'] > $best['startedAt']) $best = $j;
    }
    return $best;
}

// Types /remote-control into Claude's terminal, if Claude sits at an empty input line,
// then waits up to 15 s for the connection.
function unbox_start_rc($name) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c) || empty($c['State']['Running'])) return [false, "$name is not running."];
    $st = unbox_claude_state($c);
    if ($st === 'login') return [false, 'Claude is logged out. Log in first.'];
    if ($st !== 'norc') return [true, 'Remote Control is connected, or Claude is still starting.'];
    $tmux = 'docker exec -u claude ' . escapeshellarg($name) . ' tmux ';
    if (!unbox_input_empty(unbox_screen($name)))
        return [false, "Claude's input line isn't empty. Open the terminal and type /remote-control there."];
    unbox_sh($tmux . 'send-keys -t main -l /remote-control');
    usleep(300000);
    unbox_sh($tmux . 'send-keys -t main Enter');
    // Claude asks before connecting; confirm only if "Enable Remote Control" is the selected option
    for ($i = 0; $i < 10; $i++) {
        usleep(300000);
        [$rc, $out] = unbox_sh($tmux . 'capture-pane -p -t main');
        if ($rc === 0 && preg_match('/^[\s\x{00A0}]*❯[\s\x{00A0}]*1\.[\s\x{00A0}]*Enable Remote Control\b/mu', $out)) {
            unbox_sh($tmux . 'send-keys -t main Enter');
            break;
        }
    }
    for ($i = 0; $i < 30; $i++) {
        usleep(500000);
        if (unbox_claude_fine(unbox_claude_state(unbox_inspect($name) ?: $c))) return [true, 'Remote Control is connected.'];
    }
    return [false, 'Remote Control did not connect within 15 s. Open the terminal to see why.'];
}

// Claude's terminal screen ('' if it can't be read); $join: wrapped lines as one.
function unbox_screen($name, $join = false) {
    [$rc, $out] = unbox_sh('docker exec -u claude ' . escapeshellarg($name) . ' tmux capture-pane -p'
                           . ($join ? ' -J' : '') . ' -t main');
    return $rc === 0 ? $out : '';
}

// Types into Claude's terminal: $text literally, then Enter.
function unbox_type($name, $text) {
    $tmux = 'docker exec -u claude ' . escapeshellarg($name) . ' tmux send-keys -t main ';
    if ($text !== '') { unbox_sh($tmux . '-l ' . escapeshellarg($text)); usleep(300000); }
    unbox_sh($tmux . 'Enter');
}

// Claude sits at an empty input line: the last "❯" line on the screen; anything typed after
// it stays untouched. Claude puts a no-break space after the "❯", which \s alone doesn't match.
function unbox_input_empty($screen) {
    $lines = preg_grep('/^❯/u', explode("\n", $screen));
    return $lines && preg_match('/^❯[\s\x{00A0}]*$/u', end($lines));
}

// ---------- log in ----------
// Logs Claude in from the Unbox page: /login typed into its terminal, the sign-in link read
// from its screen, then the code from the sign-in page typed in. Whatever doesn't go as
// expected ends with [false, why]; the page then opens the terminal to finish there.

// claude.ai/oauth/authorize?<id> (short), or claude.com/cai/oauth/authorize?<parameters>
const UNBOX_LOGIN_URL = 'https:\/\/claude\.(?:ai|com\/cai)\/oauth\/authorize\?';
const UNBOX_URL_CHARS = 'A-Za-z0-9%._~:\/?#&=+\-';

function unbox_login($name) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c) || empty($c['State']['Running'])) return [false, "$name is not running."];
    if (!unbox_claude_session($c)) return [false, "Claude isn't running in $name right now."];
    // a login started before (the page reloaded, or its dialog was closed) still waits
    $s = unbox_screen($name, true);
    if (strpos($s, 'Paste code here') !== false && ($url = unbox_login_url($s)) !== '') return [true, $url];
    if (!unbox_input_empty(unbox_screen($name))) return [false, "Claude's input line isn't empty."];
    unbox_type($name, '/login');
    $picked = false;
    for ($i = 0; $i < 20; $i++) {
        usleep(500000);
        $s = unbox_screen($name, true);
        if (($url = unbox_login_url($s)) !== '') return [true, $url];
        // the login method: the claude.ai account, only if it's the selected option
        if (!$picked && preg_match('/^[\s\x{00A0}]*❯[\s\x{00A0}]*1\.[\s\x{00A0}]*Claude account with subscription\b/mu', $s)) {
            unbox_type($name, '');
            $picked = true;
        }
    }
    return [false, "Claude didn't show a sign-in link."];
}

// The sign-in link on the screen; a link wider than the terminal can go on in the next lines.
function unbox_login_url($screen) {
    $lines = explode("\n", $screen);
    $u = '[' . UNBOX_URL_CHARS . ']+';
    foreach ($lines as $i => $l) {
        if (!preg_match('/' . UNBOX_LOGIN_URL . "$u/", $l, $m)) continue;
        $url = $m[0];
        // only a link that reaches the end of its line (a box border aside) goes on
        if (preg_match('/' . preg_quote($url, '/') . '[\s│|]*$/u', $l))
            for ($j = $i + 1; $j < count($lines) && preg_match("/^[\s│|]*($u)[\s│|]*$/u", $lines[$j], $n); $j++) $url .= $n[1];
        return strlen(substr($url, strpos($url, '?') + 1)) >= 16 ? $url : '';
    }
    return '';
}

function unbox_login_code($name, $code) {
    $code = trim((string)$code);
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c) || empty($c['State']['Running'])) return [false, "$name is not running."];
    if (strpos(unbox_screen($name, true), 'Paste code here') === false) return [false, "Claude doesn't ask for the code any more."];
    if (!preg_match('/^[' . UNBOX_URL_CHARS . ']{8,1024}$/', $code)) return [false, "That isn't a sign-in code."];
    $before = unbox_claude_login($c);
    unbox_type($name, $code);
    for ($i = 0; $i < 30; $i++) {
        usleep(500000);
        $l = unbox_claude_login($c);
        if (!$l || $l['out'] || ($before && !$before['out'] && $l['sum'] === $before['sum'])) continue;
        // Claude saves the login before it shows "Login successful. Press Enter to continue"
        for ($k = 0; $k < 10; $k++) {
            if (preg_match('/Login successful.*Enter to continue/is', unbox_screen($name, true))) { unbox_type($name, ''); break; }
            usleep(500000);
        }
        return [true, 'Claude is logged in.'];
    }
    return [false, 'Claude is still logged out.'];
}

// The page's login dialog was cancelled: close Claude's login dialog too.
function unbox_login_cancel($name) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c) || empty($c['State']['Running'])) return [false, "$name is not running."];
    if (strpos(unbox_screen($name, true), 'Paste code here') !== false)
        unbox_sh('docker exec -u claude ' . escapeshellarg($name) . ' tmux send-keys -t main Escape');
    return [true, ''];
}

// The newest Remote Control session link Claude printed in its tmux window.
function unbox_session_url($name) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c) || empty($c['State']['Running'])) return [false, ''];
    // Claude keeps one file per process in ~/.claude/sessions, with the Remote Control
    // session id; the newest one is the running Claude. Read from the host side of the
    // home mount (plain small files only); the screen is the fallback, but a cleared
    // or compacted screen no longer shows the link.
    $home = unbox_mount($c, '/home/claude');
    $best = null;
    foreach ($home !== '' ? (glob("$home/.claude/sessions/*.json") ?: []) : [] as $f) {
        if (!is_file($f) || is_link($f) || filesize($f) > 65536) continue;
        $j = json_decode((string)@file_get_contents($f), true);
        if (!is_array($j) || !preg_match('/^session_[A-Za-z0-9_-]+$/', $j['bridgeSessionId'] ?? '')) continue;
        if (!$best || ($j['startedAt'] ?? 0) > ($best['startedAt'] ?? 0)) $best = $j;
    }
    if ($best) return [true, 'https://claude.ai/code/' . $best['bridgeSessionId']];
    [, $out] = unbox_sh('docker exec -u claude ' . escapeshellarg($name) . ' tmux capture-pane -p -J -S -5000 -t main');
    preg_match_all('#https://claude\.ai/code/session_[A-Za-z0-9_-]+#', $out, $m);
    return $m[0] ? [true, end($m[0])] : [false, ''];
}

// ---------- conversations ----------
// Switching restarts Claude in the chosen conversation (claude --resume <id>), never
// /resume: a /resume'd conversation keeps the old Remote Control session (Claude Code
// bug). The image's autostart loop does the restart (~/.switch-to, start.sh).

const UNBOX_CONV_CACHE = '/var/run/unbox/conv';
const UNBOX_CONV_MAX   = 30;
const UNBOX_UUID       = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

// The sandbox's conversation folder, read from the host side; '' if not there or a link.
function unbox_conv_dir($home) {
    if ($home === '') return '';
    $d = "$home/.claude/projects/-workspace";
    foreach (["$home/.claude", "$home/.claude/projects", $d] as $p) if (!is_dir($p) || is_link($p)) return '';
    return $d;
}

// The text of a message's content (a string, or the first text part), trimmed.
function unbox_conv_text($m) {
    if (is_array($m)) {
        $t = '';
        foreach ($m as $p) if (($p['type'] ?? '') === 'text') { $t = (string)($p['text'] ?? ''); break; }
        $m = $t;
    }
    return trim((string)$m);
}

// Its first non-empty line, without Markdown heading/emphasis/list marks.
function unbox_conv_line($t) {
    foreach (explode("\n", $t) as $l) {
        $l = trim(ltrim(trim($l), '#>*-_ '));
        if ($l !== '') return mb_substr($l, 0, 300);
    }
    return '';
}

// One conversation file: title (/rename's, else Claude's own), the first line of the
// first and of the last prompt, and of Claude's last reply. Large files: only lines
// that can hold these are decoded.
function unbox_conv_read($f) {
    $title = $ai = $first = $last = $reply = '';
    $h = @fopen($f, 'r');
    if (!$h) return ['title' => '', 'first' => '', 'last' => '', 'reply' => ''];
    while (($l = fgets($h)) !== false) {
        if (strpos($l, '"type":"custom-title"') !== false) {
            $j = json_decode($l, true);
            if (($j['type'] ?? '') === 'custom-title') $title = (string)($j['customTitle'] ?? $title);
        } elseif (strpos($l, '"type":"ai-title"') !== false) {
            $j = json_decode($l, true);
            if (($j['type'] ?? '') === 'ai-title') $ai = (string)($j['aiTitle'] ?? $ai);
        } elseif (strpos($l, '"type":"user"') !== false) {
            $j = json_decode($l, true);
            // not prompts: meta entries, subagents, /compact's summary
            if (($j['type'] ?? '') !== 'user' || !empty($j['isMeta']) || !empty($j['isSidechain'])
                || !empty($j['isCompactSummary']) || !empty($j['isVisibleInTranscriptOnly'])) continue;
            // commands (/compact, /clear ...) and their output are tagged; a prompt isn't
            $m = unbox_conv_text($j['message']['content'] ?? '');
            if ($m === '' || $m[0] === '<') continue;
            $last = unbox_conv_line($m);
            if ($first === '') $first = $last;
        } elseif (strpos($l, '"type":"assistant"') !== false) {
            $j = json_decode($l, true);
            if (($j['type'] ?? '') !== 'assistant' || !empty($j['isSidechain'])) continue;
            // tool calls carry no text
            if (($t = unbox_conv_line(unbox_conv_text($j['message']['content'] ?? ''))) !== '') $reply = $t;
        }
    }
    fclose($h);
    return ['title' => mb_substr(trim($title !== '' ? $title : $ai), 0, 200), 'first' => $first, 'last' => $last, 'reply' => $reply];
}

// Whether the sandbox's image can switch (its start.sh knows ~/.switch-to).
function unbox_conv_supported($name) {
    [$rc] = unbox_sh('docker exec -u claude ' . escapeshellarg($name) . ' grep -q switch-to /usr/local/bin/start.sh');
    return $rc === 0;
}

// The conversation Claude is in: the running Claude's, else the one it was in last.
function unbox_conv_current($c) {
    $s = unbox_claude_session($c);
    if ($s && preg_match(UNBOX_UUID, $s['sessionId'] ?? '')) return $s['sessionId'];
    $f = unbox_mount($c, '/home/claude') . '/.last-session';
    $id = is_file($f) && !is_link($f) && filesize($f) < 128 ? trim((string)@file_get_contents($f)) : '';
    return preg_match(UNBOX_UUID, $id) ? $id : '';
}

// The newest conversations (UNBOX_CONV_MAX, the current one always included; empty
// ones left out): id, title, lines (see unbox_conv_read), last change (unix time), current.
function unbox_conversations($name) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c) || empty($c['State']['Running'])) return [false, "$name is not running."];
    if (!unbox_conv_supported($name)) return [true, ['supported' => false]];
    $dir = unbox_conv_dir(unbox_mount($c, '/home/claude'));
    $cur = unbox_conv_current($c);
    $files = [];
    foreach ($dir !== '' ? (glob("$dir/*.jsonl") ?: []) : [] as $f)
        if (preg_match(UNBOX_UUID, basename($f, '.jsonl')) && is_file($f) && !is_link($f)) $files[$f] = filemtime($f);
    arsort($files);
    @mkdir(UNBOX_CONV_CACHE, 0700, true);
    $cfile = UNBOX_CONV_CACHE . "/$name.json";
    $cache = json_decode((string)@file_get_contents($cfile), true) ?: [];
    $keep = []; $list = [];
    foreach ($files as $f => $mtime) {
        $id = basename($f, '.jsonl');
        if (count($list) >= UNBOX_CONV_MAX && $id !== $cur) continue;
        $size = filesize($f);
        $e = $cache[$id] ?? null;
        if (!$e || $e['mtime'] !== $mtime || $e['size'] !== $size || !isset($e['reply']))
            $e = ['mtime' => $mtime, 'size' => $size] + unbox_conv_read($f);
        $keep[$id] = $e;
        if ($e['first'] === '' && $e['title'] === '' && $id !== $cur) continue;
        $list[] = ['id' => $id, 'title' => $e['title'], 'first' => $e['first'], 'last' => $e['last'], 'reply' => $e['reply'],
                   'time' => $mtime, 'current' => $id === $cur];
    }
    @file_put_contents($cfile, json_encode($keep));
    $s = unbox_claude_session($c);
    return [true, ['supported' => true, 'busy' => $s && ($s['status'] ?? 'idle') !== 'idle', 'list' => $list]];
}

// ---------- updates Claude hasn't loaded ----------
// What Claude reads only when it starts (its rules) and Unbox changed: per sandbox, what
// and when. The sandbox row offers a restart while the running Claude started before.

const UNBOX_APPLY          = '/var/run/unbox/apply';   // <name>.json: {what: unix time in ms}
const UNBOX_APPLY_RULES    = 'the Customs rules';
const UNBOX_APPLY_CLAUDEMD = 'the Customs part of its CLAUDE.md';

function unbox_apply_note($name, $what) {
    @mkdir(UNBOX_APPLY, 0700, true);
    $f = UNBOX_APPLY . "/$name.json";
    $j = json_decode((string)@file_get_contents($f), true) ?: [];
    $j[$what] = (int)(microtime(true) * 1000);
    file_put_contents($f, json_encode($j));
}

// What the running Claude hasn't loaded yet, oldest first; [] while Claude isn't running.
function unbox_apply_waiting($name) {
    if (!($c = unbox_inspect($name)) || !($s = unbox_claude_session($c))) return [];
    unbox_claude_update($name, $c, $s);
    $j = json_decode((string)@file_get_contents(UNBOX_APPLY . "/$name.json"), true);
    if (!$j) return [];
    asort($j);
    return array_keys(array_filter($j, fn($t) => $t > ($s['startedAt'] ?? PHP_INT_MAX)));
}

// A Claude Code update: a newer version than the running one in ~/.local/share/claude/versions
// (host side), and Claude says on its screen that it's installed. The screen is read only
// while such a version is there and until it says so; that's then noted like the rest.
function unbox_claude_update($name, $c, $s) {
    $home = unbox_mount($c, '/home/claude');
    $run = (string)($s['version'] ?? '');
    if ($home === '' || $run === '') return;
    $new = $run;
    foreach (glob("$home/.local/share/claude/versions/*") ?: [] as $d) {
        $v = basename($d);
        if (preg_match('/^\d+(\.\d+)+$/', $v) && version_compare($v, $new, '>')) $new = $v;
    }
    if ($new === $run) return;
    $what = "Claude Code $new";
    $j = json_decode((string)@file_get_contents(UNBOX_APPLY . "/$name.json"), true) ?: [];
    if (($j[$what] ?? 0) > ($s['startedAt'] ?? PHP_INT_MAX)) return;
    if (!preg_match('/Update installed|Restart to update/i', unbox_screen($name))) return;
    // an older Claude Code version noted before is loaded or left behind: drop it
    foreach (array_keys($j) as $k) if (strncmp($k, 'Claude Code ', 12) === 0) unset($j[$k]);
    @mkdir(UNBOX_APPLY, 0700, true);
    file_put_contents(UNBOX_APPLY . "/$name.json", json_encode($j));
    unbox_apply_note($name, $what);
}

// Restarts Claude in the conversation it's in, so it loads what's waiting. $force: also
// while it's working (otherwise that's reported back, to ask first).
function unbox_restart_claude($name, $force) {
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c) || empty($c['State']['Running'])) return [false, "$name is not running."];
    $s = unbox_claude_session($c);
    if (!$s) return [false, "Claude isn't running in $name right now. Open the terminal to see why."];
    if (!$force && ($s['status'] ?? 'idle') !== 'idle') return [false, 'busy'];
    $id = unbox_conv_current($c);
    if ($id === '') return [false, "Claude's conversation in $name is unknown, so it can't be continued."];
    [$ok, $msg] = unbox_switch_conv($name, $id, true);
    return [$ok, $ok ? 'Claude restarted in the same conversation.' : $msg];
}

// Restarts Claude in conversation $id: ~/.switch-to names it, then the autostart
// loop's child is stopped (Claude, or the sleep before restarting it after a crash);
// the loop starts Claude again at once. Done when Claude runs in $id with Remote Control.
// $restart: also when Claude is in $id already.
function unbox_switch_conv($name, $id, $restart = false) {
    if (!is_string($id) || !preg_match(UNBOX_UUID, $id)) return [false, 'Unknown conversation.'];
    $c = unbox_inspect($name);
    if (!$c || !unbox_is_sandbox($c) || empty($c['State']['Running'])) return [false, "$name is not running."];
    $dir = unbox_conv_dir(unbox_mount($c, '/home/claude'));
    if ($dir === '' || !is_file("$dir/$id.jsonl")) return [false, 'This conversation no longer exists.'];
    if (!unbox_conv_supported($name)) return [false, "$name's image can't switch conversations yet. Update it on the Docker tab."];
    $s = unbox_claude_session($c);
    if (!$restart && $s && ($s['sessionId'] ?? '') === $id && !empty($s['bridgeSessionId'])) return [true, 'Claude is already in this conversation.'];
    $t = (int)(microtime(true) * 1000);
    // as the sandbox user, inside the sandbox: its home is written from there only
    $sh = 'printf "%s\n" "$1" > ~/.switch-to && loop=$(pgrep -of "^bash -c keep=") && pkill -TERM -P "$loop"'
        . ' || { rm -f ~/.switch-to; exit 1; }';
    [$rc] = unbox_sh('docker exec -u claude ' . escapeshellarg($name) . ' sh -c ' . escapeshellarg($sh) . ' _ ' . escapeshellarg($id));
    if ($rc !== 0) return [false, "Claude isn't running in $name right now, so there's nothing to switch. Open the terminal to see why."];
    for ($i = 0; $i < 60; $i++) {
        usleep(500000);
        $s = unbox_claude_session(unbox_inspect($name) ?: $c, $t);
        if (!$s) continue;
        if (($s['sessionId'] ?? '') !== $id) return [false, 'Claude started in another conversation. Open the terminal to see why.'];
        if (!empty($s['bridgeSessionId'])) return [true, 'Switched.'];
    }
    return [false, $s ? 'Claude is in the conversation, but Remote Control did not connect within 30 s.'
                      : 'Claude did not start again within 30 s. Open the terminal to see why.'];
}
