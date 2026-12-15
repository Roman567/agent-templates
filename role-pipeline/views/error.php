<?php
$pageTitle = $pageTitle ?? ($heading ?? 'Ошибка');
$showLogout = $showLogout ?? false;
$bodyClass = 'page-error';
require __DIR__ . '/header.php';
?>
<main class="error-wrap">
  <section class="error-card">
    <div class="eyebrow">Ролевой конвейер</div>
    <h1><?= h($heading ?? 'Что-то пошло не так') ?></h1>
    <p class="lead"><?= h($message ?? 'Попробуйте обновить страницу.') ?></p>
    <a class="btn btn-primary" href="./">К форме документа</a>
  </section>
</main>
<?php require __DIR__ . '/footer.php'; ?>
