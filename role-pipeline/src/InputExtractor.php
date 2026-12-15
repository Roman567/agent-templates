<?php

declare(strict_types=1);

namespace RolePipeline;

use Shared\Text;
use ZipArchive;

/**
 * Извлечение текста из загруженных файлов без Composer.
 * Поддерживаются TXT/MD/CSV/JSON/HTML/XML/YAML и DOCX; PDF — если доступен pdftotext.
 */
final class InputExtractor
{
    /**
     * @return array{text:string, note:string}
     */
    public static function extract(string $tmpPath, string $originalName, int $maxChars = 80000): array
    {
        $name = Text::safeDisplayFilename($originalName);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $note = '';
        $text = '';

        if (in_array($ext, ['txt', 'md', 'markdown', 'csv', 'json', 'html', 'htm', 'xml', 'yaml', 'yml', 'log'], true)) {
            $raw = @file_get_contents($tmpPath);
            if ($raw === false) {
                return ['text' => '', 'note' => 'Не удалось прочитать файл ' . $name . '.'];
            }
            if (in_array($ext, ['html', 'htm', 'xml'], true)) {
                $text = Text::stripHtml($raw);
            } else {
                $text = Text::toUtf8($raw);
                $text = str_replace(["\r\n", "\r"], "\n", $text);
                $text = trim($text);
            }
        } elseif ($ext === 'docx') {
            $result = self::extractDocx($tmpPath);
            $text = $result['text'];
            $note = $result['note'];
        } elseif ($ext === 'pdf') {
            $text = self::extractPdf($tmpPath);
            if ($text === '') {
                $note = 'PDF не удалось разобрать автоматически (нужен текстовый слой и утилита pdftotext, либо приложите DOCX/TXT или вставьте текст в бриф).';
            }
        } else {
            $note = 'Формат «' . ($ext !== '' ? '.' . $ext : 'без расширения') . '» не поддерживается — файл не учтён. Поддерживаются TXT, MD, CSV, JSON, HTML, DOCX и (при наличии pdftotext) PDF.';
        }

        $text = trim($text);
        if ($text !== '' && mb_strlen($text, 'UTF-8') > $maxChars) {
            $text = Text::truncate($text, $maxChars);
            $note = trim($note . ' Текст файла ' . $name . ' обрезан до ' . $maxChars . ' символов.');
        }
        return ['text' => $text, 'note' => $note];
    }

    /** @return array{text:string, note:string} */
    private static function extractDocx(string $path): array
    {
        if (!class_exists(ZipArchive::class)) {
            return ['text' => '', 'note' => 'Расширение PHP zip не установлено — DOCX не удалось прочитать. Приложите TXT или вставьте текст в бриф.'];
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return ['text' => '', 'note' => 'Не удалось открыть DOCX как архив.'];
        }
        try {
            $stat = $zip->statName('word/document.xml');
            if ($stat === false) {
                return ['text' => '', 'note' => 'В DOCX не найден word/document.xml.'];
            }
            if ((int)($stat['size'] ?? 0) > 8 * 1024 * 1024) {
                return ['text' => '', 'note' => 'DOCX слишком большой для автоматического разбора.'];
            }
            $xml = $zip->getFromName('word/document.xml');
            if (!is_string($xml) || $xml === '') {
                return ['text' => '', 'note' => 'Не удалось извлечь текст из DOCX.'];
            }
            $xml = preg_replace('#</w:p>#', "\n", $xml) ?? $xml;
            $xml = preg_replace('#<w:tab\s*/>#', "\t", $xml) ?? $xml;
            $xml = preg_replace('#<w:(?:br|cr)\s*/>#', "\n", $xml) ?? $xml;
            $text = strip_tags($xml);
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = str_replace(["\r\n", "\r", "\xC2\xA0"], ["\n", "\n", ' '], $text);
            $text = preg_replace('/[ \t]+\n/u', "\n", $text) ?? $text;
            $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
            $text = trim($text);
            return ['text' => $text, 'note' => $text === '' ? 'DOCX не содержит извлекаемого текста.' : ''];
        } finally {
            $zip->close();
        }
    }

    private static function extractPdf(string $path): string
    {
        $binaries = ['/usr/bin/pdftotext', '/usr/local/bin/pdftotext', '/opt/homebrew/bin/pdftotext', '/bin/pdftotext'];
        $binary = null;
        foreach ($binaries as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                $binary = $candidate;
                break;
            }
        }
        if ($binary === null || !function_exists('proc_open')) {
            return '';
        }
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open([$binary, '-l', '30', '-layout', $path, '-'], $descriptors, $pipes);
        if (!is_resource($process)) {
            return '';
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1], 500000);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0 || !is_string($stdout)) {
            return '';
        }
        $text = Text::toUtf8($stdout);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        return trim($text);
    }
}
