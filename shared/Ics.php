<?php

declare(strict_types=1);

namespace Shared;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Генератор календаря iCalendar (.ics) с одним событием и напоминанием.
 */
final class Ics
{
    /**
     * @param array<string, mixed> $event
     *   title, start, end, all_day, location, description, reminder_minutes, timezone
     */
    public static function build(array $event, ?DateTimeZone $defaultTz = null): string
    {
        $defaultTz = $defaultTz ?? new DateTimeZone('Europe/Moscow');
        $timezone = $defaultTz;
        if (!empty($event['timezone']) && is_string($event['timezone'])) {
            try {
                $timezone = new DateTimeZone($event['timezone']);
            } catch (\Throwable) {
                $timezone = $defaultTz;
            }
        }

        $title = trim((string)($event['title'] ?? ''));
        if ($title === '') {
            throw new \InvalidArgumentException('Не указано название встречи');
        }
        $startRaw = trim((string)($event['start'] ?? ''));
        if ($startRaw === '') {
            throw new \InvalidArgumentException('Не указаны дата и время начала');
        }

        $start = self::parseDate($startRaw, $timezone, 'start');
        $allDay = (bool)($event['all_day'] ?? $start['all_day']);

        if ($allDay) {
            $startDate = $start['date']->setTime(0, 0);
            $endRaw = trim((string)($event['end'] ?? ''));
            if ($endRaw === '') {
                $endDate = $startDate->modify('+1 day');
            } else {
                $endParsed = self::parseDate($endRaw, $timezone, 'end');
                $endDate = $endParsed['date']->setTime(0, 0);
                if ($endDate < $startDate) {
                    throw new \InvalidArgumentException('Дата окончания раньше даты начала');
                }
                if ($endDate->format('Y-m-d') === $startDate->format('Y-m-d')) {
                    // Для события «на один день» DTEND должен быть следующим днём.
                    $endDate = $startDate->modify('+1 day');
                }
            }
            $dtStart = 'DTSTART;VALUE=DATE:' . $startDate->format('Ymd');
            $dtEnd = 'DTEND;VALUE=DATE:' . $endDate->format('Ymd');
        } else {
            if ($start['all_day']) {
                throw new \InvalidArgumentException('Для встречи нужно указать время начала, а не только дату');
            }
            $startDt = $start['date'];
            $endRaw = trim((string)($event['end'] ?? ''));
            if ($endRaw === '') {
                $endDt = $startDt->modify('+1 hour');
            } else {
                $endParsed = self::parseDate($endRaw, $timezone, 'end');
                $endDt = $endParsed['date'];
                if ($endDt <= $startDt) {
                    throw new \InvalidArgumentException('Время окончания должно быть позже времени начала');
                }
            }
            $utc = new DateTimeZone('UTC');
            $dtStart = 'DTSTART:' . $startDt->setTimezone($utc)->format('Ymd\THis\Z');
            $dtEnd = 'DTEND:' . $endDt->setTimezone($utc)->format('Ymd\THis\Z');
        }

        $reminder = (int)($event['reminder_minutes'] ?? 15);
        $reminder = max(0, min(10080, $reminder));

        $uid = bin2hex(random_bytes(12)) . '@agent-templates.local';
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Agent Templates//Calendar 1.0//RU',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            $dtStart,
            $dtEnd,
            'SUMMARY:' . self::escape($title),
        ];
        $location = trim((string)($event['location'] ?? ''));
        if ($location !== '') {
            $lines[] = 'LOCATION:' . self::escape($location);
        }
        $description = trim((string)($event['description'] ?? ''));
        if ($description !== '') {
            $lines[] = 'DESCRIPTION:' . self::escape($description);
        }
        $lines[] = 'STATUS:CONFIRMED';
        if ($reminder > 0) {
            array_push(
                $lines,
                'BEGIN:VALARM',
                'ACTION:DISPLAY',
                'DESCRIPTION:' . self::escape('Напоминание: ' . $title),
                'TRIGGER:-PT' . $reminder . 'M',
                'END:VALARM'
            );
        }
        array_push($lines, 'END:VEVENT', 'END:VCALENDAR');

        $out = '';
        foreach ($lines as $line) {
            $out .= self::foldLine($line) . "\r\n";
        }
        return $out;
    }

    /**
     * @return array{all_day: bool, date: DateTimeImmutable}
     */
    public static function parseDate(string $value, DateTimeZone $timezone, string $field = 'date'): array
    {
        $value = trim($value);
        if ($value === '') {
            throw new \InvalidArgumentException('Пустая дата');
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                throw new \InvalidArgumentException('Некорректная дата: ' . $value);
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
            if ($date === false) {
                throw new \InvalidArgumentException('Некорректная дата: ' . $value);
            }
            return ['all_day' => true, 'date' => $date];
        }

        // Поддержать привычный русский формат: 20.12.2026 15:00 / 20.12.2026
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})(?:[ T](\d{1,2}):(\d{2}))?$/', $value, $m)) {
            $value = $m[3] . '-' . $m[2] . '-' . $m[1];
            if (isset($m[4]) && $m[4] !== '') {
                $value .= ' ' . str_pad($m[4], 2, '0', STR_PAD_LEFT) . ':' . $m[5];
            }
        }

        try {
            $date = new DateTimeImmutable($value, $timezone);
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Не удалось разобрать дату/время: ' . $value);
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return ['all_day' => true, 'date' => $date->setTime(0, 0)];
        }
        return ['all_day' => false, 'date' => $date];
    }

    private static function escape(string $value): string
    {
        // Сначала экранируем обратные слэши и разделители, затем переводим переносы в \n.
        $value = str_replace(['\\', ';', ','], ['\\\\', '\;', '\,'], $value);
        return str_replace(["\r\n", "\r", "\n"], '\n', $value);
    }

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
            $limit = 74;
        }
        if ($line !== '') {
            $parts[] = $line;
        }
        $first = array_shift($parts);
        return $first . "\r\n " . implode("\r\n ", $parts);
    }
}
