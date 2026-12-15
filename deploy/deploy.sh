#!/usr/bin/env bash
# ============================================================================
# Деплой шаблонов на shared-хостинг (host-o / Reg.ru и аналогичный).
#
# Код и секреты лежат ВНЕ webroot:
#   DEPLOY_PATH = agent-templates                (относительно ~ пользователя хостинга)
#   WEB_PATH    = www/example.com/agents         (относительно ~; публичная часть)
#
# Использование:
#   DEPLOY_HOST=hosting \
#   DEPLOY_PATH=agent-templates \
#   WEB_PATH=www/example.com/agents \
#   bash deploy/deploy.sh
#
# Скрипт:
#   1) синхронизирует репозиторий в DEPLOY_PATH (кроме .env, config.php, data, tests);
#   2) копирует ТОЛЬКО public/ каждого веб-агента в WEB_PATH/<agent>/;
#   3) кладёт рядом _agent_root.php с путём к коду вне webroot (entry points сами
#      подхватывают его через require);
#   4) создаёт каталоги данных и выставляет права.
# .env и config.php на сервере не перезаписываются — создайте их один раз вручную.
# ============================================================================
set -euo pipefail

DEPLOY_HOST="${DEPLOY_HOST:-hosting}"
DEPLOY_PATH="${DEPLOY_PATH:-agent-templates}"
WEB_PATH="${WEB_PATH:-}"
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

if [[ -z "${WEB_PATH}" ]]; then
  echo "Ошибка: задайте WEB_PATH — путь к webroot относительно домашнего каталога на хостинге." >&2
  echo "Пример: WEB_PATH=www/example.com/agents bash deploy/deploy.sh" >&2
  exit 1
fi

# Защита от случайного абсолютного пути или выхода из домашнего каталога.
if [[ "${DEPLOY_PATH}" == /* || "${DEPLOY_PATH}" == *".."* || "${WEB_PATH}" == /* || "${WEB_PATH}" == *".."* ]]; then
  echo "Ошибка: DEPLOY_PATH и WEB_PATH должны быть относительными путями внутри домашнего каталога." >&2
  exit 1
fi

echo "→ Синхронизация кода в ${DEPLOY_HOST}:~/${DEPLOY_PATH}/"
rsync -az --delete \
  --exclude '.git' \
  --exclude '.env' \
  --exclude '**/.env' \
  --exclude 'config.php' \
  --exclude '**/config.php' \
  --exclude 'data' \
  --exclude '**/data' \
  --exclude 'tests' \
  --exclude '.DS_Store' \
  "${REPO_DIR}/" "${DEPLOY_HOST}:${DEPLOY_PATH}/"

echo "→ Публикация public/ в ${DEPLOY_HOST}:~/${WEB_PATH}/"
ssh "${DEPLOY_HOST}" bash -s -- "${DEPLOY_PATH}" "${WEB_PATH}" <<'REMOTE'
set -euo pipefail
DEPLOY_PATH="$1"
WEB_PATH="$2"
cd ~
mkdir -p "${WEB_PATH}/telegram-assistant" "${WEB_PATH}/role-pipeline"
mkdir -p "${DEPLOY_PATH}/telegram-assistant/data" "${DEPLOY_PATH}/rss-digest/data" "${DEPLOY_PATH}/role-pipeline/data"
chmod 700 "${DEPLOY_PATH}/telegram-assistant/data" "${DEPLOY_PATH}/rss-digest/data" "${DEPLOY_PATH}/role-pipeline/data"
rsync -az --delete "${DEPLOY_PATH}/telegram-assistant/public/" "${WEB_PATH}/telegram-assistant/"
rsync -az --delete "${DEPLOY_PATH}/role-pipeline/public/" "${WEB_PATH}/role-pipeline/"
ROOT_ABS="$(pwd)/${DEPLOY_PATH}"
php -r 'file_put_contents($argv[1], "<?php return " . var_export($argv[2], true) . ";\n");' "${WEB_PATH}/telegram-assistant/_agent_root.php" "${ROOT_ABS}/telegram-assistant"
php -r 'file_put_contents($argv[1], "<?php return " . var_export($argv[2], true) . ";\n");' "${WEB_PATH}/role-pipeline/_agent_root.php" "${ROOT_ABS}/role-pipeline"
find "${DEPLOY_PATH}" -name '*.php' -not -path '*/tests/*' -print0 | xargs -0 -n1 php -l >/dev/null
echo 'Готово. Права, пути к коду и синтаксис PHP проверены.'
REMOTE

URL_PATH="${WEB_PATH#www/*/}"
cat <<EOF

Дальше на хостинге (${DEPLOY_HOST}):
  1. Создайте ~/${DEPLOY_PATH}/<agent>/.env (chmod 600) и config.php:
       cp ~/${DEPLOY_PATH}/telegram-assistant/config.example.php ~/${DEPLOY_PATH}/telegram-assistant/config.php
       cp ~/${DEPLOY_PATH}/rss-digest/config.example.php        ~/${DEPLOY_PATH}/rss-digest/config.php
       cp ~/${DEPLOY_PATH}/role-pipeline/config.example.php     ~/${DEPLOY_PATH}/role-pipeline/config.php
  2. Telegram-ассистент:
       cd ~/${DEPLOY_PATH}/telegram-assistant
       php bin/set-webhook.php https://<домен>/${URL_PATH}/telegram-assistant/webhook.php
       php bin/set-webhook.php --info
  3. Добавьте cron-задачи из deploy/crontab.example (пути сделайте абсолютными).
  4. Откройте ролевой конвейер: https://<домен>/${URL_PATH}/role-pipeline/
     и войдите по токену PIPELINE_ACCESS_TOKEN.

Проверка конфигурации без вывода секретов:
  cd ~/${DEPLOY_PATH} && php .opencode/skills/agent-setup/scripts/check.php
EOF
