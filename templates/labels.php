<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\Store\Labels;

$title = t('Labels');
?>
<div class="head"><h1><?= e(t('Labels')) ?></h1></div>
<form method="post" action="<?= e($v->url('/labels')) ?>" class="card row">
    <?= $v->csrfField() ?>
    <input name="name" placeholder="<?= e(t('New label, e.g. Shopping')) ?>" maxlength="100" required class="grow">
    <input type="color" name="color" value="<?= e(Labels::COLORS[array_rand(Labels::COLORS)]) ?>" title="<?= e(t('Colour')) ?>">
    <button class="btn primary" type="submit"><?= e(t('Create')) ?></button>
</form>
<?php if ($labels === []): ?>
    <div class="card empty"><p class="muted"><?= e(t('No labels yet. Labels let you group aliases, e.g. “Shopping”, “Newsletters”, “Government”.')) ?></p></div>
<?php else: ?>
<div class="card">
    <table class="table">
        <thead><tr><th><?= e(t('Label')) ?></th><th><?= e(t('Name & colour')) ?></th><th class="num"><?= e(t('Aliases')) ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($labels as $l): ?>
            <tr>
                <td><a href="<?= e($v->url('/aliases', ['label' => (int)$l['id']])) ?>" class="chip" style="--c:<?= e($l['color']) ?>"><?= e($l['name']) ?></a></td>
                <td>
                    <form method="post" action="<?= e($v->url('/labels/' . $l['id'])) ?>" class="row tight">
                        <?= $v->csrfField() ?>
                        <input name="name" value="<?= e($l['name']) ?>" maxlength="100" required>
                        <input type="color" name="color" value="<?= e($l['color']) ?>">
                        <button class="btn small" type="submit"><?= e(t('Save')) ?></button>
                        <button class="btn small danger" name="action" value="delete" data-confirm="<?= e(t('Delete this label? The aliases are kept.')) ?>"><?= e(t('Delete')) ?></button>
                    </form>
                </td>
                <td class="num"><?= (int)$l['alias_count'] ?></td>
                <td></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
