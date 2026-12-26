<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\Util;

$title = $subject !== '' ? $subject : t('Message');
?>
<div class="head">
    <div>
        <p class="crumb"><a href="<?= e($v->url('/mailbox', ['folder' => $folder === 'inbox' ? '' : $folder])) ?>">← <?= e(t('Mailbox')) ?></a></p>
        <h1><?= e($subject !== '' ? $subject : t('(no subject)')) ?></h1>
        <p class="muted"><?= e($from ? ($from['name'] ? $from['name'] . ' <' . $from['email'] . '>' : $from['email']) : t('unknown sender')) ?> · <?= e(Util::formatBytes($size)) ?></p>
    </div>
    <form method="post" action="<?= e($v->url('/mailbox/action')) ?>" class="actions">
        <?= $v->csrfField() ?>
        <input type="hidden" name="folder" value="<?= e($folder) ?>"><input type="hidden" name="uid" value="<?= (int)$uid ?>">
        <input type="hidden" name="return" value="/mailbox?folder=<?= e($folder) ?>">
        <?php if ($from): ?>
            <button class="btn" name="action" value="block"><?= e(t('Block sender')) ?></button>
            <button class="btn" name="action" value="block" data-scope="domain"><?= e(t('Block domain')) ?></button>
            <input type="hidden" name="scope" value="email">
        <?php endif; ?>
        <?php if ($folder !== 'inbox'): ?><button class="btn" name="action" value="reprocess"><?= e(t('Reprocess')) ?></button><?php endif; ?>
        <button class="btn danger" name="action" value="delete" data-confirm="<?= e(t('Delete this message permanently?')) ?>"><?= e(t('Delete')) ?></button>
    </form>
</div>

<section class="card">
    <h2><?= e(t('Diagnostics')) ?></h2>
    <dl class="kv">
        <dt><?= e(t('Detected alias address(es)')) ?></dt><dd><?= e($diag['targets'] ? implode(', ', $diag['targets']) : t('– none (sent directly to the catch-all mailbox?)')) ?></dd>
        <dt><?= e(t('Envelope sender')) ?></dt><dd><?= e($diag['envelope'] !== '' ? $diag['envelope'] : t('<> (empty)')) ?></dd>
        <dt><?= e(t('Delivering server')) ?></dt><dd><?= e($diag['client_ip'] ?? t('not determinable')) ?> <span class="muted small">(<?= e(t('Received header from “*.{suffix}”', ['suffix' => $diag['suffix']])) ?>)</span></dd>
        <dt><?= e(t('Spam flag')) ?></dt><dd><?= e($diag['spam'] ? t('yes') : t('no')) ?></dd>
        <dt>Authentication-Results</dt>
        <dd><?php if ($diag['auth']): foreach ($diag['auth'] as $a): ?><code class="block"><?= e($a) ?></code><?php endforeach; else: ?><span class="muted"><?= e(t('none – Catchalias checks SPF itself')) ?></span><?php endif; ?></dd>
    </dl>
</section>

<section class="card">
    <h2><?= e(t('Text preview')) ?></h2>
    <pre class="preview"><?= e($preview !== '' ? $preview : t('(no text)')) ?></pre>
</section>

<details class="card">
    <summary><?= e(t('All headers ({n})', ['n' => count($headers)])) ?></summary>
    <table class="table compact headers">
        <?php foreach ($headers as [$name, $value]): ?>
            <tr><th><?= e($name) ?></th><td><?= e($value) ?></td></tr>
        <?php endforeach; ?>
    </table>
</details>
