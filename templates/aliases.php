<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\Util;
use Catchalias\Web\View;

$title = t('Aliases');
$query = array_filter($filter, static fn($x) => $x !== '' && $x !== 0);
$return = '/aliases' . ($query ? '?' . http_build_query($query + ['page' => $page]) : '');
?>
<div class="head">
    <h1><?= e(t('Aliases')) ?> <span class="muted">(<?= (int)$total ?>)</span></h1>
    <div class="actions"><a class="btn primary" href="<?= e($v->url('/aliases/new')) ?>">+ <?= e(t('New alias')) ?></a></div>
</div>

<form method="get" action="<?= e($v->url('/aliases')) ?>" class="filters">
    <input type="search" name="q" value="<?= e($filter['q']) ?>" placeholder="<?= e(t('Search (address, description)…')) ?>">
    <select name="status">
        <option value=""><?= e(t('Active + inactive')) ?></option>
        <?php foreach (['active' => t('Active only'), 'inactive' => t('Inactive only'), 'deleted' => t('Deleted'), 'all' => t('All')] as $k => $l): ?>
            <option value="<?= e($k) ?>" <?= $filter['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="label">
        <option value=""><?= e(t('All labels')) ?></option>
        <?php foreach ($labels as $l): ?>
            <option value="<?= (int)$l['id'] ?>" <?= $filter['label'] === (int)$l['id'] ? 'selected' : '' ?>><?= e($l['name']) ?> (<?= (int)$l['alias_count'] ?>)</option>
        <?php endforeach; ?>
    </select>
    <?php if (count($domains) > 1): ?>
        <select name="domain">
            <option value=""><?= e(t('All domains')) ?></option>
            <?php foreach ($domains as $d): ?><option <?= $filter['domain'] === $d ? 'selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?>
        </select>
    <?php endif; ?>
    <select name="via">
        <option value=""><?= e(t('Any origin')) ?></option>
        <?php foreach (['api' => t('Bitwarden/API'), 'app' => t('addy.io app'), 'catchall' => t('Catch-all'), 'manual' => t('Manual')] as $k => $l): ?>
            <option value="<?= e($k) ?>" <?= $filter['via'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="sort">
        <?php foreach (['' => t('Newest first'), 'oldest' => t('Oldest first'), 'activity' => t('Recent activity'), 'forwarded' => t('Most forwarded'), 'blocked' => t('Most blocked'), 'email' => t('Alphabetical')] as $k => $l): ?>
            <option value="<?= e($k) ?>" <?= $filter['sort'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn" type="submit"><?= e(t('Filter')) ?></button>
    <?php if ($query): ?><a class="btn ghost" href="<?= e($v->url('/aliases')) ?>"><?= e(t('Reset')) ?></a><?php endif; ?>
</form>

<?php if ($rows === []): ?>
    <div class="card empty">
        <p><?= e(t('No aliases found.')) ?></p>
        <p class="muted"><?= e(t('Aliases are created via Bitwarden (API), manually, or automatically as soon as a mail arrives for a new address on your domain.')) ?></p>
    </div>
<?php else: ?>
<form method="post" action="<?= e($v->url('/aliases/bulk')) ?>" id="bulk">
    <?= $v->csrfField() ?>
    <input type="hidden" name="return" value="<?= e($return) ?>">
    <div class="bulkbar">
        <label class="check"><input type="checkbox" data-check-all="ids[]"> <?= e(t('All')) ?></label>
        <select name="action">
            <option value=""><?= e(t('Action for selection…')) ?></option>
            <option value="activate"><?= e(t('Activate')) ?></option>
            <option value="deactivate"><?= e(t('Deactivate')) ?></option>
            <option value="delete"><?= e(t('Delete')) ?></option>
            <option value="label_add"><?= e(t('Add label')) ?></option>
            <option value="label_remove"><?= e(t('Remove label')) ?></option>
        </select>
        <select name="label_id">
            <option value=""><?= e(t('(label)')) ?></option>
            <?php foreach ($labels as $l): ?><option value="<?= (int)$l['id'] ?>"><?= e($l['name']) ?></option><?php endforeach; ?>
        </select>
        <button class="btn" type="submit"><?= e(t('Apply')) ?></button>
    </div>
    <div class="table-wrap">
    <table class="table aliases">
        <thead><tr><th></th><th><?= e(t('Address')) ?></th><th><?= e(t('Labels')) ?></th><th><?= e(t('Status')) ?></th><th class="num" title="<?= e(t('forwarded / blocked / replies')) ?>">↪ / ⛔ / ↩</th><th><?= e(t('Activity')) ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $a): ?>
            <tr class="st-<?= e($a['status']) ?>">
                <td><input type="checkbox" name="ids[]" value="<?= (int)$a['id'] ?>"></td>
                <td>
                    <?php if ((int)($a['pinned'] ?? 0) === 1): ?><span title="<?= e(t('Pinned')) ?>">📌</span><?php endif; ?>
                    <a class="addr" href="<?= e($v->url('/aliases/' . $a['id'])) ?>"><?= e($a['email']) ?></a>
                    <button type="button" class="copy" data-copy="<?= e($a['email']) ?>" title="<?= e(t('Copy')) ?>">⧉</button>
                    <?php if ($a['description']): ?><div class="muted small trunc"><?= e($a['description']) ?></div><?php endif; ?>
                </td>
                <td><?php foreach ($a['labels'] as $l) { echo View::labelChip($l), ' '; } ?></td>
                <td><?= View::statusBadge($a['status']) ?></td>
                <td class="num nowrap"><?= (int)$a['emails_forwarded'] ?> / <?= (int)$a['emails_blocked'] ?> / <?= (int)$a['emails_replied'] + (int)$a['emails_sent'] ?></td>
                <td class="nowrap muted" title="<?= e(t('Created {time}', ['time' => Util::formatTime((int)$a['created_at'])])) ?>"><?= e(Util::ago($a['last_received_at'] ? (int)$a['last_received_at'] : null)) ?></td>
                <td class="nowrap right">
                    <?php if ($a['status'] === 'active'): ?>
                        <button class="btn small" form="st-<?= (int)$a['id'] ?>" name="action" value="deactivate"><?= e(t('Deactivate')) ?></button>
                    <?php elseif ($a['status'] === 'inactive'): ?>
                        <button class="btn small ok" form="st-<?= (int)$a['id'] ?>" name="action" value="activate"><?= e(t('Activate')) ?></button>
                    <?php else: ?>
                        <button class="btn small" form="st-<?= (int)$a['id'] ?>" name="action" value="restore"><?= e(t('Restore')) ?></button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</form>
<?php foreach ($rows as $a): ?>
    <form id="st-<?= (int)$a['id'] ?>" method="post" action="<?= e($v->url('/aliases/' . $a['id'] . '/status')) ?>" hidden>
        <?= $v->csrfField() ?><input type="hidden" name="return" value="<?= e($return) ?>">
    </form>
<?php endforeach; ?>
<?= $v->pager($total, $page, 50, '/aliases', $query) ?>
<?php endif; ?>
