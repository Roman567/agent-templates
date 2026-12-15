<?php

declare(strict_types=1);

namespace Shared;

/**
 * Минимальный HTTP-клиент на curl.
 *
 * Возвращает массив:
 *   ['status' => int, 'headers' => array<string,string>, 'body' => string, 'url' => string]
 * Транспортные ошибки и превышение лимита тела — RuntimeException.
 */
final class Http
{
    /**
     * @param array{
     *   headers?: array<string,string>|list<string>,
     *   json?: mixed,
     *   form?: array<string,mixed>,
     *   multipart?: array<string,mixed>,
     *   body?: string,
     *   timeout?: int,
     *   connect_timeout?: int,
     *   follow?: bool,
     *   max_redirects?: int,
     *   max_body?: int,
     *   resolve?: list<string>,
     *   user_agent?: string,
     *   verify_tls?: bool
     * } $options
     * @return array{status:int, headers:array<string,string>, body:string, url:string}
     */
    public static function request(string $method, string $url, array $options = []): array
    {
        $method = strtoupper($method);
        $ch = curl_init();
        if ($ch === false) {
            throw new \RuntimeException('Не удалось инициализировать curl');
        }

        $headerMap = [];
        foreach (($options['headers'] ?? []) as $name => $value) {
            if (is_int($name)) {
                $pos = strpos((string)$value, ':');
                if ($pos === false) {
                    continue;
                }
                $headerMap[trim(substr((string)$value, 0, $pos))] = trim(substr((string)$value, $pos + 1));
            } else {
                $headerMap[(string)$name] = trim((string)$value);
            }
        }

        $body = null;
        if (array_key_exists('json', $options)) {
            $encoded = json_encode($options['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                curl_close($ch);
                throw new \RuntimeException('Не удалось сериализовать JSON: ' . json_last_error_msg());
            }
            $body = $encoded;
            $headerMap['Content-Type'] = $headerMap['Content-Type'] ?? 'application/json';
        } elseif (isset($options['form'])) {
            $body = http_build_query($options['form'], '', '&', PHP_QUERY_RFC3986);
            $headerMap['Content-Type'] = $headerMap['Content-Type'] ?? 'application/x-www-form-urlencoded';
        } elseif (isset($options['multipart'])) {
            $body = $options['multipart'];
            unset($headerMap['Content-Type'], $headerMap['content-type']);
        } elseif (array_key_exists('body', $options)) {
            $body = (string)$options['body'];
        }

        $headerLines = [];
        foreach ($headerMap as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        // Отключаем Expect: 100-continue — некоторые shared-хостинги ждут его таймаутом.
        $headerLines[] = 'Expect:';

        $responseHeaders = [];
        $responseBody = '';
        $tooLarge = false;
        $maxBody = (int)($options['max_body'] ?? 20 * 1024 * 1024);

        $curlOptions = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_TIMEOUT => (int)($options['timeout'] ?? 30),
            CURLOPT_CONNECTTIMEOUT => (int)($options['connect_timeout'] ?? 10),
            CURLOPT_FOLLOWLOCATION => (bool)($options['follow'] ?? false),
            CURLOPT_MAXREDIRS => (int)($options['max_redirects'] ?? 3),
            CURLOPT_USERAGENT => (string)($options['user_agent'] ?? 'AgentTemplates/1.0 (+PHP)'),
            CURLOPT_SSL_VERIFYPEER => (bool)($options['verify_tls'] ?? true),
            CURLOPT_SSL_VERIFYHOST => ($options['verify_tls'] ?? true) ? 2 : 0,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $trimmed = trim($line);
                if ($trimmed === '') {
                    return $length;
                }
                if (preg_match('#^HTTP/\S+\s+\d{3}#', $trimmed)) {
                    // Новый блок заголовков (например, после 100 Continue).
                    $responseHeaders = [];
                    return $length;
                }
                $pos = strpos($trimmed, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($trimmed, 0, $pos)));
                    $value = trim(substr($trimmed, $pos + 1));
                    if ($name === 'set-cookie' && isset($responseHeaders[$name])) {
                        $responseHeaders[$name] .= "\n" . $value;
                    } else {
                        $responseHeaders[$name] = $value;
                    }
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$responseBody, &$tooLarge, $maxBody): int {
                if (strlen($responseBody) + strlen($chunk) > $maxBody) {
                    $tooLarge = true;
                    return 0; // прерывает загрузку
                }
                $responseBody .= $chunk;
                return strlen($chunk);
            },
        ];

        if (defined('CURLOPT_PROTOCOLS')) {
            $curlOptions[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS')) {
            $curlOptions[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (!empty($options['resolve']) && is_array($options['resolve'])) {
            $curlOptions[CURLOPT_RESOLVE] = $options['resolve'];
        }

        if ($body !== null) {
            $curlOptions[CURLOPT_POSTFIELDS] = $body;
        } elseif ($method === 'POST') {
            $curlOptions[CURLOPT_POSTFIELDS] = '';
        }

        curl_setopt_array($ch, $curlOptions);

        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        if ($tooLarge) {
            throw new \RuntimeException('Ответ превышает допустимый размер (' . $maxBody . ' байт)');
        }
        if ($ok === false) {
            throw new \RuntimeException('HTTP-запрос не удался: ' . ($error !== '' ? $error : 'код ' . $errno));
        }

        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => $responseBody,
            'url' => $effectiveUrl !== '' ? $effectiveUrl : $url,
        ];
    }

    /**
     * Проверить HTTP-статус и вернуть декодированный JSON.
     *
     * @return array<mixed>
     */
    public static function jsonResponse(array $response, string $context): array
    {
        $data = json_decode($response['body'], true);
        if (!is_array($data)) {
            $snippet = Text::truncate(trim(strip_tags($response['body'])), 300);
            throw new \RuntimeException(
                $context . ': некорректный JSON (HTTP ' . $response['status'] . ')' . ($snippet !== '' ? ': ' . $snippet : '')
            );
        }
        return $data;
    }
}
