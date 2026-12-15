<?php

declare(strict_types=1);

namespace Shared;

/**
 * Генератор vCard 3.0 (.vcf).
 */
final class Vcf
{
    /**
     * @param array<string, mixed> $contact
     *   first_name, last_name, org, title, phones|phone, emails|email,
     *   website, address, note, telegram
     */
    public static function build(array $contact): string
    {
        $first = self::clean($contact['first_name'] ?? '');
        $last = self::clean($contact['last_name'] ?? '');
        $org = self::clean($contact['org'] ?? '');
        $title = self::clean($contact['title'] ?? '');
        $website = self::clean($contact['website'] ?? '');
        $address = self::clean($contact['address'] ?? '');
        $note = self::clean($contact['note'] ?? '');
        $telegram = self::clean($contact['telegram'] ?? '');

        $phones = self::listOf($contact['phones'] ?? null);
        if (isset($contact['phone'])) {
            $phones = array_merge($phones, self::listOf($contact['phone']));
        }
        $emails = self::listOf($contact['emails'] ?? null);
        if (isset($contact['email'])) {
            $emails = array_merge($emails, self::listOf($contact['email']));
        }
        $phones = array_values(array_unique(array_filter($phones, static fn($v) => $v !== '')));
        $emails = array_values(array_unique(array_filter($emails, static fn($v) => $v !== '')));

        $personName = trim($first . ' ' . $last);
        $fn = $personName !== '' ? $personName : ($org !== '' ? $org : 'Контакт');

        $lines = [
            'BEGIN:VCARD',
            'VERSION:3.0',
            'N:' . self::escape($last) . ';' . self::escape($first) . ';;;',
            'FN:' . self::escape($fn),
        ];
        if ($org !== '') {
            $lines[] = 'ORG:' . self::escape($org);
        }
        if ($title !== '') {
            $lines[] = 'TITLE:' . self::escape($title);
        }
        foreach ($phones as $phone) {
            $lines[] = 'TEL;TYPE=CELL,VOICE:' . self::escape($phone);
        }
        foreach ($emails as $email) {
            $lines[] = 'EMAIL;TYPE=INTERNET:' . self::escape($email);
        }
        if ($website !== '') {
            if (!preg_match('#^https?://#i', $website)) {
                $website = 'https://' . $website;
            }
            $lines[] = 'URL:' . self::escape($website);
        }
        if ($address !== '') {
            $lines[] = 'ADR;TYPE=WORK:;;' . self::escape($address) . ';;;;';
        }
        if ($telegram !== '') {
            $lines[] = 'X-TELEGRAM:' . self::escape($telegram);
        }
        if ($note !== '') {
            $lines[] = 'NOTE:' . self::escape($note);
        }
        $lines[] = 'REV:' . gmdate('Ymd\THis\Z');
        $lines[] = 'END:VCARD';

        $out = '';
        foreach ($lines as $line) {
            $out .= self::foldLine($line) . "\r\n";
        }
        return $out;
    }

    public static function defaultFilename(array $contact): string
    {
        $name = trim((string)($contact['first_name'] ?? '') . ' ' . (string)($contact['last_name'] ?? ''));
        if ($name === '') {
            $name = (string)($contact['org'] ?? 'contact');
        }
        return Text::slug($name, 'contact', 40);
    }

    private static function clean(mixed $value): string
    {
        if (is_array($value)) {
            $value = implode(', ', array_map(static fn($v) => is_scalar($v) ? (string)$v : '', $value));
        }
        return trim(preg_replace('/\s+/u', ' ', (string)$value) ?? '');
    }

    /** @return list<string> */
    private static function listOf(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $out[] = self::clean((string)$item);
                }
            }
            return $out;
        }
        return [self::clean((string)$value)];
    }

    private static function escape(string $value): string
    {
        $value = str_replace(['\\', "\r\n", "\r", "\n"], ['\\\\', '\n', '\n', '\n'], $value);
        return str_replace([';', ','], ['\;', '\,'], $value);
    }

    /** Свёртка строк по 75 октетов (RFC 2426), без разрыва UTF-8. */
    private static function foldLine(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $parts = [];
        $limit = 75;
        while (strlen($line) > $limit) {
            $piece = mb_strcut($line, 0, $limit, 'UTF-8');
            if ($piece === '') {
                $piece = substr($line, 0, $limit);
            }
            $parts[] = $piece;
            $line = substr($line, strlen($piece));
            $limit = 74; // continuation: ведущий пробел + 74 байта = 75
        }
        if ($line !== '') {
            $parts[] = $line;
        }
        $first = array_shift($parts);
        return $first . "\r\n " . implode("\r\n ", $parts);
    }
}
