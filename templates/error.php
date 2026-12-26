<?php /** @var \Catchalias\Web\View $v */ ?>
<div class="card">
    <h1><?= e($title) ?></h1>
    <p><?= e($message) ?></p>
    <p><a class="btn" href="<?= e($v->url('/')) ?>"><?= e(t('Back to the dashboard')) ?></a></p>
</div>
