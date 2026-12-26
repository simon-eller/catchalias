<?php
/** @var \Catchalias\Web\View $v */
$title = t('Security');
?>
<div class="head">
    <div><p class="crumb"><a href="<?= e($v->url('/settings')) ?>">← <?= e(t('Settings')) ?></a></p><h1><?= e(t('Password & two-factor login')) ?></h1></div>
</div>
<div class="grid2">
    <form method="post" action="<?= e($v->url('/settings/security')) ?>" class="card stack">
        <?= $v->csrfField() ?><input type="hidden" name="action" value="password">
        <h2><?= e(t('Change password')) ?></h2>
        <label><?= e(t('Current password')) ?> <input type="password" name="current" required autocomplete="current-password"></label>
        <label><?= e(t('New password')) ?> <span class="muted"><?= e(t('(at least 12 characters)')) ?></span> <input type="password" name="new" required minlength="12" autocomplete="new-password"></label>
        <label><?= e(t('Repeat new password')) ?> <input type="password" name="new2" required minlength="12" autocomplete="new-password"></label>
        <div><button class="btn primary" type="submit"><?= e(t('Change')) ?></button></div>
    </form>

    <section class="card stack">
        <h2><?= e(t('Two-factor login (TOTP)')) ?></h2>
        <?php if ($hasTotp): ?>
            <p><span class="badge ok"><?= e(t('Active')) ?></span> <?= e(t('A 6-digit code is required when logging in.')) ?></p>
            <form method="post" action="<?= e($v->url('/settings/security')) ?>" class="stack">
                <?= $v->csrfField() ?><input type="hidden" name="action" value="totp_disable">
                <label><?= e(t('Password to confirm')) ?> <input type="password" name="current" required autocomplete="current-password"></label>
                <div><button class="btn danger" type="submit"><?= e(t('Deactivate')) ?></button></div>
            </form>
        <?php elseif ($pending !== ''): ?>
            <p><?= e(t('Enter this key in your authenticator app (e.g. Bitwarden/Vaultwarden, Aegis, Google Authenticator):')) ?></p>
            <p><code class="block big"><?= e(trim(chunk_split($pending, 4, ' '))) ?></code></p>
            <p class="muted small"><?= e(t('Or use this otpauth address:')) ?> <code class="block"><?= e($uri) ?></code></p>
            <form method="post" action="<?= e($v->url('/settings/security')) ?>" class="row">
                <?= $v->csrfField() ?><input type="hidden" name="action" value="totp_enable">
                <input name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="<?= e(t('6-digit code')) ?>" required maxlength="7">
                <button class="btn primary" type="submit"><?= e(t('Confirm & activate')) ?></button>
            </form>
        <?php else: ?>
            <p class="muted"><?= e(t('Additionally protects the web interface with a code from an authenticator app.')) ?></p>
            <form method="post" action="<?= e($v->url('/settings/security')) ?>">
                <?= $v->csrfField() ?><input type="hidden" name="action" value="totp_start">
                <button class="btn" type="submit"><?= e(t('Set up')) ?></button>
            </form>
        <?php endif; ?>
    </section>
</div>
