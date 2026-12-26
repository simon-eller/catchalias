<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\Util;

$title = t('Blocklist');
?>
<div class="head"><h1><?= e(t('Blocklist')) ?></h1></div>
<p class="muted"><?= t('Mail from blocked senders is silently discarded – for all aliases. A domain also blocks all its subdomains (e.g. {a} blocks {b}).', ['a' => '<code>spam.example</code>', 'b' => '<code>news.spam.example</code>']) ?></p>
<form method="post" action="<?= e($v->url('/blocklist')) ?>" class="card row">
    <?= $v->csrfField() ?>
    <input name="entry" value="<?= e($prefill) ?>" placeholder="<?= e(t('sender@example.com or example.com')) ?>" required class="grow">
    <input name="comment" placeholder="<?= e(t('Note (optional)')) ?>" maxlength="255" class="grow">
    <button class="btn primary" type="submit"><?= e(t('Block')) ?></button>
</form>
<?php if ($entries === []): ?>
    <div class="card empty"><p class="muted"><?= e(t('Nobody is blocked yet.')) ?></p></div>
<?php else: ?>
<div class="card">
    <table class="table">
        <thead><tr><th><?= e(t('Entry')) ?></th><th><?= e(t('Type')) ?></th><th><?= e(t('Note')) ?></th><th class="num"><?= e(t('Hits')) ?></th><th><?= e(t('Last')) ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($entries as $b): ?>
            <tr>
                <td><code><?= e($b['type'] === 'domain' ? '*@' . $b['value'] : $b['value']) ?></code></td>
                <td><?= e($b['type'] === 'domain' ? t('Domain') : t('Address')) ?></td>
                <td class="trunc"><?= e($b['comment'] ?? '') ?></td>
                <td class="num"><?= (int)$b['hits'] ?></td>
                <td class="muted nowrap"><?= e(Util::ago($b['last_hit_at'] ? (int)$b['last_hit_at'] : null)) ?></td>
                <td class="right">
                    <form method="post" action="<?= e($v->url('/blocklist/' . $b['id'] . '/delete')) ?>">
                        <?= $v->csrfField() ?><button class="btn small ghost" type="submit"><?= e(t('Unblock')) ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
