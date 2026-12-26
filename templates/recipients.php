<?php
/** @var \Catchalias\Web\View $v */
$title = t('Recipients');
?>
<div class="head"><h1><?= e(t('Recipients')) ?></h1></div>
<p class="muted"><?= e(t('Your real mailboxes. Aliases forward to the default recipient unless you select others for an alias. You can only reply via aliases from these addresses.')) ?></p>
<p class="muted small"><?= e(t('“Pause” stops forwarding to a recipient without removing it from its aliases. “May reply/send” controls whether replies and new mails from this address are sent on via the alias.')) ?></p>
<form method="post" action="<?= e($v->url('/recipients')) ?>" class="card row">
    <?= $v->csrfField() ?>
    <input type="email" name="email" placeholder="me@example.com" required class="grow">
    <input name="label" placeholder="<?= e(t('Label (optional)')) ?>" maxlength="190">
    <label class="check"><input type="checkbox" name="default" value="1"> <?= e(t('Default')) ?></label>
    <button class="btn primary" type="submit"><?= e(t('Add')) ?></button>
</form>
<div class="card">
    <table class="table">
        <thead><tr><th><?= e(t('Address')) ?></th><th><?= e(t('Label')) ?></th><th class="num"><?= e(t('Aliases')) ?></th><th><?= e(t('Receives mail')) ?></th><th><?= e(t('May reply/send')) ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($recipients as $r): ?>
            <tr>
                <td><?= e($r['email']) ?> <?= $r['is_default'] ? '<span class="badge ok">' . e(t('Default')) . '</span>' : '' ?></td>
                <td><?= e($r['label'] ?? '') ?></td>
                <td class="num"><?= (int)$r['alias_count'] ?></td>
                <td>
                    <form method="post" action="<?= e($v->url('/recipients/' . $r['id'])) ?>" class="row tight">
                        <?= $v->csrfField() ?>
                        <?php if ((int)$r['active'] === 1): ?>
                            <span class="badge ok"><?= e(t('yes')) ?></span><?php if (!$r['is_default']): ?> <button class="btn small" name="action" value="deactivate"><?= e(t('Pause')) ?></button><?php endif; ?>
                        <?php else: ?>
                            <span class="badge warn"><?= e(t('paused')) ?></span> <button class="btn small ok" name="action" value="activate"><?= e(t('Resume')) ?></button>
                        <?php endif; ?>
                    </form>
                </td>
                <td>
                    <form method="post" action="<?= e($v->url('/recipients/' . $r['id'])) ?>" class="row tight">
                        <?= $v->csrfField() ?>
                        <?php if ((int)$r['can_reply_send'] === 1): ?>
                            <span class="badge ok"><?= e(t('yes')) ?></span> <button class="btn small" name="action" value="deny_reply"><?= e(t('Forbid')) ?></button>
                        <?php else: ?>
                            <span class="badge warn"><?= e(t('no')) ?></span> <button class="btn small" name="action" value="allow_reply"><?= e(t('Allow')) ?></button>
                        <?php endif; ?>
                    </form>
                </td>
                <td class="right">
                    <form method="post" action="<?= e($v->url('/recipients/' . $r['id'])) ?>" class="row tight end">
                        <?= $v->csrfField() ?>
                        <?php if (!$r['is_default']): ?><button class="btn small" name="action" value="default"><?= e(t('Make default')) ?></button><?php endif; ?>
                        <button class="btn small danger" name="action" value="delete" data-confirm="<?= e(t('Delete this recipient?')) ?>"><?= e(t('Delete')) ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
