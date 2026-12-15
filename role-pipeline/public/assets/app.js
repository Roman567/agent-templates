(() => {
  'use strict';

  const $ = (id) => document.getElementById(id);
  const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

  // ---------- Форма нового документа ----------
  const form = $('pipeline-form');
  if (form) {
    document.querySelectorAll('[data-counter-for]').forEach((counter) => {
      const target = $(counter.dataset.counterFor);
      const max = counter.dataset.max || (target && target.getAttribute('maxlength')) || '';
      if (!target) return;
      const update = () => {
        counter.textContent = target.value.length + (max ? ' / ' + max : '');
      };
      target.addEventListener('input', update);
      update();
    });

    const submitBtn = $('submit-btn');
    if (submitBtn) {
      let submitting = false;
      form.addEventListener('submit', () => {
        if (submitting) return;
        submitting = true;
        // Даём браузеру отправить форму и блокируем повторный клик.
        setTimeout(() => {
          submitBtn.disabled = true;
          submitBtn.textContent = 'Запускаем…';
        }, 0);
      });
    }
  }

  // ---------- Страница задачи ----------
  const app = $('job-app');
  if (!app) return;

  const jobId = app.dataset.jobId;
  const csrf = app.dataset.csrf;
  const stateUrl = app.dataset.stateUrl;
  const tickUrl = app.dataset.tickUrl;
  const retryUrl = app.dataset.retryUrl;

  const statusEl = $('job-status');
  const phaseLabelEl = $('job-phase-label');
  const revisionLabelEl = $('job-revision-label');
  const errorBox = $('job-error');
  const busyBox = $('job-busy');
  const stepsEl = $('job-steps');
  const artifactsEl = $('artifacts');
  const artifactsCountEl = $('artifacts-count');
  const loader = $('job-loader');
  const loaderText = $('loader-text');
  const materialsEl = $('job-materials');
  const materialsListEl = $('materials-list');
  const finalPanel = $('job-final');
  const finalNote = $('final-note');
  const linkView = $('link-view');
  const linkMd = $('link-md');
  const linkHtml = $('link-html');
  const finalFrame = $('final-frame');

  const STATUS_LABELS = {
    queued: 'В очереди',
    running: 'В работе',
    done: 'Готово',
    failed: 'Ошибка',
  };
  const STEP_ROLES = ['researcher', 'analyst', 'copywriter', 'critic'];

  let artifactsSignature = '';
  let loopRunning = false;
  let stopped = false;
  let workRevision = 0;

  async function post(url, params) {
    const body = new URLSearchParams();
    body.set('csrf', csrf);
    body.set('id', jobId);
    Object.keys(params || {}).forEach((key) => body.set(key, params[key]));
    const response = await fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
        'Accept': 'application/json',
      },
      body: body.toString(),
    });
    let data = null;
    try {
      data = await response.json();
    } catch (e) {
      data = null;
    }
    if (!response.ok || !data || data.ok !== true) {
      const error = new Error((data && data.error) || ('HTTP ' + response.status));
      error.status = response.status;
      throw error;
    }
    return data;
  }

  async function getState() {
    const response = await fetch(stateUrl + '&id=' + encodeURIComponent(jobId), {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'Accept': 'application/json' },
    });
    let data = null;
    try {
      data = await response.json();
    } catch (e) {
      data = null;
    }
    if (!response.ok || !data || data.ok !== true) {
      const error = new Error((data && data.error) || ('HTTP ' + response.status));
      error.status = response.status;
      throw error;
    }
    return data.job;
  }

  function makeElement(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function renderSteps(job) {
    if (!stepsEl) return;
    const doneRoles = {};
    let lastCriticVerdict = null;
    (job.artifacts || []).forEach((artifact) => {
      doneRoles[artifact.role_key] = true;
      if (artifact.role_key === 'critic') {
        lastCriticVerdict = artifact.verdict || null;
      }
    });
    const revising = job.phase === 'copywriter' && job.revision > 0 && lastCriticVerdict === 'revise';

    STEP_ROLES.forEach((role) => {
      const step = stepsEl.querySelector('[data-step="' + role + '"]');
      if (!step) return;
      step.classList.remove('is-done', 'is-active', 'is-revising');
      const dot = step.querySelector('.step-dot');
      if (dot && !dot.dataset.num) dot.dataset.num = dot.textContent;

      if (job.status === 'done') {
        step.classList.add('is-done');
        if (dot) dot.textContent = '✓';
        return;
      }
      if (job.status === 'failed') {
        if (doneRoles[role] || role === job.phase) step.classList.add('is-done');
        if (dot) dot.textContent = dot.dataset.num || '';
        if (doneRoles[role] && dot) dot.textContent = '✓';
        return;
      }
      if (role === job.phase) {
        step.classList.add('is-active');
        if (dot) dot.textContent = dot.dataset.num || '';
      } else if (role === 'critic' && revising) {
        step.classList.add('is-revising');
        if (dot) dot.textContent = '↺';
      } else if (doneRoles[role]) {
        step.classList.add('is-done');
        if (dot) dot.textContent = '✓';
      } else {
        if (dot) dot.textContent = dot.dataset.num || '';
      }
    });
  }

  function renderArtifacts(job) {
    const artifacts = job.artifacts || [];
    const signature = artifacts.map((a) => a.key + ':' + (a.verdict || '')).join('|');
    if (artifactsCountEl) {
      artifactsCountEl.textContent = artifacts.length ? 'Артефактов: ' + artifacts.length : '';
    }
    if (signature === artifactsSignature) return;
    artifactsSignature = signature;
    artifactsEl.replaceChildren();
    artifacts.forEach((artifact) => {
      const card = makeElement('article', 'artifact artifact-' + artifact.role_key);
      if (artifact.role_key === 'critic') {
        card.classList.add(artifact.verdict === 'approve' ? 'is-approved' : 'is-revise');
      }
      const head = makeElement('div', 'artifact-head');
      head.appendChild(makeElement('span', 'artifact-role', artifact.role));
      head.appendChild(makeElement('span', 'artifact-title', artifact.title));
      let metaText = '';
      if (artifact.role_key === 'critic') {
        metaText = artifact.verdict === 'approve' ? 'принято' : 'на доработку';
      } else if (artifact.iteration !== null && artifact.iteration !== undefined && artifact.role_key === 'copywriter') {
        metaText = artifact.iteration === 0 ? 'первый черновик' : 'доработка №' + artifact.iteration;
      }
      if (metaText) head.appendChild(makeElement('span', 'artifact-meta', metaText));
      const body = makeElement('div', 'artifact-body');
      body.innerHTML = artifact.html || '';
      card.appendChild(head);
      card.appendChild(body);
      artifactsEl.appendChild(card);
    });
  }

  function renderMaterials(job) {
    const items = [];
    (job.attachments || []).forEach((attachment) => {
      if (attachment && attachment.name) {
        items.push('Файл «' + attachment.name + '» — ' + (attachment.chars || 0) + ' симв.');
      }
    });
    (job.input_notes || []).forEach((note) => items.push(String(note)));
    if (job.urls_count) {
      items.push('Ссылок в задании: ' + job.urls_count + ' (результат загрузки — ниже).');
    }
    (job.source_notes || []).forEach((note) => items.push(String(note)));
    if (!items.length) {
      materialsEl.hidden = true;
      return;
    }
    materialsEl.hidden = false;
    materialsListEl.replaceChildren();
    items.forEach((text) => materialsListEl.appendChild(makeElement('li', '', text)));
  }

  function renderError(job) {
    errorBox.replaceChildren();
    if (job.status !== 'failed' || !job.error) {
      errorBox.hidden = true;
      return;
    }
    errorBox.hidden = false;
    errorBox.appendChild(makeElement('div', '', job.error));
    const btn = makeElement('button', 'btn btn-secondary retry-btn', 'Повторить шаг');
    btn.type = 'button';
    btn.addEventListener('click', async () => {
      btn.disabled = true;
      btn.textContent = 'Повторяем…';
      try {
        const result = await post(retryUrl, {});
        render(result.job);
        if (!result.busy && (result.job.status === 'queued' || result.job.status === 'running')) {
          runLoop();
        }
      } catch (err) {
        btn.disabled = false;
        btn.textContent = 'Повторить шаг';
        errorBox.appendChild(makeElement('div', 'retry-error', 'Не удалось перезапустить шаг: ' + err.message));
      }
    });
    errorBox.appendChild(btn);
  }

  function renderFinal(job) {
    const done = job.status === 'done' && job.links;
    finalPanel.hidden = !done;
    if (!done) return;
    linkView.href = job.links.view;
    linkMd.href = job.links.md;
    linkHtml.href = job.links.html;
    if (job.final_note) {
      finalNote.hidden = false;
      finalNote.textContent = job.final_note;
    } else {
      finalNote.hidden = true;
      finalNote.textContent = '';
    }
    if (finalFrame && finalFrame.getAttribute('src') !== job.links.view) {
      finalFrame.src = job.links.view;
    }
  }

  function render(job) {
    workRevision = job.revision || 0;
    if (statusEl) {
      statusEl.dataset.status = job.status;
      statusEl.textContent = STATUS_LABELS[job.status] || job.status;
    }
    if (phaseLabelEl) {
      if (job.status === 'done') phaseLabelEl.textContent = 'Все этапы завершены';
      else if (job.status === 'failed') phaseLabelEl.textContent = 'Остановлено на шаге: ' + job.phase_label;
      else phaseLabelEl.textContent = 'Сейчас: ' + job.phase_label;
    }
    if (revisionLabelEl) {
      revisionLabelEl.textContent = job.max_revisions > 0
        ? 'Доработок использовано: ' + (job.revision || 0) + ' из ' + job.max_revisions
        : 'Доработки отключены';
    }
    renderError(job);
    renderSteps(job);
    renderMaterials(job);
    renderArtifacts(job);
    renderFinal(job);

    if (loader) {
      const running = job.status === 'queued' || job.status === 'running';
      loader.hidden = !running;
      if (running && loaderText) {
        loaderText.textContent = job.status === 'queued'
          ? 'Задача в очереди…'
          : 'Сейчас работает: ' + job.phase_label + '…';
      }
    }
  }

  async function runLoop() {
    if (loopRunning || stopped) return;
    loopRunning = true;
    let networkFailures = 0;
    try {
      while (!stopped) {
        let result;
        try {
          result = await post(tickUrl, {});
          networkFailures = 0;
        } catch (err) {
          if (err.status === 401 || err.status === 404 || err.status === 419) {
            if (loaderText) loaderText.textContent = 'Сессия истекла или задача не найдена. Обновите страницу и войдите снова.';
            if (loader) loader.hidden = false;
            break;
          }
          networkFailures += 1;
          if (networkFailures >= 6) {
            if (loaderText) loaderText.textContent = 'Не удаётся связаться с сервером. Проверьте соединение и обновите страницу.';
            if (loader) loader.hidden = false;
            break;
          }
          if (loaderText) loaderText.textContent = 'Связь прервалась — повторяем попытку…';
          await sleep(1800);
          continue;
        }

        render(result.job);

        if (result.busy) {
          busyBox.hidden = false;
          if (loader) loader.hidden = false;
          if (loaderText) loaderText.textContent = 'Предыдущий шаг ещё выполняется — ждём результат…';
          await sleep(900);
          continue;
        }
        busyBox.hidden = true;

        if (result.job.status === 'done' || result.job.status === 'failed') {
          break;
        }
        await sleep(180);
      }
    } finally {
      loopRunning = false;
    }
  }

  (async () => {
    try {
      const job = await getState();
      render(job);
      if (job.status === 'queued' || job.status === 'running') {
        runLoop();
      }
    } catch (err) {
      if (loader) loader.hidden = false;
      if (loaderText) {
        loaderText.textContent = err.status === 401
          ? 'Сессия истекла — войдите заново и обновите страницу.'
          : 'Не удалось загрузить состояние задачи. Обновите страницу.';
      }
    }
  })();
})();
