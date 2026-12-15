<?php
/** @var string $csrf */
/** @var list<string> $errors */
/** @var array{topic:string, doc_type:string, brief:string, urls:string} $old */
/** @var array<string, mixed> $config */
$bodyClass = 'page-form';
$types = is_array($config['document_types'] ?? null) ? $config['document_types'] : [];
$limits = is_array($config['limits'] ?? null) ? $config['limits'] : [];
$maxRevisions = min(2, max(0, (int)($config['max_revisions'] ?? 2)));
require __DIR__ . '/header.php';
?>
<main class="page">
  <section class="hero">
    <div class="eyebrow">Демо ролевого агента</div>
    <h1>Документ, который пишут <em>четыре роли</em></h1>
    <p class="lead">Исследователь собирает факты, аналитик выстраивает ценность и структуру, копирайтер пишет текст, критик проверяет и при необходимости возвращает на доработку — не более <?= (int)$maxRevisions ?> раз. На выходе — Markdown и готовый к печати HTML.</p>
  </section>

  <div class="form-layout">
    <section class="card form-card">
      <?php if ($errors !== []): ?>
        <div class="alert alert-error" role="alert">
          <strong>Проверьте форму:</strong>
          <ul>
            <?php foreach ($errors as $error): ?>
              <li><?= h($error) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <form method="post" action="?action=create" enctype="multipart/form-data" id="pipeline-form" novalidate>
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">

        <div class="field">
          <label class="field-label" for="topic">Тема документа <span class="req">*</span></label>
          <input class="input" id="topic" name="topic" type="text" required maxlength="<?= (int)($limits['max_topic_chars'] ?? 300) ?>" value="<?= h($old['topic']) ?>" placeholder="Например: КП на внедрение чат-бота поддержки для сети клиник">
        </div>

        <div class="field">
          <label class="field-label" for="doc_type">Тип документа</label>
          <select class="input select" id="doc_type" name="doc_type">
            <?php foreach ($types as $type): ?>
              <option value="<?= h($type) ?>"<?= $type === $old['doc_type'] ? ' selected' : '' ?>><?= h($type) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="field">
          <div class="field-head">
            <label class="field-label" for="brief">Бриф и вводные</label>
            <span class="counter" data-counter-for="brief" data-max="<?= (int)($limits['max_brief_chars'] ?? 8000) ?>"></span>
          </div>
          <textarea class="input textarea" id="brief" name="brief" rows="8" maxlength="<?= (int)($limits['max_brief_chars'] ?? 8000) ?>" placeholder="Кому адресован документ, какая задача клиента, что предлагаем, какие факты, цифры, сроки и ограничения известны, что важно подчеркнуть и чего избегать.&#10;&#10;Пишите своими словами — чем конкретнее вводные, тем точнее результат."><?= h($old['brief']) ?></textarea>
          <p class="hint">Факты и цифры берутся только из брифа, файлов и ссылок. Модель не ищет в интернете и не должна выдумывать цены и сроки.</p>
        </div>

        <div class="field">
          <label class="field-label" for="urls">Ссылки на источники <span class="optional">необязательно</span></label>
          <textarea class="input textarea textarea-sm" id="urls" name="urls" rows="3" placeholder="https://example.com/article&#10;https://example.com/research"><?= h($old['urls']) ?></textarea>
          <p class="hint">По одной ссылке в строке, до <?= (int)($limits['max_urls'] ?? 8) ?> штук. Текст страниц загружается один раз при старте; поисковый API не используется.</p>
        </div>

        <div class="field">
          <label class="field-label" for="attachments">Файлы <span class="optional">необязательно</span></label>
          <input class="input file-input" id="attachments" name="attachments[]" type="file" multiple accept=".txt,.md,.markdown,.csv,.json,.html,.htm,.xml,.yaml,.yml,.log,.docx,.pdf">
          <p class="hint">До <?= (int)($limits['max_attachments'] ?? 5) ?> файлов, каждый до <?= (int)round(((int)($limits['max_upload_bytes'] ?? 2097152)) / 1024 / 1024) ?> МБ. Поддерживаются TXT, MD, CSV, JSON, HTML, DOCX; PDF — если на сервере доступен <code>pdftotext</code>.</p>
        </div>

        <div class="form-actions">
          <button class="btn btn-primary btn-lg" type="submit" id="submit-btn">Запустить конвейер <span aria-hidden="true">→</span></button>
          <span class="form-note">Обычно занимает 1–3 минуты: четыре роли и до двух доработок.</span>
        </div>
      </form>
    </section>

    <aside class="form-aside">
      <div class="aside-card">
        <h2>Как идёт работа</h2>
        <ol class="pipeline-preview">
          <li><span class="num">1</span><div><strong>Исследователь</strong><p>Факты, цифры, цитаты и пробелы — с привязкой к источнику.</p></div></li>
          <li><span class="num">2</span><div><strong>Аналитик</strong><p>Главная мысль, аудитория, ценность, аргументы и структура.</p></div></li>
          <li><span class="num">3</span><div><strong>Копирайтер</strong><p>Пишет полный документ в Markdown по структуре аналитика.</p></div></li>
          <li><span class="num">4</span><div><strong>Критик</strong><p>Проверяет факты, логику и тон. Может вернуть на доработку — до <?= (int)$maxRevisions ?> раз.</p></div></li>
        </ol>
      </div>
      <div class="aside-card aside-card-soft">
        <h2>Что получите</h2>
        <ul class="check-list">
          <li>Markdown-файл документа</li>
          <li>HTML-страницу для просмотра и печати в PDF</li>
          <li>Результаты каждой роли на странице задачи</li>
        </ul>
        <p class="fineprint">Перед отправкой проверьте факты и формулировки: ИИ может ошибаться, ответственность за документ остаётся за человеком.</p>
      </div>
    </aside>
  </div>
</main>
<?php require __DIR__ . '/footer.php'; ?>
