<?php

declare(strict_types=1);

namespace Shared;

/**
 * Клиент LLM с двумя провайдерами:
 *  - openai    — любой OpenAI-совместимый /chat/completions (OpenAI, RouterAI, OpenRouter, DeepSeek, Groq, локальный шлюз);
 *  - anthropic — Messages API (Claude).
 *
 * Поддерживает текст, vision (data-URL изображения) и tool-calling.
 * Сообщения передаются в OpenAI-формате; для Anthropic клиент конвертирует их сам.
 */
final class LlmClient
{
    private string $provider;
    private string $apiKey;
    private string $baseUrl;
    private string $model;
    private ?string $visionModel;
    private float $temperature;
    private int $maxTokens;
    private int $timeout;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config)
    {
        $provider = strtolower(trim((string)($config['provider'] ?? 'openai')));
        if (!in_array($provider, ['openai', 'anthropic'], true)) {
            throw new \InvalidArgumentException('LLM_PROVIDER должен быть openai или anthropic');
        }
        $this->provider = $provider;
        $this->apiKey = trim((string)($config['api_key'] ?? ''));
        $defaultBase = $provider === 'anthropic' ? 'https://api.anthropic.com/v1' : 'https://api.openai.com/v1';
        $base = trim((string)($config['base_url'] ?? ''));
        $this->baseUrl = rtrim($base !== '' ? $base : $defaultBase, '/');
        $this->model = trim((string)($config['model'] ?? ''));
        $vision = trim((string)($config['vision_model'] ?? ''));
        $this->visionModel = $vision !== '' ? $vision : null;
        $this->temperature = (float)($config['temperature'] ?? 0.3);
        $this->maxTokens = max(1, (int)($config['max_tokens'] ?? 2000));
        $this->timeout = max(5, (int)($config['timeout'] ?? 90));
    }

    public function provider(): string
    {
        return $this->provider;
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed> $options model, temperature, max_tokens, tools, tool_choice, timeout
     * @return array{content:string, tool_calls:list<array{id:string,name:string,arguments:array<string,mixed>,raw_arguments:string}>, finish_reason:?string, usage:array<string,mixed>, provider:string, model:string}
     */
    public function chat(array $messages, array $options = []): array
    {
        if ($this->apiKey === '') {
            throw new LlmException('Не задан LLM_API_KEY');
        }
        $model = trim((string)($options['model'] ?? ''));
        if ($model === '') {
            $model = $this->model;
        }
        if ($model === '') {
            throw new LlmException('Не задана модель LLM (LLM_MODEL)');
        }
        if ($this->provider === 'anthropic') {
            return $this->chatAnthropic($messages, $options, $model);
        }
        return $this->chatOpenAi($messages, $options, $model);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed> $options
     */
    public function chatText(array $messages, array $options = []): string
    {
        $response = $this->chat($messages, $options);
        return $response['content'];
    }

    /**
     * Отправить изображение vision-модели и вернуть текст ответа.
     *
     * @param array<string, mixed> $options
     */
    public function vision(string $prompt, string $imageBytes, string $mime, array $options = []): string
    {
        if ($this->visionModel !== null && !isset($options['model'])) {
            $options['model'] = $this->visionModel;
        }
        $dataUrl = 'data:' . $mime . ';base64,' . base64_encode($imageBytes);
        $messages = [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => $prompt],
                ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]],
            ],
        ]];
        return $this->chatText($messages, $options);
    }

    // ------------------------------------------------------------------ OpenAI

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed> $options
     * @return array{content:string, tool_calls:list<array{id:string,name:string,arguments:array<string,mixed>,raw_arguments:string}>, finish_reason:?string, usage:array<string,mixed>, provider:string, model:string}
     */
    private function chatOpenAi(array $messages, array $options, string $model): array
    {
        $normalized = [];
        foreach ($messages as $message) {
            $role = (string)($message['role'] ?? 'user');
            $item = ['role' => $role, 'content' => $message['content'] ?? ''];
            if ($role === 'assistant' && !empty($message['tool_calls']) && is_array($message['tool_calls'])) {
                $calls = [];
                foreach ($message['tool_calls'] as $call) {
                    if (isset($call['function'])) {
                        $fn = $call['function'];
                        $args = $fn['arguments'] ?? '{}';
                        if (is_array($args)) {
                            $args = Json::encode($args);
                        }
                        $calls[] = [
                            'id' => (string)($call['id'] ?? ('call_' . bin2hex(random_bytes(4)))),
                            'type' => 'function',
                            'function' => [
                                'name' => (string)($fn['name'] ?? ''),
                                'arguments' => (string)$args,
                            ],
                        ];
                    } else {
                        $raw = $call['raw_arguments'] ?? Json::encode($call['arguments'] ?? []);
                        $calls[] = [
                            'id' => (string)($call['id'] ?? ('call_' . bin2hex(random_bytes(4)))),
                            'type' => 'function',
                            'function' => [
                                'name' => (string)($call['name'] ?? ''),
                                'arguments' => (string)$raw,
                            ],
                        ];
                    }
                }
                $item['tool_calls'] = $calls;
                if ($item['content'] === '') {
                    $item['content'] = null;
                }
            } elseif ($role === 'tool') {
                $item['tool_call_id'] = (string)($message['tool_call_id'] ?? '');
                if (is_array($item['content'])) {
                    $item['content'] = Json::encode($item['content']);
                }
            }
            $normalized[] = $item;
        }

        $body = [
            'model' => $model,
            'messages' => $normalized,
            'temperature' => (float)($options['temperature'] ?? $this->temperature),
            'max_tokens' => max(1, (int)($options['max_tokens'] ?? $this->maxTokens)),
        ];
        if (!empty($options['tools']) && is_array($options['tools'])) {
            $body['tools'] = array_values($options['tools']);
            $body['tool_choice'] = $options['tool_choice'] ?? 'auto';
        }

        $raw = $this->postJson($this->baseUrl . '/chat/completions', $body, [
            'Authorization: Bearer ' . $this->apiKey,
        ], (int)($options['timeout'] ?? $this->timeout));

        if (!isset($raw['choices'][0]['message']) || !is_array($raw['choices'][0]['message'])) {
            throw new LlmException('LLM API вернул ответ без choices[0].message');
        }
        $message = $raw['choices'][0]['message'];
        $content = $this->stringifyContent($message['content'] ?? '');
        $toolCalls = [];
        foreach (($message['tool_calls'] ?? []) as $call) {
            if (!is_array($call)) {
                continue;
            }
            $fn = is_array($call['function'] ?? null) ? $call['function'] : [];
            $name = (string)($fn['name'] ?? '');
            $rawArgs = $fn['arguments'] ?? '{}';
            $rawString = is_string($rawArgs) ? $rawArgs : Json::encode($rawArgs);
            $arguments = [];
            try {
                $decoded = is_array($rawArgs) ? $rawArgs : Json::decode($rawString);
                if (is_array($decoded)) {
                    $arguments = $decoded;
                }
            } catch (JsonException) {
                $arguments = [];
            }
            $toolCalls[] = [
                'id' => (string)($call['id'] ?? ('call_' . bin2hex(random_bytes(4)))),
                'name' => $name,
                'arguments' => $arguments,
                'raw_arguments' => $rawString,
            ];
        }

        return [
            'content' => $content,
            'tool_calls' => $toolCalls,
            'finish_reason' => isset($raw['choices'][0]['finish_reason']) ? (string)$raw['choices'][0]['finish_reason'] : null,
            'usage' => is_array($raw['usage'] ?? null) ? $raw['usage'] : [],
            'provider' => 'openai',
            'model' => $model,
        ];
    }

    // --------------------------------------------------------------- Anthropic

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed> $options
     * @return array{content:string, tool_calls:list<array{id:string,name:string,arguments:array<string,mixed>,raw_arguments:string}>, finish_reason:?string, usage:array<string,mixed>, provider:string, model:string}
     */
    private function chatAnthropic(array $messages, array $options, string $model): array
    {
        [$system, $anthropicMessages] = $this->toAnthropicMessages($messages);

        $body = [
            'model' => $model,
            'max_tokens' => max(1, (int)($options['max_tokens'] ?? $this->maxTokens)),
            'temperature' => (float)($options['temperature'] ?? $this->temperature),
            'messages' => $anthropicMessages,
        ];
        if ($system !== '') {
            $body['system'] = $system;
        }
        if (!empty($options['tools']) && is_array($options['tools'])) {
            $tools = [];
            foreach ($options['tools'] as $tool) {
                if (!is_array($tool)) {
                    continue;
                }
                if (isset($tool['type'], $tool['function']) && is_array($tool['function'])) {
                    $fn = $tool['function'];
                    $tools[] = [
                        'name' => (string)($fn['name'] ?? ''),
                        'description' => (string)($fn['description'] ?? ''),
                        'input_schema' => is_array($fn['parameters'] ?? null) ? $fn['parameters'] : ['type' => 'object', 'properties' => new \stdClass()],
                    ];
                } elseif (isset($tool['name'])) {
                    $tools[] = $tool;
                }
            }
            if ($tools !== []) {
                $body['tools'] = $tools;
                $body['tool_choice'] = ['type' => 'auto'];
            }
        }

        $raw = $this->postJson($this->baseUrl . '/messages', $body, [
            'x-api-key: ' . $this->apiKey,
            'anthropic-version: 2023-06-01',
        ], (int)($options['timeout'] ?? $this->timeout));

        if (!isset($raw['content']) || !is_array($raw['content'])) {
            throw new LlmException('Anthropic API вернул ответ без content');
        }
        $texts = [];
        $toolCalls = [];
        foreach ($raw['content'] as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = (string)($block['type'] ?? '');
            if ($type === 'text') {
                $texts[] = (string)($block['text'] ?? '');
            } elseif ($type === 'tool_use') {
                $input = $block['input'] ?? [];
                $arguments = is_array($input) ? $input : [];
                $toolCalls[] = [
                    'id' => (string)($block['id'] ?? ('toolu_' . bin2hex(random_bytes(4)))),
                    'name' => (string)($block['name'] ?? ''),
                    'arguments' => $arguments,
                    'raw_arguments' => Json::encode($arguments),
                ];
            }
        }
        $usage = [];
        if (is_array($raw['usage'] ?? null)) {
            $usage = [
                'prompt_tokens' => $raw['usage']['input_tokens'] ?? null,
                'completion_tokens' => $raw['usage']['output_tokens'] ?? null,
            ];
        }
        $stop = isset($raw['stop_reason']) ? (string)$raw['stop_reason'] : null;

        return [
            'content' => trim(implode("\n", $texts)),
            'tool_calls' => $toolCalls,
            'finish_reason' => $stop === 'tool_use' ? 'tool_calls' : $stop,
            'usage' => $usage,
            'provider' => 'anthropic',
            'model' => $model,
        ];
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return array{0:string, 1:list<array<string, mixed>>}
     */
    private function toAnthropicMessages(array $messages): array
    {
        $systemParts = [];
        $out = [];

        foreach ($messages as $message) {
            $role = (string)($message['role'] ?? 'user');
            $content = $message['content'] ?? '';

            if ($role === 'system') {
                $text = $this->stringifyContent($content);
                if ($text !== '') {
                    $systemParts[] = $text;
                }
                continue;
            }

            if ($role === 'tool') {
                $text = is_string($content) ? $content : Json::encode($content);
                $block = [
                    'type' => 'tool_result',
                    'tool_use_id' => (string)($message['tool_call_id'] ?? ''),
                    'content' => $text,
                ];
                $lastIndex = count($out) - 1;
                if ($lastIndex >= 0 && $out[$lastIndex]['role'] === 'user' && is_array($out[$lastIndex]['content'])) {
                    $blocks = $out[$lastIndex]['content'];
                    $firstType = $blocks[0]['type'] ?? null;
                    if ($firstType === 'tool_result') {
                        $blocks[] = $block;
                        $out[$lastIndex]['content'] = $blocks;
                        continue;
                    }
                }
                $out[] = ['role' => 'user', 'content' => [$block]];
                continue;
            }

            if ($role === 'assistant') {
                $blocks = [];
                if (is_array($content)) {
                    foreach ($content as $part) {
                        if (is_array($part) && ($part['type'] ?? '') === 'text') {
                            $blocks[] = ['type' => 'text', 'text' => (string)($part['text'] ?? '')];
                        }
                    }
                } else {
                    $text = (string)$content;
                    if ($text !== '') {
                        $blocks[] = ['type' => 'text', 'text' => $text];
                    }
                }
                foreach (($message['tool_calls'] ?? []) as $call) {
                    if (!is_array($call)) {
                        continue;
                    }
                    if (isset($call['function']) && is_array($call['function'])) {
                        $name = (string)($call['function']['name'] ?? '');
                        $rawArgs = $call['function']['arguments'] ?? '{}';
                        $id = (string)($call['id'] ?? ('toolu_' . bin2hex(random_bytes(4))));
                    } else {
                        $name = (string)($call['name'] ?? '');
                        $rawArgs = $call['arguments'] ?? [];
                        $id = (string)($call['id'] ?? ('toolu_' . bin2hex(random_bytes(4))));
                    }
                    $arguments = [];
                    if (is_array($rawArgs)) {
                        $arguments = $rawArgs;
                    } else {
                        try {
                            $decoded = Json::decode((string)$rawArgs);
                            if (is_array($decoded)) {
                                $arguments = $decoded;
                            }
                        } catch (JsonException) {
                            $arguments = [];
                        }
                    }
                    $blocks[] = [
                        'type' => 'tool_use',
                        'id' => $id,
                        'name' => $name,
                        // Пустой object вместо [] — требование Anthropic к input.
                        'input' => $arguments === [] ? new \stdClass() : $arguments,
                    ];
                }
                if ($blocks === []) {
                    continue;
                }
                $out[] = ['role' => 'assistant', 'content' => $blocks];
                continue;
            }

            // user
            if (is_array($content)) {
                $blocks = [];
                foreach ($content as $part) {
                    if (!is_array($part)) {
                        continue;
                    }
                    $type = (string)($part['type'] ?? '');
                    if ($type === 'text') {
                        $blocks[] = ['type' => 'text', 'text' => (string)($part['text'] ?? '')];
                    } elseif ($type === 'image_url') {
                        $url = is_array($part['image_url'] ?? null) ? (string)($part['image_url']['url'] ?? '') : (string)($part['image_url'] ?? '');
                        if (preg_match('#^data:(image/[a-zA-Z0-9.+-]+);base64,(.+)$#s', $url, $m)) {
                            $blocks[] = [
                                'type' => 'image',
                                'source' => [
                                    'type' => 'base64',
                                    'media_type' => $m[1],
                                    'data' => $m[2],
                                ],
                            ];
                        } else {
                            $blocks[] = ['type' => 'text', 'text' => '[изображение по ссылке недоступно: передавайте data-URL]'];
                        }
                    } elseif (isset($part['type']) && in_array($type, ['image', 'tool_result'], true)) {
                        $blocks[] = $part;
                    }
                }
                $out[] = ['role' => 'user', 'content' => $blocks];
            } else {
                $out[] = ['role' => 'user', 'content' => (string)$content];
            }
        }

        return [implode("\n\n", $systemParts), $out];
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    private function postJson(string $url, array $body, array $headers, int $timeout): array
    {
        try {
            $response = Http::request('POST', $url, [
                'headers' => $headers,
                'json' => $body,
                'timeout' => $timeout,
                'connect_timeout' => 10,
                'max_body' => 10 * 1024 * 1024,
                'user_agent' => 'AgentTemplates/1.0',
            ]);
        } catch (\RuntimeException $e) {
            throw new LlmException('LLM API недоступен: ' . $e->getMessage(), 0, $e);
        }

        $data = json_decode($response['body'], true);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = '';
            if (is_array($data)) {
                $detail = (string)($data['error']['message'] ?? $data['message'] ?? $data['error'] ?? '');
            }
            if ($detail === '') {
                $detail = Text::truncate(trim(strip_tags($response['body'])), 300);
            }
            throw new LlmException('LLM API HTTP ' . $response['status'] . ($detail !== '' ? ': ' . $detail : ''));
        }
        if (!is_array($data)) {
            throw new LlmException('LLM API вернул некорректный JSON: ' . Text::truncate(trim(strip_tags($response['body'])), 200));
        }
        return $data;
    }

    private function stringifyContent(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_string($part)) {
                    $parts[] = $part;
                } elseif (is_array($part) && isset($part['text'])) {
                    $parts[] = (string)$part['text'];
                }
            }
            return implode("\n", $parts);
        }
        if ($content === null) {
            return '';
        }
        return (string)$content;
    }
}
