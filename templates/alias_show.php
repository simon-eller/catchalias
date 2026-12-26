<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\Store\Events;
use Catchalias\Util;
use Catchalias\Web\View;

$title = $alias['email'];
$id = (int)$alias['id'];
$via = ['api' => t('Bitwarden/API'), 'app' => t('addy.io app'), 'catchall' => t('Catch-all (automatic)'), 'manual' => t('Manual')][$alias['created_via']] ?? $alias['created_via'];
$pinned = (int)($alias['pinned'] ?? 0) === 1;
?>
<div class="head">
    <div>
        <p class="crumb"><a href="<?= e($v->url('/aliases')) ?>">← <?= e(t('Aliases')) ?></a></p>
        <h1 class="addr-title"><?= e($alias['email']) ?> <button type="button" class="copy" data-copy="<?= e($alias['email']) ?>" title="<?= e(t('Copy')) ?>">⧉</button></h1>
        <p><?= View::statusBadge($alias['status']) ?> <?php foreach ($alias['labels'] as $l) { echo View::labelChip($l), ' '; } ?>
            <span class="muted">· <?= e($via) ?> · <?= e(t('created {time}', ['time' => Util::formatTime((int)$alias['created_at'])])) ?></span></p>
    </div>
    <form method="post" action="<?= e($v->url('/aliases/' . $id . '/status')) ?>" class="actions">
        <?= $v->csrfField() ?>
        <button class="btn" name="action" value="<?= $pinned ? 'unpin' : 'pin' ?>" title="<?= e(t('Pinned aliases are shown first in the addy.io apps.')) ?>"><?= $pinned ? '📌 ' . e(t('Unpin')) : e(t('Pin')) ?></button>
        <?php if ($alias['status'] === 'active'): ?>
            <button class="btn" name="action" value="deactivate"><?= e(t('Deactivate')) ?></button>
            <button class="btn danger" name="action" value="delete" data-confirm="<?= e(t('Delete this alias? Mail to this address will then be refused.')) ?>"><?= e(t('Delete')) ?></button>
        <?php elseif ($alias['status'] === 'inactive'): ?>
            <button class="btn ok" name="action" value="activate"><?= e(t('Activate')) ?></button>
            <button class="btn danger" name="action" value="delete" data-confirm="<?= e(t('Delete this alias?')) ?>"><?= e(t('Delete')) ?></button>
        <?php else: ?>
            <button class="btn ok" name="action" value="restore"><?= e(t('Restore')) ?></button>
            <button class="btn danger" name="action" value="forget" data-confirm="<?= e(t('Forget permanently? Statistics, contacts and reply addresses will be lost.')) ?>"><?= e(t('Remove permanently')) ?></button>
        <?php endif; ?>
    </form>
</div>

<div class="stats">
    <div class="stat"><b><?= (int)$alias['emails_forwarded'] ?></b><span><?= e(t('forwarded')) ?></span></div>
    <div class="stat"><b><?= (int)$alias['emails_blocked'] ?></b><span><?= e(t('blocked/refused')) ?></span></div>
    <div class="stat"><b><?= (int)$alias['emails_replied'] ?></b><span><?= e(t('replies')) ?></span></div>
    <div class="stat"><b><?= (int)$alias['emails_sent'] ?></b><span><?= e(t('sent')) ?></span></div>
    <div class="stat"><b><?= (int)$alias['trackers_blocked'] ?></b><span><?= e(t('trackers removed')) ?></span></div>
    <div class="stat"><b class="smallb"><?= e(Util::ago($alias['last_received_at'] ? (int)$alias['last_received_at'] : null)) ?></b><span><?= e(t('last mail')) ?></span></div>
</div>

<div class="grid2">
    <form method="post" action="<?= e($v->url('/aliases/' . $id)) ?>" class="card stack">
        <?= $v->csrfField() ?>
        <h2><?= e(t('Edit')) ?></h2>
        <label><?= e(t('Description')) ?>
            <textarea name="description" rows="2" maxlength="1000"><?= e($alias['description'] ?? '') ?></textarea>
        </label>
        <label><?= e(t('Sender name for replies/sending')) ?>
            <input name="from_name" value="<?= e($alias['from_name'] ?? '') ?>" maxlength="190" placeholder="<?= e(t('empty = address only')) ?>">
        </label>
        <fieldset><legend><?= e(t('Labels')) ?></legend>
            <?php foreach ($labels as $l): ?>
                <label class="check"><input type="checkbox" name="labels[]" value="<?= (int)$l['id'] ?>" <?= in_array((int)$l['id'], $labelIds, true) ? 'checked' : '' ?>> <span class="chip" style="--c:<?= e($l['color']) ?>"><?= e($l['name']) ?></span></label>
            <?php endforeach; ?>
            <input name="new_label" placeholder="<?= e(t('+ new label')) ?>" maxlength="100" class="inline">
        </fieldset>
        <fieldset><legend><?= e(t('Forward to')) ?></legend>
            <?php foreach ($recipients as $r): ?>
                <label class="check"><input type="checkbox" name="recipients[]" value="<?= (int)$r['id'] ?>" <?= in_array((int)$r['id'], $recipientIds, true) ? 'checked' : '' ?>> <?= e($r['email']) ?><?= $r['is_default'] ? ' <span class="muted">(' . e(t('default')) . ')</span>' : '' ?><?= (int)($r['active'] ?? 1) === 0 ? ' <span class="badge warn">' . e(t('paused')) . '</span>' : '' ?></label>
            <?php endforeach; ?>
            <p class="muted small"><?= e(t('Currently:')) ?> <?= e(implode(', ', $effective) ?: t('– no recipient –')) ?><?= $recipientIds === [] ? ' (' . e(t('default')) . ')' : '' ?></p>
        </fieldset>
        <div><button class="btn primary" type="submit"><?= e(t('Save')) ?></button></div>
    </form>

    <section class="card">
        <h2><?= e(t('Replying & sending')) ?></h2>
        <?php if (!$repliesEnabled): ?>
            <p class="flash warn"><?= e(t('Replies via aliases are turned off in the settings.')) ?></p>
        <?php endif; ?>
        <p class="muted"><?= t('Simply reply to a forwarded mail – Catchalias sends it on with {alias} as the sender. Your real address stays hidden.', ['alias' => '<b>' . e($alias['email']) . '</b>']) ?></p>
        <h3><?= e(t('New mail via this alias')) ?></h3>
        <p class="muted small"><?= e(t('Enter the recipient, then write from your recipient address to the generated address.')) ?></p>
        <div class="row">
            <input type="email" placeholder="recipient@example.com" data-sendfrom-input data-local="<?= e($alias['local_part']) ?>" data-domain="<?= e($alias['domain']) ?>" class="grow">
        </div>
        <p><code data-sendfrom-output class="block">–</code> <button type="button" class="copy" data-copy-from="[data-sendfrom-output]">⧉</button></p>

        <h3><?= e(t('Contacts ({n})', ['n' => count($contacts)])) ?></h3>
        <?php if ($contacts === []): ?>
            <p class="muted"><?= e(t('Nobody has written to this alias yet.')) ?></p>
        <?php else: ?>
            <table class="table compact">
                <thead><tr><th><?= e(t('Sender')) ?></th><th class="num">↪</th><th class="num">↩</th><th><?= e(t('Last')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($contacts as $c): ?>
                    <tr>
                        <td class="trunc"><?= e($c['name'] ? $c['name'] . ' <' . $c['email'] . '>' : $c['email']) ?></td>
                        <td class="num"><?= (int)$c['emails_received'] ?></td>
                        <td class="num"><?= (int)$c['emails_replied'] ?></td>
                        <td class="nowrap muted"><?= e(Util::ago((int)($c['last_received_at'] ?: $c['last_replied_at'] ?: $c['created_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <div class="head small"><h2><?= e(t('Activity')) ?></h2><a href="<?= e($v->url('/events', ['alias' => $id])) ?>"><?= e(t('Show all →')) ?></a></div>
    <?php if ($events === []): ?>
        <p class="muted"><?= e(t('No events yet.')) ?></p>
    <?php else: ?>
        <table class="table">
            <thead><tr><th><?= e(t('Time')) ?></th><th><?= e(t('Event')) ?></th><th><?= e(t('Sender / recipient')) ?></th><th><?= e(t('Subject / details')) ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($events as $ev): ?>
                <tr>
                    <td class="nowrap" title="<?= e(Util::formatTime((int)$ev['created_at'])) ?>"><?= e(Util::ago((int)$ev['created_at'])) ?></td>
                    <td><span class="ev ev-<?= e($ev['type']) ?>"><?= e(Events::label($ev['type'])) ?></span></td>
                    <td class="trunc"><?= e($ev['sender'] ?? '') ?><?= $ev['type'] === 'replied' || $ev['type'] === 'sent' ? ' → ' . e($ev['recipient'] ?? '') : '' ?></td>
                    <td class="trunc"><?= e($ev['subject'] ?? '') ?><?php if ($ev['detail']): ?><div class="muted small"><?= e($ev['detail']) ?></div><?php endif; ?></td>
                    <td class="right">
                        <?php if (in_array($ev['type'], ['forwarded', 'discarded', 'bounced', 'rejected', 'spam'], true) && $ev['sender'] && str_contains((string)$ev['sender'], '@')): ?>
                            <a class="btn small ghost" href="<?= e($v->url('/blocklist', ['entry' => $ev['sender']])) ?>" title="<?= e(t('Block sender')) ?>"><?= e(t('Block')) ?></a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
