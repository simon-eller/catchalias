<?php
/** @var \Catchalias\Web\View $v */
use Catchalias\AliasGenerator;
use Catchalias\I18n;

$title = t('Settings');
$chk = static fn(string $k): string => $s[$k] === '1' ? 'checked' : '';
$opt = static fn(string $k, string $val): string => $s[$k] === $val ? 'selected' : '';
$currentLanguage = $s['language'] !== '' ? $s['language'] : I18n::locale();
?>
<div class="head">
    <h1><?= e(t('Settings')) ?></h1>
    <div class="actions">
        <a class="btn" href="<?= e($v->url('/settings/tokens')) ?>"><?= e(t('API tokens (Bitwarden)')) ?></a>
        <a class="btn" href="<?= e($v->url('/settings/security')) ?>"><?= e(t('Password & 2FA')) ?></a>
    </div>
</div>
<form method="post" action="<?= e($v->url('/settings')) ?>" class="stack">
    <?= $v->csrfField() ?>

    <section class="card stack">
        <h2><?= e(t('General')) ?></h2>
        <label><?= e(t('Language')) ?>
            <select name="language">
                <?php foreach (I18n::LANGUAGES as $code => $name): ?>
                    <option value="<?= e($code) ?>" <?= $currentLanguage === $code ? 'selected' : '' ?>><?= e($name) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <p class="muted small"><?= e(t('Also used for the banner in forwarded mails and for new log entries.')) ?></p>
    </section>

    <section class="card stack">
        <h2><?= e(t('Aliases')) ?></h2>
        <div class="grid2">
            <label><?= e(t('Default format for new aliases')) ?>
                <select name="default_alias_format">
                    <?php foreach (AliasGenerator::FORMATS as $k => $l): if ($k === 'custom') { continue; } ?>
                        <option value="<?= e($k) ?>" <?= $opt('default_alias_format', $k) ?>><?= e(t($l)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?= e(t('Default domain')) ?>
                <select name="default_alias_domain">
                    <?php foreach ($domains as $d): ?><option <?= $defaultDomain === $d ? 'selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?>
                </select>
            </label>
        </div>
        <label class="check"><input type="checkbox" name="catchall_enabled" <?= $chk('catchall_enabled') ?>>
            <span><?= t('{b}Catch-all:{/b} mail to an unknown address automatically creates an alias (e.g. make up {example} on the spot).', ['b' => '<b>', '/b' => '</b>', 'example' => '<code>shopname@…</code>']) ?></span></label>
        <label><?= e(t('Only auto-create addresses matching this regular expression')) ?> <span class="muted"><?= t('(optional, e.g. {example})', ['example' => '<code>^[a-z0-9.-]+$</code>']) ?></span>
            <input name="catchall_regex" value="<?= e($s['catchall_regex']) ?>" placeholder="<?= e(t('empty = all')) ?>">
        </label>
        <label><?= e(t('Label for aliases created via Bitwarden/API')) ?> <span class="muted"><?= e(t('(empty = none)')) ?></span>
            <input name="api_label" value="<?= e($s['api_label']) ?>" maxlength="100">
        </label>
    </section>

    <section class="card stack">
        <h2><?= e(t('Refusing & non-delivery reports')) ?></h2>
        <p class="muted small"><?= e(t('“Bounce” sends the sender a non-delivery report like for a non-existent address (“550 5.1.1 User unknown”). “Discard silently” matches what addy.io does for deactivated aliases.')) ?></p>
        <div class="grid3">
            <?php foreach (['inactive_action' => t('Inactive alias'), 'deleted_action' => t('Deleted alias'), 'unknown_action' => t('Unknown address')] as $k => $label): ?>
                <label><?= e($label) ?><?= $k === 'unknown_action' ? ' <span class="muted">' . e(t('(catch-all off)')) . '</span>' : '' ?>
                    <select name="<?= e($k) ?>">
                        <option value="bounce" <?= $opt($k, 'bounce') ?>><?= e(t('Send bounce')) ?></option>
                        <option value="discard" <?= $opt($k, 'discard') ?>><?= e(t('Discard silently')) ?></option>
                    </select>
                </label>
            <?php endforeach; ?>
        </div>
        <div class="grid2">
            <label><?= e(t('Send bounces to')) ?>
                <select name="bounce_policy">
                    <option value="verified" <?= $opt('bounce_policy', 'verified') ?>><?= e(t('verified senders only (SPF pass) – recommended')) ?></option>
                    <option value="always" <?= $opt('bounce_policy', 'always') ?>><?= e(t('all senders (risk: backscatter to forged addresses)')) ?></option>
                </select>
            </label>
            <label><?= e(t('At most … bounces per hour')) ?>
                <input type="number" name="max_bounces_per_hour" min="1" max="1000" value="<?= e($s['max_bounces_per_hour']) ?>">
            </label>
        </div>
    </section>

    <section class="card stack">
        <h2><?= e(t('Forwarding')) ?></h2>
        <label class="check"><input type="checkbox" name="block_trackers" <?= $chk('block_trackers') ?>>
            <span><?= t('{b}Remove tracking pixels{/b} (known tracker hosts and tiny/hidden images)', ['b' => '<b>', '/b' => '</b>']) ?></span></label>
        <label class="check"><input type="checkbox" name="spoof_warning" <?= $chk('spoof_warning') ?>>
            <span><?= e(t('Show a warning if the sender fails the SPF/DMARC check')) ?></span></label>
        <label class="check"><input type="checkbox" name="hide_cc" <?= $chk('hide_cc') ?>>
            <span><?= e(t('Hide To/Cc of the original mail – so “reply all” does not reveal your real address')) ?></span></label>
        <label class="check"><input type="checkbox" name="strip_read_receipts" <?= $chk('strip_read_receipts') ?>>
            <span><?= e(t('Remove read receipt requests')) ?></span></label>
        <label class="check"><input type="checkbox" name="rewrite_unsubscribe" <?= $chk('rewrite_unsubscribe') ?>>
            <span><?= e(t('Route email unsubscribe links (List-Unsubscribe mailto:) through the alias')) ?></span></label>
        <div class="grid2">
            <label><?= e(t('Info banner in forwarded mails')) ?>
                <select name="banner_position">
                    <option value="top" <?= $opt('banner_position', 'top') ?>><?= e(t('top')) ?></option>
                    <option value="bottom" <?= $opt('banner_position', 'bottom') ?>><?= e(t('bottom')) ?></option>
                    <option value="off" <?= $opt('banner_position', 'off') ?>><?= e(t('off (warnings still appear)')) ?></option>
                </select>
            </label>
            <label><?= e(t('Mail flagged by the hosting spam filter')) ?>
                <select name="spam_action">
                    <option value="forward" <?= $opt('spam_action', 'forward') ?>><?= e(t('forward normally')) ?></option>
                    <option value="tag" <?= $opt('spam_action', 'tag') ?>><?= e(t('forward with “[SPAM]” in the subject')) ?></option>
                    <option value="hold" <?= $opt('spam_action', 'hold') ?>><?= e(t('do not forward, keep in the Spam folder')) ?></option>
                </select>
            </label>
        </div>
    </section>

    <section class="card stack">
        <h2><?= e(t('Replies via aliases')) ?></h2>
        <label class="check"><input type="checkbox" name="replies_enabled" <?= $chk('replies_enabled') ?>>
            <span><?= e(t('Allow replying and sending via aliases (only from registered recipient addresses)')) ?></span></label>
    </section>

    <section class="card stack">
        <h2><?= e(t('Mailbox')) ?></h2>
        <label class="check"><input type="checkbox" name="keep_copies" <?= $chk('keep_copies') ?>>
            <span><?= e(t('Keep processed mail in the archive folders (otherwise delete immediately)')) ?></span></label>
        <label><?= e(t('Keep the archive for (days)')) ?>
            <input type="number" name="retention_days" min="1" max="3650" value="<?= e($s['retention_days']) ?>">
        </label>
    </section>

    <div><button class="btn primary" type="submit"><?= e(t('Save')) ?></button></div>
</form>
