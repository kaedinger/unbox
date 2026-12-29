<?php
/* Unbox - POST action handler, called via $.post() from Unbox.php. Returns JSON. */

require_once __DIR__ . '/lib.php';
header('Content-Type: application/json');
set_time_limit(600);
ignore_user_abort(true);

$a    = $_POST['action'] ?? '';
$name = $_POST['name'] ?? '';
$res  = [false, 'Unknown action.'];

switch ($a) {
case 'list':
    echo json_encode(['ok' => true, 'sandboxes' => unbox_sandboxes()]);
    exit;

case 'setup':
    $cfg = unbox_cfg();
    if (($_POST['mode'] ?? '') === 'new') {
        $share = trim($_POST['share'] ?? '');
        $res = unbox_create_share($share, $_POST['pool'] ?? '');
        if (!$res[0]) break;
    } else {
        $share = $_POST['share'] ?? '';
        if (!array_key_exists($share, unbox_shares())) { $res = [false, 'Unknown share.']; break; }
        if (!array_key_exists($share, unbox_usable_shares())) { $res = [false, "Share $share holds more than sandboxes."]; break; }
        $res = [true, "New sandboxes go to share $share."];
    }
    $cfg['SHARE'] = $share;
    unbox_save_cfg($cfg);
    break;

case 'convs_on':
    $cfg = unbox_cfg();
    $cfg['CONVERSATIONS'] = ($_POST['on'] ?? '') === '1' ? '1' : '0';
    unbox_save_cfg($cfg);
    $res = [true, ''];
    break;

case 'convs_line':
    $cfg = unbox_cfg();
    $cfg['CONV_LINE'] = in_array($_POST['line'] ?? '', ['last', 'first', 'reply'], true) ? $_POST['line'] : 'last';
    unbox_save_cfg($cfg);
    $res = [true, ''];
    break;

case 'customs_along':
    $cfg = unbox_cfg();
    $cfg['CUSTOMS_ALONG'] = ($_POST['on'] ?? '') === '1' ? '1' : '0';
    unbox_save_cfg($cfg);
    $res = [true, ''];
    break;

case 'terminal':
    $res = unbox_terminal($name);
    break;

case 'attach':
    $res = unbox_attach($name);
    break;

case 'finish':
    $res = unbox_finish($name);
    break;

case 'rc':
    $res = unbox_session_url($name);
    break;

case 'rcstart':
    $res = unbox_start_rc($name);
    break;

case 'login':        // the sign-in link as the message
    $res = unbox_login($name);
    break;

case 'login_code':
    $res = unbox_login_code($name, $_POST['code'] ?? '');
    break;

case 'login_cancel':
    $res = unbox_login_cancel($name);
    break;

case 'create':
    [$bk, $err] = unbox_backup_input($_POST['backup_ws'] ?? '0', $_POST['backup_secrets'] ?? '0', $_POST['backup_keep'] ?? UNBOX_BK_KEEP);
    $res = $bk === null ? [false, $err]
         : unbox_create(trim($name), trim($_POST['allow'] ?? ''), unbox_mem_unit($_POST['memory'] ?? ''), trim($_POST['cpus'] ?? ''),
                        ($_POST['continue'] ?? '1') !== '0', $bk);
    break;

case 'created':
    $res = unbox_create_done($name);
    break;

case 'edit':
    [$bk, $err] = unbox_backup_input($_POST['backup_ws'] ?? '0', $_POST['backup_secrets'] ?? '0', $_POST['backup_keep'] ?? UNBOX_BK_KEEP);
    $res = $bk === null ? [false, $err]
         : unbox_edit($name, trim($_POST['new'] ?? ''), trim($_POST['allow'] ?? ''), unbox_mem_unit($_POST['memory'] ?? ''), trim($_POST['cpus'] ?? ''),
                      ($_POST['continue'] ?? '1') !== '0', $bk);
    break;

case 'remove':
    $res = unbox_remove($name, ($_POST['delete_data'] ?? '') === '1');
    break;

case 'start':
case 'stop':
    $res = unbox_start_stop($name, $a === 'start');
    break;

case 'autostart':
    $res = unbox_set_autostart($name, ($_POST['on'] ?? '') === '1');
    break;

case 'convs':
    [$ok, $r] = unbox_conversations($name);
    echo json_encode($ok ? ['ok' => true] + $r : ['ok' => false, 'message' => $r]);
    exit;

case 'switch':
    $res = unbox_switch_conv($name, $_POST['id'] ?? '');
    break;

case 'restart_claude':   // "busy" as the message: Claude is working, ask first (force=1)
    $res = unbox_restart_claude($name, ($_POST['force'] ?? '') === '1');
    break;

case 'customs':
    require_once __DIR__ . '/customs.php';
    $res = customs_switch($name, $_POST['do'] ?? '');
    break;

case 'customs_counts':   // open/closed and waiting, for the Unbox page (status files only, no docker)
    require_once __DIR__ . '/customs.php';
    $st = [];
    foreach ((array)($_POST['names'] ?? []) as $nm)
        if (unbox_valid_name($nm)) $st[$nm] = ['open' => customs_is_open($nm), 'pending' => customs_status($nm)['pending']];
    echo json_encode(['ok' => true, 'status' => $st]);
    exit;

case 'customs_list':
    require_once __DIR__ . '/customs.php';
    echo json_encode(customs_list($name), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;

case 'customs_item':
    require_once __DIR__ . '/customs.php';
    echo json_encode(customs_item($name, $_POST['id'] ?? ''), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;

case 'customs_file':
    require_once __DIR__ . '/customs.php';
    echo json_encode(customs_file_view($_POST['path'] ?? '', min(10000, max(0, (int)($_POST['tail'] ?? 0)))),
                     JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;

case 'customs_cmds':
    require_once __DIR__ . '/customs.php';
    if (($_POST['release'] ?? '') === '1') customs_cmds_hold(false);   // Reload: the user keeps the saved version
    [, $errors, $text] = customs_cmds();
    echo json_encode(['ok' => true, 'text' => $text, 'errors' => $errors, 'file' => CUSTOMS_CMDS, 'saved' => is_file(CUSTOMS_CMDS),
                      'held' => customs_cmds_hold()],
                     JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;

case 'customs_cmds_save':
    require_once __DIR__ . '/customs.php';
    $res = customs_cmds_save($_POST['text'] ?? '');
    break;

case 'customs_approved':
    require_once __DIR__ . '/customs.php';
    echo json_encode(customs_approved_list($name), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;

case 'customs_approved_remove':
    require_once __DIR__ . '/customs.php';
    $res = customs_approved_remove($name, (string)($_POST['key'] ?? ''));
    break;

case 'customs_forget':
    require_once __DIR__ . '/customs.php';
    $res = customs_forget($name, ($_POST['all'] ?? '') === '1' ? 'all' : [(string)($_POST['id'] ?? '')]);
    break;

case 'customs_decide':
    require_once __DIR__ . '/customs.php';
    $res = customs_decide($name, $_POST['id'] ?? '', $_POST['decision'] ?? '', $_POST['note'] ?? '');
    break;
}

echo json_encode(['ok' => $res[0], 'message' => $res[1]]);
