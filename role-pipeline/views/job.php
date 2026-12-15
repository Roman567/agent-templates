<?php
/** @var string $csrf */
/** @var array<string, mixed> $job */
$bodyClass = 'page-job';
require __DIR__ . '/header.php';
?>
<main class="page job-page" id="job-app"
      data-job-id="<?= h($job['id']) ?>"
      data-csrf="<?= h($csrf) ?>"
      data-state-url="?action=state"
      data-tick-url="?action=tick"
      data-retry-url="?action=retry">

  <section class="job-head">
    <div class="job-head-main">
      <a class="back-link" href="./">← Новый документ</a>
      <div class="job-title-row">
        <h1 id="job-topic"><?= h($job['topic']) ?></h1>
        <span class="status-pill" id="job-status" data-status="<?= h($job['status']) ?>"><?= h($job['status']) ?></span>
      </div>
      <div class="job-meta">
        <span class="tag"><?= h($job['doc_type']) ?></span>
        <span class="meta-item" id="job-phase-label">Подготовка…</span>
        <span class="meta-item" id="job-revision-label"></span>
      </div>
    </div>
  </section>

  <section class="steps" id="job-steps" aria-label="Этапы конвейера">
    <div class="step" data-step="researcher">
      <span class="step-dot">1</span>
      <div><strong>Исследователь</strong><small>Факты и источники</small></div>
    </div>
    <div class="step" data-step="analyst">
      <span class="step-dot">2</span>
      <div><strong>Аналитик</strong><small>Ценность и структура</small></div>
    </div>
    <div class="step" data-step="copywriter">
      <span class="step-dot">3</span>
      <div><strong>Копирайтер</strong><small>Текст документа</small></div>
    </div>
    <div class="step" data-step="critic">
      <span class="step-dot">4</span>
      <div><strong>Критик</strong><small>Проверка и доработки</small></div>
    </div>
  </section>

  <div class="alert alert-error" id="job-error" role="alert" hidden></div>
  <div class="alert alert-info" id="job-busy" hidden>Предыдущий шаг ещё выполняется на сервере — ждём результат…</div>

  <section class="final-panel" id="job-final" hidden>
    <div class="final-copy">
      <div class="eyebrow">Документ готов</div>
      <h2 id="final-heading">Можно смотреть и скачивать</h2>
      <p id="final-note" class="final-note" hidden></p>
      <div class="final-actions">
        <a class="btn btn-primary" id="link-view" href="#" target="_blank" rel="noopener">Открыть HTML для печати / PDF</a>
        <a class="btn btn-secondary" id="link-md" href="#">Скачать .md</a>
        <a class="btn btn-ghost" id="link-html" href="#">Скачать .html</a>
      </div>
    </div>
    <div class="final-preview">
      <iframe id="final-frame" title="Предпросмотр готового документа" loading="lazy"></iframe>
    </div>
  </section>

  <section class="materials" id="job-materials" hidden>
    <h2>Материалы и загрузка</h2>
    <ul id="materials-list" class="materials-list"></ul>
  </section>

  <section class="artifacts-section">
    <div class="section-head">
      <h2>Ход ролей и артефакты</h2>
      <span class="section-sub" id="artifacts-count"></span>
    </div>
    <div class="loader" id="job-loader">
      <span class="spinner" aria-hidden="true"></span>
      <span id="loader-text">Запускаем конвейер…</span>
    </div>
    <div class="artifacts" id="artifacts"></div>
  </section>

  <noscript>
    <div class="alert alert-error">Для отображения хода ролей включите JavaScript в браузере.</div>
  </noscript>
</main>
<?php require __DIR__ . '/footer.php'; ?>
