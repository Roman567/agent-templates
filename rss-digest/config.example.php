<?php

declare(strict_types=1);

use Shared\Env;

$dataDir = Env::get('RSS_DATA_DIR', __DIR__ . '/data');
$chatIds = Env::ids('DIGEST_CHAT_ID');
if ($chatIds === []) {
    $chatIds = Env::ids('ALLOWED_CHAT_IDS');
}
$chatId = Env::get('DIGEST_CHAT_ID') !== null ? (int)(Env::get('DIGEST_CHAT_ID') ?? 0) : (int)($chatIds[0] ?? 0);

return [
    'timezone' => Env::get('APP_TIMEZONE', 'Europe/Moscow'),

    // RSS/Atom-ленты. Можно добавлять сколько угодно источников.
    'feeds' => [
        ['name' => 'Habr — ИИ', 'url' => 'https://habr.com/ru/rss/hubs/artificial_intelligence/articles/?fl=ru'],
        ['name' => 'Hacker News', 'url' => 'https://news.ycombinator.com/rss'],
    ],

    // Ключевые слова — основы слов или фразы. Совпадение ищется с начала слова
    // без учёта регистра: «нейросет» найдёт «нейросети», «нейросетей».
    'keywords' => [
        'искусственный интеллект',
        'нейросет',
        'ИИ-агент',
        'AI-агент',
        'LLM',
        'OpenCode',
        'машинное обучение',
    ],

    // Если в заголовке/описании встречается любое из этих слов — материал исключается.
    'exclude_keywords' => ['реклам', 'скидк', 'промокод', 'ваканс', 'розыгрыш'],

    'max_items_per_feed' => Env::int('RSS_MAX_ITEMS_PER_FEED', 20),
    'max_age_hours' => Env::int('RSS_MAX_AGE_HOURS', 36),
    'max_candidates' => Env::int('RSS_MAX_CANDIDATES', 20),
    'digest_size' => Env::int('RSS_DIGEST_SIZE', 8),
    'seen_ttl_days' => Env::int('RSS_SEEN_TTL_DAYS', 30),
    'notify_when_empty' => true,

    // Куда присылать дайджест. Если пусто — берётся первый ID из ALLOWED_CHAT_IDS.
    'telegram' => [
        'token' => Env::get('TELEGRAM_BOT_TOKEN', ''),
        'chat_id' => $chatId,
        'api_base' => Env::get('TELEGRAM_API_BASE', 'https://api.telegram.org'),
        'timeout' => Env::int('TELEGRAM_TIMEOUT', 30),
    ],

    'llm' => [
        'provider' => Env::get('LLM_PROVIDER', 'openai'),
        'api_key' => Env::get('LLM_API_KEY', ''),
        'base_url' => Env::get('LLM_BASE_URL', ''),
        'model' => Env::get('LLM_MODEL', ''),
        'temperature' => Env::float('LLM_TEMPERATURE', 0.2),
        'max_tokens' => Env::int('LLM_MAX_TOKENS', 3000),
        'timeout' => Env::int('LLM_TIMEOUT', 120),
    ],

    'fetch' => [
        'timeout' => Env::int('RSS_FETCH_TIMEOUT', 20),
        'user_agent' => 'AgentTemplates RSS Digest/1.0 (+PHP)',
    ],

    'storage' => [
        'data_dir' => $dataDir,
        'state_file' => Env::get('RSS_STATE_FILE', $dataDir . '/state.json'),
        'reports_dir' => Env::get('RSS_REPORTS_DIR', $dataDir . '/reports'),
        'logs_dir' => Env::get('RSS_LOGS_DIR', $dataDir . '/logs'),
        'lock_file' => Env::get('RSS_LOCK_FILE', $dataDir . '/run.lock'),
    ],

    'prompts_dir' => __DIR__ . '/prompts',
];
