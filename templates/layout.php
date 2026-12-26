<?php
/** @var \Catchalias\Web\View $v */
/** @var string $content */
$nav = [
    'dashboard' => ['/', t('Dashboard')],
    'aliases' => ['/aliases', t('Aliases')],
    'labels' => ['/labels', t('Labels')],
    'blocklist' => ['/blocklist', t('Blocklist')],
    'recipients' => ['/recipients', t('Recipients')],
    'mailbox' => ['/mailbox', t('Mailbox')],
    'events' => ['/events', t('Log')],
    'settings' => ['/settings', t('Settings')],
];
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
<body>
<header class="top">
    <div class="top-inner">
        <a class="brand" href="<?= e($v->url('/')) ?>"><span class="logo">@</span> Catchalias</a>
        <button class="nav-toggle" type="button" data-toggle="nav" aria-label="<?= e(t('Menu')) ?>">☰</button>
        <nav id="nav">
            <?php foreach ($nav as $key => [$href, $label]): ?>
                <a href="<?= e($v->url($href)) ?>" class="<?= $v->active === $key ? 'active' : '' ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
            <form method="post" action="<?= e($v->url('/logout')) ?>" class="logout">
                <?= $v->csrfField() ?>
                <button type="submit" class="link"><?= e(t('Log out')) ?></button>
            </form>
        </nav>
    </div>
</header>
<main class="wrap">
    <?php foreach ($flash as [$type, $msg]): ?>
        <div class="flash <?= e($type) ?>"><?= e($msg) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
</main>
<footer class="foot">Catchalias <?= e(CATCHALIAS_VERSION) ?></footer>
</body>
</html>
