<?php

declare(strict_types=1);

use Shared\Env;

$dataDir = Env::get('PIPELINE_DATA_DIR', __DIR__ . '/data');

return [
    'timezone' => Env::get('APP_TIMEZONE', 'Europe/Moscow'),

    // Секретный токен доступа. Сгенерируйте: openssl rand -hex 24
    'access_token' => Env::get('PIPELINE_ACCESS_TOKEN', ''),

    'max_revisions' => Env::int('PIPELINE_MAX_REVISIONS', 2),

    'document_types' => [
        'Коммерческое предложение',
        'Аналитическая записка',
        'Статья',
        'Письмо',
        'Другое',
    ],

    'llm' => [
        'provider' => Env::get('LLM_PROVIDER', 'openai'),
        'api_key' => Env::get('LLM_API_KEY', ''),
        'base_url' => Env::get('LLM_BASE_URL', ''),
        'model' => Env::get('LLM_MODEL', ''),
        'temperature' => Env::float('LLM_TEMPERATURE', 0.3),
        'max_tokens' => Env::int('LLM_MAX_TOKENS', 3000),
        'timeout' => Env::int('LLM_TIMEOUT', 120),
    ],

    // Модель и лимиты для каждой роли (можно переопределить моделью из env).
    'roles' => [
        'researcher' => [
            'model' => Env::get('PIPELINE_RESEARCHER_MODEL', ''),
            'temperature' => 0.2,
            'max_tokens' => Env::int('PIPELINE_RESEARCHER_MAX_TOKENS', 2500),
        ],
        'analyst' => [
            'model' => Env::get('PIPELINE_ANALYST_MODEL', ''),
            'temperature' => 0.3,
            'max_tokens' => Env::int('PIPELINE_ANALYST_MAX_TOKENS', 2500),
        ],
        'copywriter' => [
            'model' => Env::get('PIPELINE_COPYWRITER_MODEL', ''),
            'temperature' => 0.5,
            'max_tokens' => Env::int('PIPELINE_COPYWRITER_MAX_TOKENS', 4000),
        ],
        'critic' => [
            'model' => Env::get('PIPELINE_CRITIC_MODEL', ''),
            'temperature' => 0.1,
            'max_tokens' => Env::int('PIPELINE_CRITIC_MAX_TOKENS', 1800),
        ],
    ],

    'limits' => [
        'max_upload_bytes' => 2 * 1024 * 1024,
        'max_attachments' => 5,
        'max_urls' => 8,
        'max_topic_chars' => 300,
        'max_brief_chars' => Env::int('PIPELINE_MAX_BRIEF_CHARS', 8000),
        'max_attachment_chars' => 80000,
        'max_url_chars' => Env::int('PIPELINE_MAX_URL_CHARS', 12000),
        'max_total_source_chars' => Env::int('PIPELINE_MAX_TOTAL_SOURCE_CHARS', 45000),
        'url_timeout' => Env::int('PIPELINE_URL_TIMEOUT', 12),
        'url_budget_seconds' => Env::int('PIPELINE_URL_BUDGET', 45),
    ],

    'storage' => [
        'data_dir' => $dataDir,
        'jobs_dir' => Env::get('PIPELINE_JOBS_DIR', $dataDir . '/jobs'),
        'logs_dir' => Env::get('PIPELINE_LOGS_DIR', $dataDir . '/logs'),
    ],

    'prompts_dir' => __DIR__ . '/prompts',
];
