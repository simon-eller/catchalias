<?php
/** @var \Catchalias\Web\View $v */
/** @var string $content */
?><!doctype html>
<html lang="<?= e(\Catchalias\I18n::locale()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e(($title ?? '') !== '' ? $title . ' · Catchalias' : 'Catchalias') ?></title>
    <link rel="stylesheet" href="<?= e($v->asset('app.css')) ?>">
    <script src="<?= e($v->asset('app.js')) ?>" defer></script>
</head>
<body class="bare">
<main class="narrow">
    <div class="brand big"><span class="logo">@</span> Catchalias</div>
    <?php foreach ($flash as [$type, $msg]): ?>
        <div class="flash <?= e($type) ?>"><?= e($msg) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
</main>
</body>
</html>
