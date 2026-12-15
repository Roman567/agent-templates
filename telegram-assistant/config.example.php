<?php

declare(strict_types=1);

use Shared\Env;

$dataDir = Env::get('ASSISTANT_DATA_DIR', __DIR__ . '/data');

return [
    'timezone' => Env::get('APP_TIMEZONE', 'Europe/Moscow'),

    // Белый список chat_id владельца. Несколько ID — через запятую.
    'allowed_chat_ids' => Env::ids('ALLOWED_CHAT_IDS'),

    'telegram' => [
        'token' => Env::get('TELEGRAM_BOT_TOKEN', ''),
        'webhook_secret' => Env::get('TELEGRAM_WEBHOOK_SECRET', ''),
        'api_base' => Env::get('TELEGRAM_API_BASE', 'https://api.telegram.org'),
        'webhook_url' => Env::get('TELEGRAM_WEBHOOK_URL', ''),
        'timeout' => Env::int('TELEGRAM_TIMEOUT', 30),
    ],

    'llm' => [
        'provider' => Env::get('LLM_PROVIDER', 'openai'),
        'api_key' => Env::get('LLM_API_KEY', ''),
        'base_url' => Env::get('LLM_BASE_URL', ''),
        'model' => Env::get('LLM_MODEL', ''),
        'vision_model' => Env::get('LLM_VISION_MODEL', ''),
        'temperature' => Env::float('LLM_TEMPERATURE', 0.2),
        'max_tokens' => Env::int('LLM_MAX_TOKENS', 1500),
        'timeout' => Env::int('LLM_TIMEOUT', 90),
    ],

    'whisper' => [
        'api_key' => Env::get('WHISPER_API_KEY', Env::get('LLM_API_KEY', '')),
        'base_url' => Env::get('WHISPER_BASE_URL', 'https://api.openai.com/v1'),
        'model' => Env::get('WHISPER_MODEL', 'whisper-1'),
        'language' => Env::get('WHISPER_LANGUAGE', 'ru'),
        'timeout' => Env::int('WHISPER_TIMEOUT', 120),
    ],

    'storage' => [
        'data_dir' => $dataDir,
        'database' => Env::get('ASSISTANT_DB', $dataDir . '/assistant.sqlite'),
        'users_dir' => Env::get('ASSISTANT_USERS_DIR', $dataDir . '/users'),
        'uploads_dir' => Env::get('ASSISTANT_UPLOADS_DIR', $dataDir . '/uploads'),
        'logs_dir' => Env::get('ASSISTANT_LOGS_DIR', $dataDir . '/logs'),
    ],

    'prompts_dir' => __DIR__ . '/prompts',

    'limits' => [
        'history_messages' => Env::int('ASSISTANT_HISTORY_MESSAGES', 20),
        'max_tool_rounds' => Env::int('ASSISTANT_MAX_TOOL_ROUNDS', 6),
        'max_photo_bytes' => 10 * 1024 * 1024,
        'max_voice_bytes' => 20 * 1024 * 1024,
        'keep_uploads_days' => Env::int('ASSISTANT_KEEP_UPLOADS_DAYS', 7),
    ],
];
