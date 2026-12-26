<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\Util;

$title = t('API tokens');
?>
<div class="head">
    <div><p class="crumb"><a href="<?= e($v->url('/settings')) ?>">← <?= e(t('Settings')) ?></a></p><h1><?= e(t('API tokens')) ?></h1></div>
</div>

<?php if ($newToken): ?>
    <div class="card highlight stack">
        <h2><?= e(t('New token – copy it now!')) ?></h2>
        <p><?= e(t('It is shown only this one time.')) ?></p>
        <p><code class="block big" id="newtoken"><?= e($newToken) ?></code> <button type="button" class="copy" data-copy="<?= e($newToken) ?>">⧉ <?= e(t('Copy')) ?></button></p>
    </div>
<?php endif; ?>

<div class="grid2">
    <section class="card stack">
        <h2><?= e(t('How to set up Bitwarden / Vaultwarden')) ?></h2>
        <ol class="steps">
            <li><?= t('Open the Bitwarden app, browser extension or desktop app → {a} → {b}.', ['a' => '<b>' . e(t('Generator')) . '</b>', 'b' => '<b>' . e(t('Username')) . '</b>']) ?></li>
            <li><?= t('Type: {a}, service: {b}.', ['a' => '<b>' . e(t('Forwarded email alias')) . '</b>', 'b' => '<b>Addy.io</b>']) ?></li>
            <li><b><?= e(t('Email domain:')) ?></b> <code><?= e($domain) ?></code></li>
            <li><b><?= e(t('API access token:')) ?></b> <?= e(t('the token from this page.')) ?></li>
            <li><b><?= e(t('Self-hosted server URL:')) ?></b> <code><?= e($baseUrl) ?></code> <button type="button" class="copy" data-copy="<?= e($baseUrl) ?>">⧉</button></li>
            <li><?= t('Tap “Generate” – the alias appears immediately under {link}.', ['link' => '<a href="' . e($v->url('/aliases')) . '">' . e(t('Aliases')) . '</a>']) ?></li>
        </ol>
        <p class="muted small"><?= e(t('Vaultwarden itself needs nothing for this: the generator runs in the Bitwarden apps. The web vault has no field for a self-hosted server URL – use the type “Catch-all email” with the same domain there (thanks to catch-all this works as well).')) ?></p>
    </section>

    <section class="card stack">
        <h2><?= e(t('addy.io apps (Android, iOS, browser extension)')) ?></h2>
        <ol class="steps">
            <li><?= e(t('Install the official addy.io app or browser extension.')) ?></li>
            <li><?= e(t('Choose to use your own (self-hosted) instance and enter this address:')) ?> <code><?= e($baseUrl) ?></code> <button type="button" class="copy" data-copy="<?= e($baseUrl) ?>">⧉</button></li>
            <li><?= e(t('Log in with your Catchalias user name and password (and the code from your authenticator app, if two-factor login is on) – or paste an API token from this page.')) ?></li>
        </ol>
        <p class="muted small"><?= e(t('Logging in creates a token named after the device; revoke it here to log the device out. Usernames, rules and GPG encryption do not exist in Catchalias – the apps show these sections empty.')) ?></p>
    </section>

    <section class="card stack">
        <h2><?= e(t('Create a token')) ?></h2>
        <form method="post" action="<?= e($v->url('/settings/tokens')) ?>" class="row">
            <?= $v->csrfField() ?>
            <input name="name" placeholder="<?= e(t('Name, e.g. Bitwarden phone')) ?>" maxlength="100" class="grow">
            <button class="btn primary" type="submit"><?= e(t('Create')) ?></button>
        </form>
        <?php if ($tokens === []): ?>
            <p class="muted"><?= e(t('No tokens yet.')) ?></p>
        <?php else: ?>
            <table class="table compact">
                <thead><tr><th><?= e(t('Name')) ?></th><th><?= e(t('Created')) ?></th><th><?= e(t('Last used')) ?></th><th><?= e(t('Expires')) ?></th><th></th></tr></thead>
                <tbody>
                <?php foreach ($tokens as $tk): ?>
                    <tr>
                        <td><?= e($tk['name']) ?></td>
                        <td class="nowrap muted"><?= e(Util::formatTime((int)$tk['created_at'], false)) ?></td>
                        <td class="nowrap muted"><?= e(Util::ago($tk['last_used_at'] ? (int)$tk['last_used_at'] : null)) ?></td>
                        <td class="nowrap muted"><?= $tk['expires_at'] ? e(Util::formatTime((int)$tk['expires_at'], false)) : e(t('never')) ?></td>
                        <td class="right">
                            <form method="post" action="<?= e($v->url('/settings/tokens')) ?>">
                                <?= $v->csrfField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$tk['id'] ?>">
                                <button class="btn small danger" data-confirm="<?= e(t('Revoke this token? Devices using it (Bitwarden, addy.io apps) are then logged out.')) ?>"><?= e(t('Revoke')) ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>
