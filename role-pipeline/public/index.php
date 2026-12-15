<?php

declare(strict_types=1);

/**
 * Единственная точка входа ролевого конвейера.
 * Работает и в подкаталоге shared-хостинга, и во встроенном сервере PHP.
 */

// Код агента лежит вне webroot. При деплое рядом создаётся _agent_root.php
// с абсолютным путём к каталогу агента; локально используется родительский каталог.
$agentRoot = dirname(__DIR__);
$rootFile = __DIR__ . '/_agent_root.php';
if (is_file($rootFile)) {
    $resolved = require $rootFile;
    if (is_string($resolved) && is_dir($resolved) && is_file($resolved . '/bootstrap.php')) {
        $agentRoot = rtrim($resolved, '/');
    }
}
require_once $agentRoot . '/bootstrap.php';

use RolePipeline\InputExtractor;
use RolePipeline\JobStore;
use RolePipeline\Pipeline;
use Shared\LlmClient;
use Shared\Logger;
use Shared\Text;

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
set_time_limit(180);
date_default_timezone_set((string)($config['timezone'] ?? 'Europe/Moscow'));

$action = (string)($_GET['action'] ?? 'home');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$isApi = in_array($action, ['state', 'tick', 'retry'], true);
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: SAMEORIGIN');
header('Cache-Control: no-store, max-age=0');
if (!$isApi && !in_array($action, ['view', 'download'], true)) {
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'self'; base-uri 'none'; form-action 'self'");
}

$cookieName = 'role_pipeline_auth';
$token = trim((string)($config['access_token'] ?? ''));
$cookieValue = $token !== '' ? hash_hmac('sha256', 'role-pipeline-auth-v1', $token) : '';
$cookiePath = (static function (): string {
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $dir = rtrim(dirname($script), '/');
    return $dir === '' ? '/' : $dir . '/';
})();
$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

$logger = null;
$store = null;
$pipeline = null;
try {
    $logger = new Logger((string)$config['storage']['logs_dir'], 'pipeline');
    $store = new JobStore((string)$config['storage']['jobs_dir']);

    $render = static function (string $view, array $vars = []) use ($config, $action, $token, $agentRoot): void {
        $vars['config'] = $config;
        $vars['action'] = $action;
        $vars['tokenConfigured'] = $token !== '';
        extract($vars, EXTR_SKIP);
        require $agentRoot . '/views/' . $view . '.php';
    };

    $setAuthCookie = static function () use ($cookieName, $cookieValue, $cookiePath, $isHttps): void {
        if (PHP_VERSION_ID >= 70300) {
            setcookie($cookieName, $cookieValue, [
                'expires' => time() + 30 * 86400,
                'path' => $cookiePath,
                'secure' => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        } else {
            setcookie($cookieName, $cookieValue, time() + 30 * 86400, $cookiePath, '', $isHttps, true);
        }
        $_COOKIE[$cookieName] = $cookieValue;
    };

    $clearAuthCookie = static function () use ($cookieName, $cookiePath, $isHttps): void {
        setcookie($cookieName, '', [
            'expires' => time() - 3600,
            'path' => $cookiePath,
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE[$cookieName]);
    };

    $isAuthed = static function () use ($cookieName, $cookieValue): bool {
        if ($cookieValue === '') {
            return false;
        }
        $cookie = $_COOKIE[$cookieName] ?? '';
        return is_string($cookie) && $cookie !== '' && hash_equals($cookieValue, $cookie);
    };

    $csrfFor = static fn(string $authCookie): string => hash_hmac('sha256', 'role-pipeline-csrf-v1', $authCookie);

    $verifyCsrf = static function () use ($csrfFor, $token): bool {
        $provided = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!is_string($provided) || $provided === '') {
            return false;
        }
        $authCookie = hash_hmac('sha256', 'role-pipeline-auth-v1', $token);
        return hash_equals($csrfFor($authCookie), $provided);
    };

    $jsonOut = static function (array $payload, int $status = 200) use ($jsonFlags): never {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, $jsonFlags);
        exit;
    };

    $getPipeline = static function () use (&$pipeline, $config, $store, $logger): Pipeline {
        if (!$pipeline instanceof Pipeline) {
            $pipeline = new Pipeline($config, new LlmClient($config['llm']), $store, $logger);
        }
        return $pipeline;
    };

    // Без секретного токена приложение не работает.
    if ($token === '') {
        http_response_code(500);
        $render('error', [
            'pageTitle' => 'Настройка не завершена',
            'heading' => 'Не задан секретный токен',
            'message' => 'Добавьте PIPELINE_ACCESS_TOKEN в .env (например, openssl rand -hex 24) и обновите страницу.',
            'showLogout' => false,
        ]);
        exit;
    }

    if ($action === 'logout') {
        $clearAuthCookie();
        header('Location: ./', true, 303);
        exit;
    }

    if ($action === 'login') {
        $provided = trim((string)($_POST['token'] ?? $_GET['token'] ?? ''));
        if ($provided !== '' && hash_equals($token, $provided)) {
            $setAuthCookie();
            header('Location: ./', true, 303);
            exit;
        }
        usleep(700000);
        http_response_code(401);
        $render('login', ['pageTitle' => 'Вход', 'error' => 'Неверный токен доступа.']);
        exit;
    }

    $authed = $isAuthed();
    $queryToken = (string)($_GET['token'] ?? $_POST['token'] ?? '');
    if (!$authed && $queryToken !== '' && hash_equals($token, $queryToken)) {
        $setAuthCookie();
        $authed = true;
        if ($action === 'home' && $method === 'GET') {
            header('Location: ./', true, 303);
            exit;
        }
    }

    if (!$authed) {
        if ($isApi) {
            $jsonOut(['ok' => false, 'error' => 'unauthorized'], 401);
        }
        if ($action === 'home' && $method === 'GET') {
            $render('login', ['pageTitle' => 'Вход', 'error' => null]);
            exit;
        }
        http_response_code(401);
        $render('login', ['pageTitle' => 'Вход', 'error' => 'Сначала войдите по токену.']);
        exit;
    }

    $authCookie = hash_hmac('sha256', 'role-pipeline-auth-v1', $token);
    $csrf = $csrfFor($authCookie);

    switch ($action) {
        case 'home':
            $render('form', [
                'pageTitle' => 'Новый документ',
                'csrf' => $csrf,
                'errors' => [],
                'old' => ['topic' => '', 'doc_type' => (string)(($config['document_types'][0]) ?? 'Документ'), 'brief' => '', 'urls' => ''],
                'showLogout' => true,
            ]);
            exit;

        case 'create':
            if ($method !== 'POST') {
                header('Location: ./', true, 303);
                exit;
            }
            if (!$verifyCsrf()) {
                http_response_code(419);
                $render('error', ['pageTitle' => 'Сессия устарела', 'heading' => 'Сессия устарела', 'message' => 'Обновите страницу и отправьте форму ещё раз.', 'showLogout' => true]);
                exit;
            }
            $limits = is_array($config['limits'] ?? null) ? $config['limits'] : [];
            $types = is_array($config['document_types'] ?? null) ? $config['document_types'] : [];
            $topic = trim((string)($_POST['topic'] ?? ''));
            $docType = trim((string)($_POST['doc_type'] ?? ''));
            $brief = trim((string)($_POST['brief'] ?? ''));
            $urlsRaw = trim((string)($_POST['urls'] ?? ''));
            $errors = [];

            if ($topic === '') {
                $errors[] = 'Укажите тему документа.';
            } elseif (mb_strlen($topic, 'UTF-8') > (int)($limits['max_topic_chars'] ?? 300)) {
                $errors[] = 'Тема слишком длинная — сократите до ' . (int)($limits['max_topic_chars'] ?? 300) . ' символов.';
            }
            if (!in_array($docType, $types, true)) {
                $errors[] = 'Выберите тип документа из списка.';
            }
            $maxBrief = (int)($limits['max_brief_chars'] ?? 8000);
            if (mb_strlen($brief, 'UTF-8') > $maxBrief) {
                $errors[] = 'Бриф слишком длинный — сократите до ' . $maxBrief . ' символов.';
            }
            if ($brief === '' && $urlsRaw === '' && empty($_FILES['attachments']['name'][0] ?? null)) {
                $errors[] = 'Добавьте вводные: заполните бриф, приложите файл или укажите ссылку.';
            }

            $maxUrls = max(1, (int)($limits['max_urls'] ?? 8));
            $urls = [];
            foreach (preg_split('/[\r\n]+/', $urlsRaw) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                if (!filter_var($line, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $line)) {
                    $errors[] = 'Некорректная ссылка: ' . Text::truncate($line, 120) . '. Нужны ссылки вида https://…';
                    continue;
                }
                $urls[] = $line;
            }
            $urls = array_values(array_unique($urls));
            if (count($urls) > $maxUrls) {
                $errors[] = 'Слишком много ссылок — максимум ' . $maxUrls . '.';
            }

            $maxAttachments = max(1, (int)($limits['max_attachments'] ?? 5));
            $maxBytes = max(1024, (int)($limits['max_upload_bytes'] ?? (2 * 1024 * 1024)));
            $maxAttachChars = max(1000, (int)($limits['max_attachment_chars'] ?? 80000));
            $uploads = normalizeUploads($_FILES['attachments'] ?? null);
            if (count($uploads) > $maxAttachments) {
                $errors[] = 'Слишком много файлов — максимум ' . $maxAttachments . '.';
            }
            $attachmentTexts = [];
            $inputNotes = [];
            foreach (array_slice($uploads, 0, $maxAttachments) as $upload) {
                $originalName = Text::safeDisplayFilename((string)$upload['name']);
                $errorCode = (int)$upload['error'];
                if ($errorCode === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE) {
                    $errors[] = 'Файл «' . $originalName . '» больше допустимого размера (' . (int)round($maxBytes / 1024 / 1024) . ' МБ).';
                    continue;
                }
                if ($errorCode !== UPLOAD_ERR_OK) {
                    $errors[] = 'Не удалось загрузить файл «' . $originalName . '» (код ошибки ' . $errorCode . ').';
                    continue;
                }
                $tmp = (string)$upload['tmp_name'];
                $size = (int)$upload['size'];
                if ($size > $maxBytes) {
                    $errors[] = 'Файл «' . $originalName . '» больше ' . (int)round($maxBytes / 1024 / 1024) . ' МБ.';
                    continue;
                }
                if ($tmp === '' || !is_uploaded_file($tmp)) {
                    $errors[] = 'Загрузка файла «' . $originalName . '» не подтверждена.';
                    continue;
                }
                $extracted = InputExtractor::extract($tmp, $originalName, $maxAttachChars);
                if ($extracted['text'] !== '') {
                    $attachmentTexts[] = ['name' => $originalName, 'text' => $extracted['text']];
                }
                if ($extracted['note'] !== '') {
                    $inputNotes[] = $originalName . ': ' . $extracted['note'];
                }
            }

            // Если POST превысил post_max_size, PHP очищает $_POST и $_FILES.
            if ($method === 'POST' && $_POST === [] && $_FILES === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                $errors[] = 'Слишком большой запрос: уменьшите размер файлов (лимит хостинга около 8 МБ на запрос).';
            }
            if ($errors === [] && $brief === '' && $urls === [] && $attachmentTexts === []) {
                $errors[] = 'Не удалось получить текст из приложенных файлов, а бриф пуст. Заполните бриф или приложите файл в поддерживаемом формате.';
            }

            if ($errors !== []) {
                http_response_code(422);
                $render('form', [
                    'pageTitle' => 'Новый документ',
                    'csrf' => $csrf,
                    'errors' => $errors,
                    'old' => ['topic' => $topic, 'doc_type' => $docType, 'brief' => $brief, 'urls' => $urlsRaw],
                    'showLogout' => true,
                ]);
                exit;
            }

            $job = $store->create([
                'topic' => $topic,
                'doc_type' => $docType,
                'brief' => $brief,
                'urls' => array_slice($urls, 0, $maxUrls),
                'input_notes' => $inputNotes,
            ], $attachmentTexts);
            $logger->info('Создана задача конвейера', ['job' => $job['id'], 'topic' => Text::truncate($topic, 120)]);
            header('Location: ?action=job&id=' . rawurlencode((string)$job['id']), true, 303);
            exit;

        case 'job':
            $id = (string)($_GET['id'] ?? '');
            if (!$store->isValidId($id) || !$store->exists($id)) {
                http_response_code(404);
                $render('error', ['pageTitle' => 'Задача не найдена', 'heading' => 'Задача не найдена', 'message' => 'Возможно, ссылка устарела или идентификатор указан неверно.', 'showLogout' => true]);
                exit;
            }
            $job = $store->load($id);
            $render('job', [
                'pageTitle' => (string)$job['topic'],
                'csrf' => $csrf,
                'job' => $job,
                'showLogout' => true,
            ]);
            exit;

        case 'state':
            $id = (string)($_GET['id'] ?? '');
            if (!$store->isValidId($id) || !$store->exists($id)) {
                $jsonOut(['ok' => false, 'error' => 'not_found'], 404);
            }
            $job = $store->load($id);
            $jsonOut(['ok' => true, 'job' => $getPipeline()->publicState($job)]);

        case 'tick':
            if ($method !== 'POST') {
                $jsonOut(['ok' => false, 'error' => 'method_not_allowed'], 405);
            }
            if (!$verifyCsrf()) {
                $jsonOut(['ok' => false, 'error' => 'csrf'], 419);
            }
            $id = (string)($_POST['id'] ?? '');
            if (!$store->isValidId($id) || !$store->exists($id)) {
                $jsonOut(['ok' => false, 'error' => 'not_found'], 404);
            }
            $result = $getPipeline()->runTick($id);
            $jsonOut(['ok' => true, 'busy' => $result['busy'], 'job' => $result['job']]);

        case 'retry':
            if ($method !== 'POST') {
                $jsonOut(['ok' => false, 'error' => 'method_not_allowed'], 405);
            }
            if (!$verifyCsrf()) {
                $jsonOut(['ok' => false, 'error' => 'csrf'], 419);
            }
            $id = (string)($_POST['id'] ?? '');
            if (!$store->isValidId($id) || !$store->exists($id)) {
                $jsonOut(['ok' => false, 'error' => 'not_found'], 404);
            }
            $result = $getPipeline()->retry($id);
            $jsonOut(['ok' => true, 'busy' => $result['busy'], 'job' => $result['job']]);

        case 'view':
            $id = (string)($_GET['id'] ?? '');
            if (!$store->isValidId($id) || !$store->exists($id)) {
                http_response_code(404);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Задача не найдена';
                exit;
            }
            $job = $store->load($id);
            $html = $store->readFile($job, 'final/document.html');
            if (($job['status'] ?? '') !== 'done' || $html === null) {
                http_response_code(409);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Документ ещё не готов';
                exit;
            }
            header('Content-Type: text/html; charset=utf-8');
            echo $html;
            exit;

        case 'download':
            $id = (string)($_GET['id'] ?? '');
            $format = (string)($_GET['format'] ?? 'md');
            if (!in_array($format, ['md', 'html'], true)) {
                http_response_code(400);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Неизвестный формат';
                exit;
            }
            if (!$store->isValidId($id) || !$store->exists($id)) {
                http_response_code(404);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Задача не найдена';
                exit;
            }
            $job = $store->load($id);
            $content = $store->readFile($job, 'final/document.' . $format);
            if (($job['status'] ?? '') !== 'done' || $content === null) {
                http_response_code(409);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Документ ещё не готов';
                exit;
            }
            $filename = Text::slug((string)$job['topic'], 'document', 50) . '-document.' . $format;
            header('Content-Type: ' . ($format === 'md' ? 'text/markdown; charset=utf-8' : 'text/html; charset=utf-8'));
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($content));
            echo $content;
            exit;

        default:
            http_response_code(404);
            $render('error', ['pageTitle' => 'Страница не найдена', 'heading' => 'Страница не найдена', 'message' => 'Проверьте адрес или вернитесь к форме.', 'showLogout' => true]);
            exit;
    }
} catch (\Throwable $e) {
    if ($logger !== null) {
        $logger->error('Ошибка веб-контроллера конвейера', [
            'action' => $action,
            'exception' => get_class($e),
            'error' => $e->getMessage(),
        ]);
    }
    if ($isApi) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'internal_error'], $jsonFlags);
        exit;
    }
    http_response_code(500);
    $message = 'Внутренняя ошибка сервера. Подробности записаны в лог.';
    $showLogout = false;
    require $agentRoot . '/views/error.php';
    exit;
}

/**
 * Привести $_FILES['attachments'] к списку файлов.
 *
 * @return list<array{name:string, type:string, tmp_name:string, error:int, size:int}>
 */
function normalizeUploads(mixed $files): array
{
    if (!is_array($files) || !isset($files['name'])) {
        return [];
    }
    if (!is_array($files['name'])) {
        return [[
            'name' => (string)$files['name'],
            'type' => (string)($files['type'] ?? ''),
            'tmp_name' => (string)($files['tmp_name'] ?? ''),
            'error' => (int)($files['error'] ?? UPLOAD_ERR_NO_FILE),
            'size' => (int)($files['size'] ?? 0),
        ]];
    }
    $out = [];
    foreach ($files['name'] as $index => $name) {
        $out[] = [
            'name' => (string)$name,
            'type' => (string)($files['type'][$index] ?? ''),
            'tmp_name' => (string)($files['tmp_name'][$index] ?? ''),
            'error' => (int)($files['error'][$index] ?? UPLOAD_ERR_NO_FILE),
            'size' => (int)($files['size'][$index] ?? 0),
        ];
    }
    return $out;
}
