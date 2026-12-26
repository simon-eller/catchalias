<?php /** @var \Catchalias\Web\View $v */ $title = t('Log in'); ?>
<form method="post" action="<?= e($v->url('/login')) ?>" class="card stack">
    <?= $v->csrfField() ?>
    <h1><?= e(t('Log in')) ?></h1>
    <?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
    <label><?= e(t('Username')) ?>
        <input name="username" value="<?= e($username) ?>" autocomplete="username" required autofocus>
    </label>
    <label><?= e(t('Password')) ?>
        <input type="password" name="password" autocomplete="current-password" required>
    </label>
    <label><?= e(t('Verification code')) ?> <span class="muted"><?= e(t('(only with two-factor login)')) ?></span>
        <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="7">
    </label>
    <button class="btn primary" type="submit"><?= e(t('Log in')) ?></button>
</form>
