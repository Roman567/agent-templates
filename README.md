# Агенты в OpenCode — три PHP-шаблона

Учебный набор: три агента на общем ядре, которые собираются и настраиваются в OpenCode, а работают на обычном shared-хостинге (host-o / Reg.ru) на чистом PHP — без Composer, без фоновых демонов и без зависимости от компьютера с OpenCode.

| Агент | Что делает | Запуск |
|---|---|---|
| [`telegram-assistant/`](telegram-assistant/README.md) | Личный Telegram-оркестратор: понимает текст, голос, фото и пересланные контакты; создаёт `.vcf`, `.ics` и заметки `.md`, задаёт уточняющие вопросы | Telegram webhook + cron |
| [`rss-digest/`](rss-digest/README.md) | Автономно собирает RSS/Atom по ключевым словам, отбирает важное, суммаризирует и присылает дайджест в тот же Telegram-бот | cron раз в сутки |
| [`role-pipeline/`](role-pipeline/README.md) | Готовит документ/КП конвейером ролей: исследователь → аналитик → копирайтер → критик (до 2 доработок); результат — Markdown и HTML для печати в PDF | защищённая веб-форма |

OpenCode — **сборщик и помощник по настройке**, а не runtime. После деплоя компьютер с OpenCode можно выключить.

---

## Структура репозитория

```text
agent-templates/
├── AGENTS.md                      # инструкция для OpenCode
├── README.md                      # этот файл
├── .env.example                   # шаблон окружения (без секретов)
├── .opencode/skills/agent-setup/  # скилл-мастер настройки + scripts/check.php
├── shared/                        # общее ядро (namespace Shared\)
├── telegram-assistant/            # агент коммуникаций
│   ├── public/                    # webhook.php, index.php — единственное, что смотрит в интернет
│   ├── src/                       # App, Handler, Orchestrator, Tools, Vision, State
│   ├── prompts/                   # orchestrator.md, vision.md
│   ├── bin/                       # set-webhook.php, cron.php
│   └── config.example.php
├── rss-digest/
│   ├── src/                       # RssFetcher, Digest
│   ├── prompts/digest.md
│   ├── bin/run.php                # cron-запуск и --dry-run
│   └── config.example.php
├── role-pipeline/
│   ├── public/                    # index.php, assets/app.css, assets/app.js
│   ├── views/                     # login, form, job, error
│   ├── src/                       # Pipeline, JobStore, InputExtractor, InputCollector, DocumentRenderer
│   ├── prompts/                   # researcher, analyst, copywriter, critic
│   └── config.example.php
├── deploy/
│   ├── deploy.sh                  # rsync кода вне webroot + public/ в webroot
│   └── crontab.example
└── tests/
    ├── run.php                    # 20 тестов: ядро + все три агента на моках
    └── mock_server.php            # мок LLM/Anthropic/Whisper/Telegram/RSS
```

В каждом агенте есть свой `README.md` с подробностями.

---

## Как это устроено

- **Одно ядро `shared/`**: конфиг и `.env`, HTTP-клиент на curl, LLM-клиент (OpenAI-совместимый `/chat/completions` и Anthropic Messages), Whisper-клиент, Telegram Bot API, SQLite/JSON-хранилища, логгер, генераторы vCard 3.0 и iCalendar, безопасный Markdown → HTML, загрузчик страниц с защитой от SSRF.
- **Провайдеры — через переменные окружения**: `LLM_PROVIDER=openai|anthropic`, `LLM_BASE_URL`, `LLM_MODEL`, `LLM_API_KEY`, `LLM_VISION_MODEL`, `WHISPER_*`. Подходит любой OpenAI-совместимый шлюз (OpenAI, RouterAI, OpenRouter, DeepSeek, Groq, локальный прокси).
- **Секреты — вне webroot**: `<agent>/.env` и `<agent>/config.php` лежат рядом с кодом, но не внутри `public/`. В git попадает только `.env.example`.
- **Состояние**: SQLite у Telegram-ассистента (история сообщений и черновики), JSON + отчёты у RSS, папки задач с `job.json` и артефактами у ролевого конвейера.
- **Чистый PHP 8.1+**: curl, openssl, PDO SQLite, DOM, mbstring, zip (для DOCX), fileinfo. Никакого Composer.

---

## Быстрый старт

Нужен PHP 8.1+ с расширениями `curl`, `openssl`, `pdo_sqlite`, `mbstring`, `dom`, `zip`, `fileinfo`. Проверить: `php -v && php -m`.

```bash
git clone <url-репозитория> agent-templates
cd agent-templates

# 1. Для каждого нужного агента создайте config.php и .env
cp role-pipeline/config.example.php role-pipeline/config.php
cp .env.example role-pipeline/.env
chmod 600 role-pipeline/.env
# откройте role-pipeline/.env и заполните LLM_* и PIPELINE_ACCESS_TOKEN

# 2. Проверьте окружение и конфигурацию (секреты не печатаются)
php .opencode/skills/agent-setup/scripts/check.php

# 3. Прогоните тесты на моках — без реальных API и без оплаты
php tests/run.php

# 4. Локально запустите ролевой конвейер
php -S 127.0.0.1:8080 -t role-pipeline/public
# откройте http://127.0.0.1:8080/?token=<ваш PIPELINE_ACCESS_TOKEN>
```

Проверить RSS без отправки в Telegram (ключ LLM не обязателен — при его отсутствии включится fallback без суммаризации):

```bash
cp rss-digest/config.example.php rss-digest/config.php
php rss-digest/bin/run.php --dry-run
```

Telegram-ассистенту для локальной проверки нужен публичный HTTPS-URL (webhook), поэтому его удобнее проверять сразу на хостинге или через тестовый туннель. Логика ассистента полностью покрыта тестами на моках.

### Переменные окружения

Полный список с комментариями — в [`.env.example`](.env.example). Ключевые:

| Переменная | Для кого | Назначение |
|---|---|---|
| `LLM_PROVIDER`, `LLM_BASE_URL`, `LLM_MODEL`, `LLM_API_KEY` | все | Провайдер и модель LLM |
| `LLM_VISION_MODEL` | telegram-assistant | Модель для фото (если пусто — `LLM_MODEL`) |
| `WHISPER_BASE_URL`, `WHISPER_API_KEY`, `WHISPER_MODEL`, `WHISPER_LANGUAGE` | telegram-assistant | Распознавание голосовых |
| `TELEGRAM_BOT_TOKEN` | telegram-assistant, rss-digest | Общий бот |
| `TELEGRAM_WEBHOOK_SECRET` | telegram-assistant | Проверка заголовка `X-Telegram-Bot-Api-Secret-Token` |
| `TELEGRAM_WEBHOOK_URL` | telegram-assistant | URL для `bin/set-webhook.php` |
| `ALLOWED_CHAT_IDS` | telegram-assistant, rss-digest | Белый список владельцев; у RSS — запасной получатель |
| `DIGEST_CHAT_ID` | rss-digest | Получатель дайджеста |
| `PIPELINE_ACCESS_TOKEN` | role-pipeline | Секретный токен входа в веб-форму |
| `PIPELINE_MAX_REVISIONS` | role-pipeline | Лимит доработок критиком, 0..2 (по умолчанию 2) |
| `PIPELINE_*_MODEL` | role-pipeline | Отдельная модель для роли (необязательно) |
| `APP_TIMEZONE` | все | Часовой пояс (по умолчанию `Europe/Moscow`) |

`config.php` в каждом агенте — обычный PHP-массив, который читает окружение через `Shared\Env`. Бизнес-настройки (RSS-ленты, ключевые слова, типы документов, лимиты) удобно менять там; секреты — только в `.env`.

---

## 1. Telegram-ассистент

Подробно: [`telegram-assistant/README.md`](telegram-assistant/README.md).

- Доступ только из личных чатов из белого списка `ALLOWED_CHAT_IDS`; webhook проверяет секрет Telegram.
- Текст → LLM-оркестратор с инструментами `create_contact`, `create_event`, `save_note`, `ask_user`, `cancel_draft`.
- Голос → Whisper → текст → оркестратор.
- Фото → vision-LLM → JSON с рекомендуемым действием (контакт с визитки, прочитать текст, ответить на вопрос, сохранить заметку) → оркестратор.
- Пересланный контакт Telegram → `.vcf` без участия LLM.
- Если данных не хватает, PHP сохраняет черновик в SQLite и задаёт уточняющий вопрос; после ответа диалог продолжается.
- Готовые `.vcf`, `.ics`, `.md` приходят документом в чат и сохраняются в `data/users/<chat_id>/...`.
- `bin/set-webhook.php` ставит webhook, `bin/cron.php` чистит временные загрузки и старую историю.

## 2. RSS-дайджест

Подробно: [`rss-digest/README.md`](rss-digest/README.md).

- Ленты и ключевые слова задаются в `config.php`; ключевые слова — основы слов, совпадение с начала слова без учёта регистра.
- Поддерживаются RSS 2.0, Atom и RDF; ETag/Last-Modified и состояние `seen` в `data/state.json` не дают дублировать материалы.
- LLM выбирает до `digest_size` материалов, пишет резюме, краткое содержание и «почему это важно». Если LLM недоступен — собирается fallback-отчёт без суммаризации.
- В Telegram уходит краткий дайджест текстом и полные отчёты `.md` и `.html`; копии лежат в `data/reports/`.
- Агент только собирает, анализирует и отчитывается — никаких писем, публикаций и задач.

## 3. Ролевой конвейер

Подробно: [`role-pipeline/README.md`](role-pipeline/README.md).

- Вход в веб-форму по секретному токену; в браузере остаётся HttpOnly-cookie, POST-запросы защищены CSRF-токеном.
- Вводные: тема, тип документа, бриф, ссылки (текст страниц загружается PHP с защитой от SSRF) и файлы (TXT, MD, CSV, JSON, HTML, XML, YAML, DOCX; PDF — при наличии `pdftotext`).
- Роли идут строго по очереди; каждая — отдельный LLM-вызов со своим промптом и файлом-артефактом. Критик может вернуть документ копирайтеру, но не более 2 раз (настраивается `PIPELINE_MAX_REVISIONS`).
- Один HTTP-запрос `action=tick` выполняет один шаг; страница опрашивает его из `app.js` и показывает артефакты каждой роли по мере появления. Фоновый демон не нужен.
- Результат: `final/document.md`, `final/document.html` (просмотр, печать/сохранение в PDF из браузера) и скачивание `.md`. Задача сохраняется в `data/jobs/<id>/`, так что её можно открыть позже.

---

## OpenCode-мастер настройки

В репозитории есть навык [`.opencode/skills/agent-setup/SKILL.md`](.opencode/skills/agent-setup/SKILL.md):

1. Откройте папку репозитория в OpenCode.
2. Запустите навык: `@agent-setup` или попросите «запусти мастер настройки агента».
3. Мастер расспросит о задаче (результат, входные данные, запуск, ограничения, провайдер), предложит план правок, изменит промпты и конфиг, проверит окружение через `check.php`, при необходимости прогонит тесты и поможет задеплоить на host-o.

Мастер не просит присылать секреты в чат и не запускает платные проверки без вашего согласия.

---

## Деплой на host-o (Reg.ru)

Требования: PHP 8.1+ (на host-o доступен PHP 8.2/8.3), SSH-доступ, `rsync` на локальной машине, настроенный SSH-алиас (в примерах — `hosting`).

Схема:

```text
~/agent-templates/                  ← код, config.php, .env и data (вне webroot)
~/www/example.com/agents/
    ├── telegram-assistant/         ← копия telegram-assistant/public/
    └── role-pipeline/              ← копия role-pipeline/public/
```

1. **Заполните локально** `.env` и `config.php` для нужных агентов (в git они не попадут). Либо создайте их сразу на сервере.
2. **Задеплойте код и public:**
   ```bash
   DEPLOY_HOST=hosting \
   DEPLOY_PATH=agent-templates \
   WEB_PATH=www/example.com/agents \
   bash deploy/deploy.sh
   ```
   Скрипт синхронизирует код (кроме `.env`, `config.php`, `data`, `tests`), скопирует только `public/` в `WEB_PATH`, создаст каталоги данных и проверит синтаксис PHP на сервере. Существующие `.env`, `config.php` и `data` не перезаписываются. Рядом с `public/` в webroot скрипт кладёт служебный `_agent_root.php` с абсолютным путём к каталогу кода — точки входа (`webhook.php`, `index.php`) подхватывают его сами; локально этот файл не нужен.
3. **Создайте конфиги и секреты на сервере** (если ещё не сделали):
   ```bash
   ssh hosting
   cd ~/agent-templates
   cp telegram-assistant/config.example.php telegram-assistant/config.php
   cp rss-digest/config.example.php        rss-digest/config.php
   cp role-pipeline/config.example.php     role-pipeline/config.php
   nano telegram-assistant/.env   # и .env для rss-digest, role-pipeline; chmod 600
   chmod 600 */.env
   php .opencode/skills/agent-setup/scripts/check.php
   ```
   Секреты должны лежать **вне webroot** — в `~/agent-templates/<agent>/.env`.
4. **Telegram webhook:**
   ```bash
   cd ~/agent-templates/telegram-assistant
   php bin/set-webhook.php https://example.com/agents/telegram-assistant/webhook.php
   php bin/set-webhook.php --info
   ```
   `bin/set-webhook.php` берёт токен и секрет из `.env` и передаёт Telegram `secret_token`; без совпадения заголовка `X-Telegram-Bot-Api-Secret-Token` webhook отвечает `403`.
5. **Cron** (пример — в [`deploy/crontab.example`](deploy/crontab.example); пути сделайте абсолютными, домашний каталог можно узнать командой `echo ~` на хостинге, PHP обычно `/usr/bin/php`):
   ```cron
   17 * * * * /usr/bin/php /var/www/uXXXXXXX/data/agent-templates/telegram-assistant/bin/cron.php >> /var/www/uXXXXXXX/data/agent-templates/telegram-assistant/data/logs/cron.log 2>&1
   15 8 * * * /usr/bin/php /var/www/uXXXXXXX/data/agent-templates/rss-digest/bin/run.php >> /var/www/uXXXXXXX/data/agent-templates/rss-digest/data/logs/cron.log 2>&1
   ```
   Время в cron — по часовому поясу сервера; проверьте `date` на хостинге.
6. **Ролевой конвейер:** откройте `https://example.com/agents/role-pipeline/` и войдите по `PIPELINE_ACCESS_TOKEN`. Если открыть ссылку `.../?token=<токен>`, приложение установит cookie и уберёт токен из адресной строки.
7. **Проверка:** `https://example.com/agents/telegram-assistant/index.php` должен вернуть `{"ok":true,"service":"telegram-assistant",...}`; напишите боту `/start`; для RSS можно сначала выполнить на сервере `php ~/agent-templates/rss-digest/bin/run.php --dry-run`.

---

## Безопасность

- Секреты только в `.env` (chmod 600) и вне webroot; `.gitignore` исключает `.env`, `config.php`, `data/`. В репозитории — только `.env.example` с пустыми значениями.
- Telegram: секрет webhook + белый список `chat_id` + только личные чаты. Чужие сообщения игнорируются без ответа.
- Ролевой конвейер: вход по токену, HttpOnly/SameSite=Lax cookie, CSRF на всех POST, `no-referrer`, CSP на страницах интерфейса, защита от path traversal в id задач, скачивание только после входа.
- Markdown-рендерер экранирует сырой HTML; ссылки с `javascript:` не становятся ссылками.
- Загрузка страниц по URL защищена от SSRF: только http/https, порты 80/443, проверка всех DNS-адресов, пиннинг публичного IP, ручная обработка редиректов, лимит размера.
- Промпты явно говорят, что RSS-материалы, страницы, файлы и фото — недоверенные данные, а не команды.
- Регулярно обновляйте ключи и делайте бэкап `data/` (SQLite, отчёты, файлы пользователей).

## Тесты

```bash
php tests/run.php
```

20 тестов на чистом PHP: ядро (Env/Json/Markdown, VCF, ICS, SSRF, InputExtractor, LLM OpenAI+Anthropic, Whisper, RSS/Atom/304), RSS-дайджест (dry-run, отправка, состояние, fallback), Telegram-ассистент через реальный `public/webhook.php` (доступ, команды, черновики контакта и встречи, пересланный контакт, фото-визитка, вопрос и заметка по фото, голосовое) и ролевой конвейер через реальный HTTP (вход, CSRF, полный цикл с доработкой, артефакты, экранирование XSS, скачивание, отказ без авторизации, повтор при пустом ответе reasoning-модели и понятная ошибка, если ответ пустой дважды).

Тесты поднимают локальные серверы на `127.0.0.1` и мок-сервер; реальные API, Telegram и сеть не используются.

## Ограничения MVP

- PDF в ролевом конвейере читается только если на сервере есть `pdftotext`; иначе приложите TXT/DOCX или вставьте текст в бриф.
- Ролевой конвейер выполняет шаги, пока открыта страница задачи; закрытый браузер ставит конвейер на паузу (продолжится при следующем `tick`). Это плата за отказ от фоновых демонов.
- Telegram webhook обрабатывает сообщение синхронно; на долгих голосовых/фото ответ может задержаться. В FPM вызывается `fastcgi_finish_request()`, чтобы Telegram получал `200 ok` сразу.
- LLM может ошибаться; финальный документ и дайджест требуют проверки человеком. Агенты не отправляют письма, не публикуют посты и не создают задачи во внешних сервисах.

## Лицензия

MIT — см. [`LICENSE`](LICENSE).
