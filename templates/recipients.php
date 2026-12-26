<?php
/** @var \Catchalias\Web\View $v */
$title = t('Recipients');
?>
<div class="head"><h1><?= e(t('Recipients')) ?></h1></div>
<p class="muted"><?= e(t('Your real mailboxes. Aliases forward to the default recipient unless you select others for an alias. You can only reply via aliases from these addresses.')) ?></p>
<form method="post" action="<?= e($v->url('/recipients')) ?>" class="card row">
    <?= $v->csrfField() ?>
    <input type="email" name="email" placeholder="me@example.com" required class="grow">
    <input name="label" placeholder="<?= e(t('Label (optional)')) ?>" maxlength="190">
    <label class="check"><input type="checkbox" name="default" value="1"> <?= e(t('Default')) ?></label>
    <button class="btn primary" type="submit"><?= e(t('Add')) ?></button>
</form>
<div class="card">
    <table class="table">
        <thead><tr><th><?= e(t('Address')) ?></th><th><?= e(t('Label')) ?></th><th class="num"><?= e(t('Aliases')) ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($recipients as $r): ?>
            <tr>
                <td><?= e($r['email']) ?> <?= $r['is_default'] ? '<span class="badge ok">' . e(t('Default')) . '</span>' : '' ?></td>
                <td><?= e($r['label'] ?? '') ?></td>
                <td class="num"><?= (int)$r['alias_count'] ?></td>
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
