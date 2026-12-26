<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\AliasGenerator;

$title = t('New alias');
$sel = $_POST['format'] ?? $defaultFormat;
?>
<div class="head"><h1><?= e(t('New alias')) ?></h1></div>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<form method="post" action="<?= e($v->url('/aliases/new')) ?>" class="card stack form-narrow">
    <?= $v->csrfField() ?>
    <label><?= e(t('Format')) ?>
        <select name="format" data-format-select>
            <?php foreach (AliasGenerator::FORMATS as $k => $l): ?>
                <option value="<?= e($k) ?>" <?= $sel === $k ? 'selected' : '' ?>><?= e(t($l)) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <div class="row" data-custom-local <?= $sel === 'custom' ? '' : 'hidden' ?>>
        <label class="grow"><?= e(t('Name (before the @)')) ?>
            <input name="local_part" value="<?= e($_POST['local_part'] ?? '') ?>" pattern="[a-z0-9._-]+" placeholder="<?= e(t('e.g. newspaper-subscription')) ?>">
        </label>
    </div>
    <label><?= e(t('Domain')) ?>
        <select name="domain">
            <?php foreach ($domains as $d): ?><option <?= ($_POST['domain'] ?? $defaultDomain) === $d ? 'selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?>
        </select>
    </label>
    <label><?= e(t('Description')) ?> <span class="muted"><?= e(t('(what is the alias for?)')) ?></span>
        <input name="description" value="<?= e($_POST['description'] ?? '') ?>" maxlength="1000" placeholder="<?= e(t('e.g. online shop XY')) ?>">
    </label>
    <label><?= e(t('Sender name for replies')) ?> <span class="muted"><?= e(t('(optional)')) ?></span>
        <input name="from_name" value="<?= e($_POST['from_name'] ?? '') ?>" maxlength="190">
    </label>
    <?php if ($labels): ?>
        <fieldset><legend><?= e(t('Labels')) ?></legend>
            <?php foreach ($labels as $l): ?>
                <label class="check"><input type="checkbox" name="labels[]" value="<?= (int)$l['id'] ?>"> <span class="chip" style="--c:<?= e($l['color']) ?>"><?= e($l['name']) ?></span></label>
            <?php endforeach; ?>
        </fieldset>
    <?php endif; ?>
    <?php if (count($recipients) > 1): ?>
        <fieldset><legend><?= e(t('Forward to')) ?> <span class="muted"><?= e(t('(nothing selected = default recipient)')) ?></span></legend>
            <?php foreach ($recipients as $r): ?>
                <label class="check"><input type="checkbox" name="recipients[]" value="<?= (int)$r['id'] ?>"> <?= e($r['email']) ?><?= $r['is_default'] ? ' <span class="muted">(' . e(t('default')) . ')</span>' : '' ?><?= (int)($r['active'] ?? 1) === 0 ? ' <span class="badge warn">' . e(t('paused')) . '</span>' : '' ?></label>
            <?php endforeach; ?>
        </fieldset>
    <?php endif; ?>
    <div><button class="btn primary" type="submit"><?= e(t('Create alias')) ?></button> <a class="btn ghost" href="<?= e($v->url('/aliases')) ?>"><?= e(t('Cancel')) ?></a></div>
</form>
