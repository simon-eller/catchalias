<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\Util;

$title = t('Mailbox');
?>
<div class="head">
    <h1><?= e(t('Catch-all mailbox')) ?></h1>
    <div class="actions">
        <form method="post" action="<?= e($v->url('/mailbox/run')) ?>">
            <?= $v->csrfField() ?><input type="hidden" name="return" value="/mailbox?folder=<?= e($folder) ?>">
            <button class="btn primary" type="submit"><?= e(t('Fetch & process now')) ?></button>
        </form>
    </div>
</div>
<?php if ($error): ?>
    <div class="flash error"><?= e(t('Mailbox not reachable: {error}', ['error' => $error])) ?><br><span class="small"><?= t('Check {key} in config/config.php (server, port 993/ssl, user name = full address).', ['key' => '<code>imap</code>']) ?></span></div>
<?php endif; ?>
<?php if ($lastRun): ?>
    <p class="muted small"><?= e(t('Last run {ago}:', ['ago' => Util::ago((int)($lastRun['time'] ?? 0))])) ?>
        <?= e(t('{n} processed', ['n' => (int)($lastRun['processed'] ?? 0)])) ?><?= !empty($lastRun['retry']) ? ', ' . e(t('{n} waiting for a retry', ['n' => (int)$lastRun['retry']])) : '' ?><?= !empty($lastRun['message']) ? ' – ' . e($lastRun['message']) : '' ?></p>
<?php endif; ?>

<?php if ($folders): ?>
<nav class="tabs">
    <?php foreach ($folders as $k => $f): ?>
        <a href="<?= e($v->url('/mailbox', ['folder' => $k === 'inbox' ? '' : $k])) ?>" class="<?= $folder === $k ? 'active' : '' ?>">
            <?= e($f['name']) ?> <span class="count"><?= (int)$f['messages'] ?></span>
        </a>
    <?php endforeach; ?>
</nav>
<p class="muted small"><?= e(t('IMAP folder:')) ?> <code><?= e($folders[$folder]['path'] ?? '') ?></code>
    <?= $folder === 'inbox' ? e(t('– mail stays here until the cron job processes it.')) : '' ?>
    <?= $folder === 'other' ? e(t('– mail sent directly to the catch-all mailbox (not to an alias).')) : '' ?>
    <?= $folder === 'errors' ? e(t('– mail that could not be processed (details in the log).')) : '' ?></p>

<div class="card">
<?php if ($messages === []): ?>
    <p class="muted"><?= e(t('No messages in this folder.')) ?></p>
<?php else: ?>
    <div class="table-wrap">
    <table class="table">
        <thead><tr><th><?= e(t('Date')) ?></th><th><?= e(t('From')) ?></th><th><?= e(t('To / alias')) ?></th><th><?= e(t('Subject')) ?></th><th class="num"><?= e(t('Size')) ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($messages as $m): ?>
            <tr class="<?= $m['seen'] ? '' : 'unseen' ?>">
                <td class="nowrap"><?= e(Util::formatTime($m['date'])) ?></td>
                <td class="trunc"><?= e($m['from']) ?></td>
                <td class="trunc"><?= e($m['to']) ?></td>
                <td class="trunc"><a href="<?= e($v->url('/mailbox/message', ['folder' => $folder, 'uid' => $m['uid']])) ?>"><?= e($m['subject'] !== '' ? $m['subject'] : t('(no subject)')) ?></a></td>
                <td class="num nowrap muted"><?= e(Util::formatBytes($m['size'])) ?></td>
                <td class="right nowrap">
                    <form method="post" action="<?= e($v->url('/mailbox/action')) ?>" class="row tight end">
                        <?= $v->csrfField() ?>
                        <input type="hidden" name="folder" value="<?= e($folder) ?>"><input type="hidden" name="uid" value="<?= (int)$m['uid'] ?>">
                        <input type="hidden" name="return" value="/mailbox?folder=<?= e($folder) ?>">
                        <?php if ($folder !== 'inbox'): ?><button class="btn small" name="action" value="reprocess" title="<?= e(t('Back to the inbox, will be processed again')) ?>"><?= e(t('Reprocess')) ?></button><?php endif; ?>
                        <button class="btn small ghost" name="action" value="block" title="<?= e(t('Block sender')) ?>"><?= e(t('Block')) ?></button>
                        <button class="btn small danger" name="action" value="delete" data-confirm="<?= e(t('Delete this message permanently?')) ?>"><?= e(t('Delete')) ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>
</div>
<?php endif; ?>

<details class="card">
    <summary><?= e(t('Test the connection')) ?></summary>
    <form method="post" action="<?= e($v->url('/mailbox/test')) ?>" class="row mt">
        <?= $v->csrfField() ?>
        <input type="email" name="test_to" placeholder="<?= e(t('Send a test mail to (optional) – checks SMTP')) ?>" class="grow">
        <button class="btn" type="submit"><?= e(t('Test IMAP (and SMTP)')) ?></button>
    </form>
</details>
