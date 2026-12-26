<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\Store\Events;
use Catchalias\Util;

$title = t('Log');
$query = array_filter($filter, static fn($x) => $x !== '' && $x !== 0);
?>
<div class="head"><h1><?= e(t('Log')) ?> <span class="muted">(<?= (int)$total ?>)</span></h1></div>
<form method="get" action="<?= e($v->url('/events')) ?>" class="filters">
    <input type="search" name="q" value="<?= e($filter['q']) ?>" placeholder="<?= e(t('Sender, recipient, subject…')) ?>">
    <select name="type">
        <option value=""><?= e(t('All events')) ?></option>
        <?php foreach (array_keys(Events::LABELS) as $k): ?><option value="<?= e($k) ?>" <?= $filter['type'] === $k ? 'selected' : '' ?>><?= e(Events::label($k)) ?></option><?php endforeach; ?>
    </select>
    <?php if ($filter['alias']): ?><input type="hidden" name="alias" value="<?= (int)$filter['alias'] ?>"><?php endif; ?>
    <button class="btn" type="submit"><?= e(t('Filter')) ?></button>
    <?php if ($query): ?><a class="btn ghost" href="<?= e($v->url('/events')) ?>"><?= e(t('Reset')) ?></a><?php endif; ?>
</form>
<div class="card">
<?php if ($rows === []): ?>
    <p class="muted"><?= e(t('No entries.')) ?></p>
<?php else: ?>
    <div class="table-wrap">
    <table class="table">
        <thead><tr><th><?= e(t('Time')) ?></th><th><?= e(t('Event')) ?></th><th><?= e(t('Alias')) ?></th><th><?= e(t('Sender')) ?></th><th><?= e(t('Recipient')) ?></th><th><?= e(t('Subject / details')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $ev): ?>
            <tr>
                <td class="nowrap"><?= e(Util::formatTime((int)$ev['created_at'])) ?></td>
                <td><span class="ev ev-<?= e($ev['type']) ?>"><?= e(Events::label($ev['type'])) ?></span></td>
                <td class="trunc"><?php if ($ev['alias_id']): ?><a href="<?= e($v->url('/aliases/' . $ev['alias_id'])) ?>"><?= e($ev['alias_email'] ?? '#' . $ev['alias_id']) ?></a><?php endif; ?></td>
                <td class="trunc"><?= e($ev['sender'] ?? '') ?></td>
                <td class="trunc"><?= e($ev['recipient'] ?? '') ?></td>
                <td class="trunc"><?= e($ev['subject'] ?? '') ?><?php if ($ev['detail']): ?><div class="muted small"><?= e($ev['detail']) ?></div><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>
</div>
<?= $v->pager($total, $page, 100, '/events', $query) ?>
