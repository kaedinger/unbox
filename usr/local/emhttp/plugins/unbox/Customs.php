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
</main>
<?php if ($ok): ?><script src="customs.js?v=<?= $v('customs.js') ?>"></script><?php endif; ?>
</body>
</html>
