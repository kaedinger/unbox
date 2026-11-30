<?php
/* Unbox - output to Unraid's Docker dialog (openDocker), for the scripts in ../scripts.
 * The messages follow dynamix.docker.manager/scripts/update_container. */

$docroot = '/usr/local/emhttp';
require_once "$docroot/webGui/include/Wrappers.php";
$_SERVER['REQUEST_URI'] = '';
require_once "$docroot/plugins/dynamix.docker.manager/include/DockerClient.php";
require_once "$docroot/webGui/include/publish.php";
require_once __DIR__ . '/lib.php';

function ub_write(...$messages) { foreach ($messages as $m) publish('docker', $m, 1, false); }

function ub_dialog_start() {
    ub_write("<style>.logLine{font-family:bitstream!important;font-size:1.2rem!important;margin:0;padding:0}"
        . "fieldset.docker{border:solid thin;margin-top:8px}legend{font-size:1.1rem!important;font-weight:bold}</style>"
        . "<p class='logLine'></p>");
}

// A titled box with "Please wait" in it; returns its id for ub_stop_wait().
function ub_section($title) {
    $wait = mt_rand();
    ub_write("addLog\0<fieldset class='docker'><legend>" . htmlspecialchars($title) . "</legend><p class='logLine'></p>"
        . "<span id='wait-$wait'>Please wait </span></fieldset>", "show_Wait\0$wait");
    return $wait;
}
function ub_stop_wait($wait) { ub_write("stop_Wait\0$wait"); }
function ub_log($html) { ub_write("addLog\0$html"); }
function ub_dialog_end() { ub_write('_DONE_', ''); }

// Pulls $image with the Docker tab's per-layer progress and records its digest, so the
// Docker tab's update check knows it. Returns '' or the error.
function ub_pull($image) {
    if (!preg_match('/:[^\/:\s]+$/', $image)) $image .= ':latest';
    $DockerClient = new DockerClient();
    $DockerUpdate = new DockerUpdate();
    $wait = ub_section("Pulling image: $image");
    $totals = []; $last = []; $error = '';
    $DockerClient->pullImage($image, function ($line) use (&$totals, &$last, &$wait, &$error, $image, $DockerClient, $DockerUpdate) {
        $c = json_decode($line, true);
        $id = $c['id'] ?? ''; $status = $c['status'] ?? '';
        if (isset($c['error'])) $error = $c['error'];
        if ($wait !== false) { ub_stop_wait($wait); $wait = false; }
        if ($status === '') return;
        if ($id === '') {
            if (strpos($status, 'Status: ') === 0) ub_log(htmlspecialchars($status));
            if (strpos($status, 'Digest: ') === 0) $DockerUpdate->setUpdateStatus($image, substr($status, 8));
            return;
        }
        $prev = $last[$id] ?? '';
        if ($status === 'Waiting') {
            // omitted, like the Docker tab
        } elseif ($status === 'Downloading') {
            if ($prev !== $status) ub_write("addToID\0$id\0" . htmlspecialchars($status));
            $total = $c['progressDetail']['total'] ?? 0; $cur = $c['progressDetail']['current'] ?? 0;
            if ($total > 0) {
                $totals[$id] = $total;
                ub_write("progress\0$id\0 " . round($cur / $total * 100) . "% of " . $DockerClient->formatBytes($total));
            } else {
                $totals[$id] = $cur;
                ub_write("progress\0$id\0" . $DockerClient->formatBytes($cur));
            }
        } else {
            if ($prev === 'Downloading') ub_write("progress\0$id\0 100% of " . $DockerClient->formatBytes($totals[$id] ?? 0));
            if ($prev !== $status) ub_write("addToID\0" . ($id === 'latest' ? mt_rand() : $id) . "\0" . htmlspecialchars($status));
        }
        $last[$id] = $status;
    });
    if ($wait !== false) ub_stop_wait($wait);
    ub_log("<br><b>TOTAL DATA PULLED:</b> " . $DockerClient->formatBytes(array_sum($totals)));
    if ($error !== '') ub_log("<br><span class='error'><b>Error:</b> " . htmlspecialchars($error) . "</span>");
    return $error;
}
