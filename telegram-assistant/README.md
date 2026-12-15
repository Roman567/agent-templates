# Telegram-ассистент (агент коммуникаций)

Личный Telegram-ассистент-оркестратор. Понимает текст, голосовые, фото и пересланные контакты и превращает их в файлы контактов `.vcf`, встреч `.ics` и заметок `.md`.

## Что умеет

- **Текст** → LLM-оркестратор с tool-calling (`create_contact`, `create_event`, `save_note`, `ask_user`, `cancel_draft`).
- **Голосовое** → скачивание из Telegram → Whisper API → текст → оркестратор. Ответы бота всегда текстовые/файловые, без озвучки.
- **Фото** → vision-LLM возвращает JSON с рекомендуемым действием:
  - извлечь контакт с визитки → `.vcf`;
  - прочитать текст;
  - ответить на вопрос по изображению;
  - сохранить как заметку → `.md`.
- **Пересланный контакт Telegram** → `.vcf` без LLM.
- **Уточняющие вопросы.** PHP проверяет обязательные поля. Если данных не хватает (например, у контакта нет телефона/email/Telegram/сайта, у встречи — времени начала), черновик сохраняется в SQLite, бот задаёт вопрос, а после ответа продолжает с того же места.
- **Результаты** приходят документом в Telegram и сохраняются копией в `data/users/<chat_id>/{contacts,events,notes}/`.

## Доступ

- Только владелец: белый список `ALLOWED_CHAT_IDS` (несколько ID — через запятую).
- Только личные чаты (`chat.type === "private"`). Сообщения из групп и от чужих чатов игнорируются и не тратят API.
- Webhook проверяет заголовок `X-Telegram-Bot-Api-Secret-Token`; значение задаётся в `TELEGRAM_WEBHOOK_SECRET` и передаётся Telegram при установке webhook.

## Файлы

```text
telegram-assistant/
├── public/webhook.php      # единственная публичная точка входа для Telegram
├── public/index.php        # health-check {"ok":true,...}
├── src/App.php             # сборка зависимостей
├── src/Handler.php         # маршрутизация: текст/голос/фото/контакт/команды
├── src/Orchestrator.php    # цикл tool-calling, история, черновики в промпте
├── src/Tools.php           # схемы инструментов, валидация, создание файлов, отправка
├── src/Vision.php          # разбор фото через vision-LLM
├── src/State.php           # SQLite: messages, drafts
├── prompts/orchestrator.md # системный промпт оркестратора (редактируйте под задачу)
├── prompts/vision.md       # промпт разбора изображений
├── bin/set-webhook.php     # установка/проверка webhook
├── bin/cron.php            # чистка временных загрузок, истории и старых черновиков
├── config.example.php      # настройки, читающие env
└── .env                    # секреты (создаётся вручную, не коммитится)
```

`src/`, `prompts/`, `config.php`, `.env`, `data/` лежат **вне webroot** — в интернет смотрит только `public/`.

## Настройка

1. Создайте бота у [@BotFather](https://t.me/BotFather) → `/newbot`, получите токен.
2. Скопируйте конфиг и окружение:
   ```bash
   cp config.example.php config.php
   cp ../.env.example .env
   chmod 600 .env
   ```
3. Заполните `.env`:
   ```dotenv
   APP_TIMEZONE=Europe/Moscow
   TELEGRAM_BOT_TOKEN=123456:AA...
   TELEGRAM_WEBHOOK_SECRET=<openssl rand -hex 32>
   TELEGRAM_WEBHOOK_URL=https://example.com/agents/telegram-assistant/webhook.php
   ALLOWED_CHAT_IDS=123456789

   LLM_PROVIDER=openai
   LLM_BASE_URL=https://api.openai.com/v1
   LLM_API_KEY=...
   LLM_MODEL=<модель с поддержкой tool-calling>
   LLM_VISION_MODEL=<vision-модель; если пусто — LLM_MODEL>

   WHISPER_BASE_URL=https://api.openai.com/v1
   WHISPER_API_KEY=...
   WHISPER_MODEL=whisper-1
   WHISPER_LANGUAGE=ru
   ```
   `ALLOWED_CHAT_IDS` можно узнать через @userinfobot или из `data/logs/assistant.log`: при сообщении из чата вне белого списка туда пишется `chat_id`, но сам бот чужим чатам не отвечает. После добавления в белый список команда `/id` покажет `chat_id` и `user_id`.
4. Проверьте конфигурацию:
   ```bash
   php ../.opencode/skills/agent-setup/scripts/check.php
   # при желании: php ../.opencode/skills/agent-setup/scripts/check.php --live
   ```
5. Задеплойте (см. корневой `README.md` и `deploy/deploy.sh`) и установите webhook:
   ```bash
   php bin/set-webhook.php https://example.com/agents/telegram-assistant/webhook.php
   php bin/set-webhook.php --info
   ```
   Альтернатива без аргумента: `TELEGRAM_WEBHOOK_URL` в `.env`, затем `php bin/set-webhook.php`. Удалить webhook: `php bin/set-webhook.php --delete`.
6. Добавьте cron для обслуживания (например, раз в час):
   ```cron
   17 * * * * /usr/bin/php /var/www/uXXXXXXX/data/agent-templates/telegram-assistant/bin/cron.php >> /var/www/uXXXXXXX/data/agent-templates/telegram-assistant/data/logs/cron.log 2>&1
   ```
7. Напишите боту `/start` и проверьте сценарии из раздела «Примеры».

## Команды бота

| Команда | Действие |
|---|---|
| `/start`, `/help` | Приветствие и список возможностей |
| `/id` | Показать `chat_id` и `user_id` |
| `/cancel` | Отменить текущий черновик |
| `/reset` | Очистить историю диалога и черновик |

## Примеры запросов

- «Создай контакт: Иван Петров, +7 999 123-45-67, ivan@example.com»
- «Запиши встречу с командой завтра в 15:00 на час, переговорная „Москва“»
- «Создай контакт Анна Смирнова» → бот спросит телефон/email/Telegram/сайт → «+7 999 000-11-22» → пришлёт `.vcf`
- Голосовое: «Создай встречу 20 декабря в 15:00 с командой»
- Фото визитки с подписью «Извлеки контакт в vcf» или без подписи
- Фото с подписью «Что написано на фото?» / «Сохрани как заметку»
- Пересланная карточка контакта из Telegram

## Как устроена оркестрация

1. `Handler` проверяет доступ, команды и тип сообщения.
2. Текст (или расшифровка голоса, или результат vision-анализа) передаётся в `Orchestrator::handleTurn()`.
3. В системный промпт подставляются текущие дата/время, часовой пояс и активный черновик из SQLite.
4. LLM возвращает либо обычный текст, либо вызов инструмента. `Tools::execute()` валидирует и нормализует аргументы, объединяет их с черновиком и:
   - при нехватке полей сохраняет черновик и возвращает `needs_clarification` — оркестратор сразу отправляет вопрос пользователю (без лишнего вызова LLM);
   - при успехе создаёт файл, отправляет его документом в чат, очищает черновик и возвращает `status: ok`.
5. После успешного инструмента оркестратор делает финальный текстовый ответ и сохраняет его в историю.

Черновики хранятся в таблице `drafts`, история — в `messages` базы `data/assistant.sqlite` (WAL). Временные фото и голосовые лежат в `data/uploads/` и чистятся cron-скриптом.

## Переменные окружения

| Переменная | Обязательна | Назначение |
|---|---|---|
| `TELEGRAM_BOT_TOKEN` | да | Токен бота |
| `TELEGRAM_WEBHOOK_SECRET` | да | Секрет заголовка Telegram; без него webhook отвечает `403` |
| `ALLOWED_CHAT_IDS` | да | Белый список chat_id |
| `LLM_PROVIDER`, `LLM_API_KEY`, `LLM_MODEL` | да | LLM (OpenAI-совместимый или Anthropic) |
| `LLM_BASE_URL` | нет | Для OpenAI-совместимого шлюза; по умолчанию `https://api.openai.com/v1` |
| `LLM_VISION_MODEL` | нет | Модель для фото; если пусто — `LLM_MODEL` |
| `WHISPER_API_KEY` | да (или `LLM_API_KEY`) | Ключ Whisper-совместимого API |
| `WHISPER_BASE_URL`, `WHISPER_MODEL`, `WHISPER_LANGUAGE` | нет | По умолчанию `https://api.openai.com/v1`, `whisper-1`, `ru` |
| `TELEGRAM_WEBHOOK_URL` | нет | URL для `bin/set-webhook.php` |
| `APP_TIMEZONE` | нет | По умолчанию `Europe/Moscow` |
| `ASSISTANT_DATA_DIR`, `ASSISTANT_DB`, `ASSISTANT_USERS_DIR`, `ASSISTANT_UPLOADS_DIR`, `ASSISTANT_LOGS_DIR` | нет | Переопределение путей данных |
| `ASSISTANT_HISTORY_MESSAGES`, `ASSISTANT_MAX_TOOL_ROUNDS`, `ASSISTANT_KEEP_UPLOADS_DAYS` | нет | Лимиты (20 сообщений, 6 раундов, 7 дней) |

## Безопасность и эксплуатация

- Токен бота и ключи никогда не попадают в ответы и логи; `Shared\Http` не выводит URL с токеном в текст ошибок.
- Секрет webhook сравнивается через `hash_equals`; без настроенного секрета запросы отклоняются.
- Фото и голос ограничены по размеру (10 МБ и 20 МБ), скачанные файлы получают уникальные имена.
- Логи: `data/logs/assistant.log` (JSON-строки). Там только метаданные и тексты ошибок, без секретов.
- При ошибке LLM/Whisper бот отвечает вежливым сообщением, а подробности пишет в лог.

## Типичные проблемы

| Симптом | Что проверить |
|---|---|
| Webhook отвечает `403` | `TELEGRAM_WEBHOOK_SECRET` в `.env` совпадает с тем, что установлен через `set-webhook.php`; переустановите webhook |
| Бот молчит | `ALLOWED_CHAT_IDS` содержит ваш chat_id; чат личный; `bin/set-webhook.php --info` показывает `url` и `last_error_message` |
| «Не удалось обработать сообщение» | `data/logs/assistant.log`: ключ/модель LLM, лимиты, доступность API |
| Фото не распознаётся | `LLM_VISION_MODEL` поддерживает изображения; размер фото в лимите |
| Голос не распознаётся | `WHISPER_API_KEY`, `WHISPER_BASE_URL`, `WHISPER_MODEL`; формат OGG/Opus поддерживается выбранным провайдером |
| Встреча сохраняется не в том часовом поясе | `APP_TIMEZONE` в `.env`; модель получает текущее время в этом поясе |

## Тесты

Из корня репозитория: `php tests/run.php`. Сценарии ассистента прогоняются через настоящий `public/webhook.php` на встроенном сервере PHP с мок-сервером Telegram/LLM/Whisper: доступ, команды, черновик контакта → `.vcf`, черновик встречи → `.ics`, пересланный контакт, фото-визитка, вопрос по фото, заметка с фото, голосовое → Whisper → `.ics`.
