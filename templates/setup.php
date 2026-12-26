<?php /** @var \Catchalias\Web\View $v */ $title = t('Setup'); ?>
<form method="post" action="<?= e($v->url('/setup')) ?>" class="card stack">
    <?= $v->csrfField() ?>
    <h1><?= e(t('Initial setup')) ?></h1>
    <p class="muted"><?= t('Create the administrator account. You will find the setup code in {file} under {key}.', ['file' => '<code>config/config.php</code>', 'key' => '<code>app.setup_token</code>']) ?></p>
    <?php foreach ($warnings as $w): ?><div class="flash warn"><?= e($w) ?></div><?php endforeach; ?>
    <?php foreach ($errors as $err): ?><div class="flash error"><?= e($err) ?></div><?php endforeach; ?>
    <label><?= e(t('Setup code')) ?>
        <input name="setup_token" required autocomplete="off">
    </label>
    <label><?= e(t('Username')) ?>
        <input name="username" value="<?= e($_POST['username'] ?? '') ?>" required autocomplete="username">
    </label>
    <label><?= e(t('Password')) ?> <span class="muted"><?= e(t('(at least 12 characters)')) ?></span>
        <input type="password" name="password" required minlength="12" autocomplete="new-password">
    </label>
    <label><?= e(t('Repeat password')) ?>
        <input type="password" name="password2" required minlength="12" autocomplete="new-password">
    </label>
    <label><?= e(t('Your real email address')) ?> <span class="muted"><?= e(t('(mail is forwarded here)')) ?></span>
        <input type="email" name="recipient" value="<?= e($_POST['recipient'] ?? '') ?>" required placeholder="me@example.com">
    </label>
    <button class="btn primary" type="submit"><?= e(t('Set up')) ?></button>
</form>
