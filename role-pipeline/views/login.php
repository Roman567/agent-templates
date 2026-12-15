<?php
/** @var string|null $error */
$bodyClass = 'page-login';
require __DIR__ . '/header.php';
?>
<main class="login-wrap">
  <section class="login-card">
    <div class="eyebrow">Закрытый доступ</div>
    <h1>Вход в ролевой конвейер</h1>
    <p class="lead">Введите секретный токен из переменной <code>PIPELINE_ACCESS_TOKEN</code>. Он хранится только в вашем <code>.env</code> и не попадает в репозиторий.</p>
    <?php if (!empty($error)): ?>
      <div class="alert alert-error" role="alert"><?= h($error) ?></div>
    <?php endif; ?>
    <form method="post" action="?action=login" class="login-form" autocomplete="off">
      <label class="field-label" for="token">Секретный токен</label>
      <input class="input" id="token" name="token" type="password" required autofocus placeholder="Например, 64 символа из openssl rand -hex 24" autocomplete="current-password">
      <button class="btn btn-primary btn-block" type="submit">Войти</button>
    </form>
    <p class="fineprint">Ссылку с токеном можно открыть и один раз: <code>?token=…</code> — после входа токен уберётся из адресной строки, а в браузере останется защищённая cookie.</p>
  </section>
  <aside class="login-aside" aria-hidden="true">
    <div class="role-orb role-orb-1">И</div>
    <div class="role-orb role-orb-2">А</div>
    <div class="role-orb role-orb-3">К</div>
    <div class="role-orb role-orb-4">К</div>
  </aside>
</main>
<?php require __DIR__ . '/footer.php'; ?>
