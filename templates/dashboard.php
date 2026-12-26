<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\Store\Events;
use Catchalias\Util;

$title = t('Dashboard');
$max = 1;
foreach ($daily as $d) {
    $max = max($max, $d['forwarded'] + $d['blocked'] + $d['replied']);
}
$runAge = isset($lastRun['time']) ? time() - (int)$lastRun['time'] : null;
$dayFmt = \Catchalias\I18n::locale() === 'de' ? 'd.m.' : 'M j';
?>
<div class="head">
    <h1><?= e(t('Dashboard')) ?></h1>
    <div class="actions">
        <a class="btn primary" href="<?= e($v->url('/aliases/new')) ?>">+ <?= e(t('New alias')) ?></a>
    </div>
</div>

<?php foreach ($warnings as $w): ?><div class="flash warn"><?= e(t('Configuration:')) ?> <?= e($w) ?></div><?php endforeach; ?>
<?php if ($recipientCount === 0): ?><div class="flash error"><?= e(t('No recipient has been added yet – mail cannot be forwarded.')) ?> <a href="<?= e($v->url('/recipients')) ?>"><?= e(t('Add a recipient')) ?></a></div><?php endif; ?>
<?php if ($runAge === null): ?>
    <div class="flash warn"><?= e(t('Processing has never run. Set up the cron job (see README) or start it under')) ?> <a href="<?= e($v->url('/mailbox')) ?>"><?= e(t('Mailbox')) ?></a>.</div>
<?php elseif ($runAge > 1800): ?>
    <div class="flash warn"><?= e(t('Last processing run: {ago} – is the cron job running?', ['ago' => Util::ago((int)$lastRun['time'])])) ?></div>
<?php endif; ?>
<?php if (($lastRun['status'] ?? '') === 'error'): ?><div class="flash error"><?= e(t('The last run failed: {error}', ['error' => $lastRun['message'] ?? ''])) ?></div><?php endif; ?>

<div class="stats">
    <a class="stat" href="<?= e($v->url('/aliases', ['status' => 'active'])) ?>"><b><?= (int)$stats['active'] ?></b><span><?= e(t('active aliases')) ?></span></a>
    <a class="stat" href="<?= e($v->url('/aliases', ['status' => 'inactive'])) ?>"><b><?= (int)$stats['inactive'] ?></b><span><?= e(t('inactive')) ?></span></a>
    <div class="stat"><b><?= (int)$stats['forwarded'] ?></b><span><?= e(t('forwarded')) ?></span></div>
    <div class="stat"><b><?= (int)$stats['blocked'] ?></b><span><?= e(t('blocked')) ?></span></div>
    <div class="stat"><b><?= (int)$stats['replied'] + (int)$stats['sent'] ?></b><span><?= e(t('replies / sent')) ?></span></div>
    <div class="stat"><b><?= (int)$stats['trackers'] ?></b><span><?= e(t('trackers removed')) ?></span></div>
</div>

<div class="grid2">
    <section class="card">
        <h2><?= e(t('Last 14 days')) ?></h2>
        <div class="chart" role="img" aria-label="<?= e(t('Mails per day')) ?>">
            <?php foreach ($daily as $day => $d): $sum = $d['forwarded'] + $d['blocked'] + $d['replied']; ?>
                <div class="bar" title="<?= e(date($dayFmt, (int)strtotime($day)) . ': ' . t('{f} forwarded, {b} blocked, {r} replies', ['f' => $d['forwarded'], 'b' => $d['blocked'], 'r' => $d['replied']])) ?>">
                    <div class="stack-bar" style="height:<?= round($sum / $max * 100) ?>%">
                        <?php if ($sum > 0): ?>
                            <i class="seg r" style="flex:<?= $d['replied'] ?>"></i>
                            <i class="seg b" style="flex:<?= $d['blocked'] ?>"></i>
                            <i class="seg f" style="flex:<?= $d['forwarded'] ?>"></i>
                        <?php endif; ?>
                    </div>
                    <small><?= e(date('d', (int)strtotime($day))) ?></small>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="legend"><i class="seg f"></i> <?= e(t('forwarded')) ?> <i class="seg b"></i> <?= e(t('blocked/refused')) ?> <i class="seg r"></i> <?= e(t('replies')) ?></p>
    </section>
    <section class="card">
        <h2><?= e(t('Processing')) ?></h2>
        <?php if ($runAge !== null): ?>
            <p><?= t('Last run: {ago} ({time}), {processed} processed, {pending} were in the inbox, took {duration} s.', [
                    'ago' => '<b>' . e(Util::ago((int)$lastRun['time'])) . '</b>',
                    'time' => e(Util::formatTime((int)$lastRun['time'])),
                    'processed' => (int)($lastRun['processed'] ?? 0),
                    'pending' => (int)($lastRun['pending'] ?? 0),
                    'duration' => e((string)($lastRun['duration'] ?? '?')),
                ]) ?></p>
        <?php else: ?>
            <p class="muted"><?= e(t('No run yet.')) ?></p>
        <?php endif; ?>
        <form method="post" action="<?= e($v->url('/mailbox/run')) ?>">
            <?= $v->csrfField() ?><input type="hidden" name="return" value="/">
            <button class="btn" type="submit"><?= e(t('Fetch & process now')) ?></button>
        </form>
        <h2 class="mt">Bitwarden / Vaultwarden</h2>
        <?php if ($tokenCount === 0): ?>
            <p><?= e(t('No API token yet.')) ?> <a href="<?= e($v->url('/settings/tokens')) ?>"><?= e(t('Create a token for Bitwarden →')) ?></a></p>
        <?php else: ?>
            <p class="muted"><?= e(t('{n} API token(s) active.', ['n' => $tokenCount])) ?> <a href="<?= e($v->url('/settings/tokens')) ?>"><?= e(t('Manage')) ?></a></p>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <div class="head small"><h2><?= e(t('Recent activity')) ?></h2><a href="<?= e($v->url('/events')) ?>"><?= e(t('Show all →')) ?></a></div>
    <?php if ($recent === []): ?>
        <p class="muted"><?= e(t('Nothing has happened yet.')) ?></p>
    <?php else: ?>
        <table class="table">
            <thead><tr><th><?= e(t('Time')) ?></th><th><?= e(t('Event')) ?></th><th><?= e(t('Alias')) ?></th><th><?= e(t('Sender')) ?></th><th><?= e(t('Subject / details')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($recent as $ev): ?>
                <tr>
                    <td class="nowrap" title="<?= e(Util::formatTime((int)$ev['created_at'])) ?>"><?= e(Util::ago((int)$ev['created_at'])) ?></td>
                    <td><span class="ev ev-<?= e($ev['type']) ?>"><?= e(Events::label($ev['type'])) ?></span></td>
                    <td><?php if ($ev['alias_id']): ?><a href="<?= e($v->url('/aliases/' . $ev['alias_id'])) ?>"><?= e($ev['alias_email'] ?? $ev['recipient']) ?></a><?php else: ?><?= e($ev['recipient'] ?? '') ?><?php endif; ?></td>
                    <td class="trunc"><?= e($ev['sender'] ?? '') ?></td>
                    <td class="trunc"><?= e($ev['subject'] ?? '') ?><?php if ($ev['detail']): ?><div class="muted small"><?= e($ev['detail']) ?></div><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
