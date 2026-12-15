<?php

declare(strict_types=1);

namespace TelegramAssistant;

use Shared\Json;
use Shared\LlmClient;
use Shared\Logger;
use Shared\Prompt;

/**
 * LLM-оркестратор с tool-calling. Хранит историю в SQLite, передаёт черновики
 * в системный промпт и исполняет выбранные моделью инструменты через Tools.
 */
final class Orchestrator
{
    private LlmClient $llm;
    private State $state;
    private Tools $tools;
    private Logger $logger;
    private array $config;

    public function __construct(LlmClient $llm, State $state, Tools $tools, Logger $logger, array $config)
    {
        $this->llm = $llm;
        $this->state = $state;
        $this->tools = $tools;
        $this->logger = $logger;
        $this->config = $config;
    }

    /**
     * @param string $userVisibleText что сохранить в истории как сообщение пользователя
     * @param string|null $orchestratorText что реально показать модели (для фото/голоса — с пометкой)
     */
    public function handleTurn(int $chatId, string $userVisibleText, ?string $orchestratorText = null): string
    {
        $orchestratorText = $orchestratorText ?? $userVisibleText;
        $this->state->addMessage($chatId, 'user', $userVisibleText);

        $limits = $this->config['limits'] ?? [];
        $historyLimit = max(2, (int)($limits['history_messages'] ?? 20));
        $maxRounds = max(1, min(10, (int)($limits['max_tool_rounds'] ?? 6)));
        $timezone = (string)($this->config['timezone'] ?? 'Europe/Moscow');

        $draft = $this->state->getDraft($chatId);
        $pending = 'нет';
        if ($draft !== null) {
            $pending = 'Тип: ' . $draft['kind'] . "\nИзвестные поля:\n" . Json::encode($draft['data']);
        }

        $promptFile = rtrim((string)($this->config['prompts_dir'] ?? (__DIR__ . '/../prompts')), '/') . '/orchestrator.md';
        $system = Prompt::render($promptFile, [
            'now' => date('d.m.Y H:i'),
            'timezone' => $timezone,
            'pending_draft' => $pending,
        ]);

        $messages = [['role' => 'system', 'content' => $system]];
        $history = $this->state->history($chatId, $historyLimit);
        // Последнее сообщение — текущее; заменяем его на orchestratorText (текст может отличаться для фото/голоса).
        $last = array_pop($history);
        foreach ($history as $item) {
            $messages[] = ['role' => $item['role'], 'content' => $item['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $orchestratorText];

        $final = '';
        $toolDefs = $this->tools->definitions();
        $llmOptions = [
            'tools' => $toolDefs,
            'temperature' => (float)($this->config['llm']['temperature'] ?? 0.2),
            'max_tokens' => (int)($this->config['llm']['max_tokens'] ?? 1500),
        ];

        for ($round = 0; $round < $maxRounds; $round++) {
            $response = $this->llm->chat($messages, $llmOptions);
            $content = trim($response['content']);
            $calls = $response['tool_calls'];

            if ($calls === []) {
                $final = $content !== '' ? $content : 'Готово.';
                break;
            }

            $assistantMessage = [
                'role' => 'assistant',
                'content' => $content !== '' ? $content : null,
                'tool_calls' => array_map(static function (array $call): array {
                    $raw = $call['raw_arguments'] !== '' ? $call['raw_arguments'] : Json::encode($call['arguments']);
                    if (!is_string($raw) || trim($raw) === '') {
                        $raw = '{}';
                    }
                    return [
                        'id' => $call['id'],
                        'type' => 'function',
                        'function' => ['name' => $call['name'], 'arguments' => $raw],
                    ];
                }, $calls),
            ];
            $messages[] = $assistantMessage;

            $forcedReply = null;
            foreach ($calls as $index => $call) {
                $result = $this->tools->execute($call['name'], $call['arguments'], $chatId);
                if (isset($result['_forced_reply'])) {
                    $forcedReply = (string)$result['_forced_reply'];
                    unset($result['_forced_reply']);
                    break;
                }
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'],
                    'content' => Json::encode($result),
                ];
            }
            if ($forcedReply !== null) {
                $final = $forcedReply;
                break;
            }

            if ($round === $maxRounds - 1) {
                $final = $content !== '' ? $content : 'Не удалось завершить действие. Попробуйте переформулировать запрос.';
            }
        }

        if ($final === '') {
            $final = 'Готово.';
        }
        $this->state->addMessage($chatId, 'assistant', $final);
        return $final;
    }
}
