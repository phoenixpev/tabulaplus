<?php

declare(strict_types=1);

namespace Tabula\Feeds\Formatters;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Throwable;

/**
 * RFC 5545 iCalendar (text/calendar) formatter with CRLF endings, 75-octet UTF-8-safe folding,
 * TEXT escaping, UTC timestamps, exclusive all-day DTEND, and deterministic UIDs.
 */
final class IcsFeedFormatter
{
    public const MIME_TYPE = 'text/calendar; charset=UTF-8';

    private const ALLOWED_STATUSES = ['TENTATIVE', 'CONFIRMED', 'CANCELLED'];

    /**
     * @param  iterable<array{
     *     uid?: string|null,
     *     start?: DateTimeInterface|string|int|null,
     *     end?: DateTimeInterface|string|int|null,
     *     summary?: string|null,
     *     description?: string|null,
     *     location?: string|null,
     *     all_day?: bool,
     *     updated_at?: DateTimeInterface|string|int|null,
     *     status?: string|null,
     *     url?: string|null,
     * }>  $events
     */
    public function format(
        iterable $events,
        string $calendarName,
        string $uidNamespace = 'tabulaplus',
        ?DateTimeInterface $dtStamp = null,
        int $maxRows = 1000,
    ): string {
        $stampUtc = $dtStamp !== null
            ? CarbonImmutable::instance($dtStamp)->utc()
            : CarbonImmutable::now('UTC');
        $dtStampFormatted = $stampUtc->format('Ymd\THis\Z');
        $safeNamespace = $this->sanitizeUidToken($uidNamespace);
        if ($safeNamespace === '') {
            $safeNamespace = 'tabulaplus';
        }

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//TabulaPlus//Live Data Feed//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            self::foldLine('X-WR-CALNAME:'.self::escapeText($calendarName)),
        ];

        $limit = max(0, $maxRows);
        $emitted = 0;

        foreach ($events as $event) {
            if ($emitted >= $limit) {
                break;
            }

            $eventLines = $this->buildEventLines($event, $safeNamespace, $dtStampFormatted);
            if ($eventLines === null) {
                continue;
            }

            foreach ($eventLines as $line) {
                $lines[] = $line;
            }

            $emitted++;
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * Escape RFC 5545 TEXT property values (\, ;, ,, and newlines).
     */
    public static function escapeText(string $value): string
    {
        $clean = self::sanitizeUtf8($value);
        $clean = str_replace(["\r\n", "\r"], "\n", $clean);
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $clean) ?? '';

        return strtr($clean, [
            '\\' => '\\\\',
            ';' => '\\;',
            ',' => '\\,',
            "\n" => '\\n',
        ]);
    }

    /**
     * Fold a single RFC 5545 content line at $maxOctets bytes without splitting multi-byte UTF-8 characters.
     */
    public static function foldLine(string $line, int $maxOctets = 75): string
    {
        $limit = max(16, $maxOctets);
        $clean = self::sanitizeUtf8(str_replace(["\r\n", "\r", "\n"], ' ', $line));

        if (strlen($clean) <= $limit) {
            return $clean;
        }

        $chars = preg_split('//u', $clean, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($chars)) {
            return substr($clean, 0, $limit);
        }

        $segments = [];
        $current = '';
        $currentLimit = $limit;

        foreach ($chars as $char) {
            $charBytes = strlen($char);

            if ($current !== '' && (strlen($current) + $charBytes) > $currentLimit) {
                $segments[] = $current;
                $current = $char;
                // Continuation lines are prefixed with a single space octet (RFC 5545 §3.1).
                $currentLimit = $limit - 1;
            } else {
                $current .= $char;
            }
        }

        if ($current !== '') {
            $segments[] = $current;
        }

        return implode("\r\n ", $segments);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return list<string>|null
     */
    private function buildEventLines(array $event, string $safeNamespace, string $dtStampFormatted): ?array
    {
        $rawStart = $event['start'] ?? null;
        $rawEnd = $event['end'] ?? null;
        $explicitAllDay = (bool) ($event['all_day'] ?? false);

        $isDateOnlyStart = is_string($rawStart) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($rawStart)) === 1;
        $isDateOnlyEnd = $rawEnd === null
            || (is_string($rawEnd) && (trim($rawEnd) === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($rawEnd)) === 1));
        $allDay = $explicitAllDay || ($isDateOnlyStart && $isDateOnlyEnd);

        $start = $this->parseDateTime($rawStart, $allDay);
        if ($start === null) {
            return null;
        }

        $end = $this->parseDateTime($rawEnd, $allDay);
        $summary = is_scalar($event['summary'] ?? null) ? (string) $event['summary'] : '';

        if ($allDay) {
            $startDay = $start->startOfDay();
            $endDay = $end !== null ? $end->startOfDay() : $startDay;

            if ($endDay->lt($startDay)) {
                $endDay = $startDay;
            }

            // RFC 5545 §3.6.1: DATE-valued DTEND is non-inclusive, so always add +1 day.
            $exclusiveEndDay = $endDay->addDay();
            $dtStartLine = 'DTSTART;VALUE=DATE:'.$startDay->format('Ymd');
            $dtEndLine = 'DTEND;VALUE=DATE:'.$exclusiveEndDay->format('Ymd');
            $uidDateKey = $startDay->format('Ymd');
        } else {
            $startUtc = $start->utc();
            $endUtc = $end !== null ? $end->utc() : $startUtc->addHour();

            if ($endUtc->lt($startUtc)) {
                $endUtc = $startUtc->addHour();
            }

            $dtStartLine = 'DTSTART:'.$startUtc->format('Ymd\THis\Z');
            $dtEndLine = 'DTEND:'.$endUtc->format('Ymd\THis\Z');
            $uidDateKey = $startUtc->format('Ymd\THis\Z');
        }

        $uid = $this->resolveUid($event['uid'] ?? null, $safeNamespace, $uidDateKey, $summary);

        $lines = [
            'BEGIN:VEVENT',
            self::foldLine("UID:{$uid}"),
            "DTSTAMP:{$dtStampFormatted}",
            $dtStartLine,
            $dtEndLine,
            self::foldLine('SUMMARY:'.self::escapeText($summary)),
        ];

        $description = $event['description'] ?? null;
        if (is_string($description) && $description !== '') {
            $lines[] = self::foldLine('DESCRIPTION:'.self::escapeText($description));
        }

        $location = $event['location'] ?? null;
        if (is_string($location) && $location !== '') {
            $lines[] = self::foldLine('LOCATION:'.self::escapeText($location));
        }

        $updatedAt = $this->parseDateTime($event['updated_at'] ?? null, false);
        if ($updatedAt !== null) {
            $lines[] = 'LAST-MODIFIED:'.$updatedAt->utc()->format('Ymd\THis\Z');
        }

        $status = $event['status'] ?? null;
        if (is_string($status)) {
            $upper = strtoupper(trim($status));
            if (in_array($upper, self::ALLOWED_STATUSES, true)) {
                $lines[] = "STATUS:{$upper}";
            }
        }

        $url = $event['url'] ?? null;
        if (is_string($url)) {
            $trimmedUrl = trim($url);
            if ($trimmedUrl !== ''
                && preg_match('/[\x00-\x1F\x7F]/', $trimmedUrl) !== 1
                && (stripos($trimmedUrl, 'https://') === 0 || stripos($trimmedUrl, 'http://') === 0)) {
                $lines[] = self::foldLine("URL:{$trimmedUrl}");
            }
        }

        $lines[] = 'END:VEVENT';

        return $lines;
    }

    private function parseDateTime(mixed $value, bool $dateOnly): ?CarbonImmutable
    {
        if ($value === null || $value === '' || is_bool($value)) {
            return null;
        }

        try {
            if ($value instanceof DateTimeInterface) {
                return CarbonImmutable::instance($value);
            }

            if (is_int($value)) {
                return CarbonImmutable::createFromTimestampUTC($value);
            }

            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed === '') {
                    return null;
                }

                if ($dateOnly && preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
                    return CarbonImmutable::createFromFormat('Y-m-d', $trimmed, 'UTC')->startOfDay();
                }

                return CarbonImmutable::parse($trimmed, 'UTC');
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function resolveUid(mixed $rawUid, string $safeNamespace, string $dateKey, string $summary): string
    {
        if (is_scalar($rawUid)) {
            $cleaned = $this->sanitizeUidToken((string) $rawUid);
            if ($cleaned !== '') {
                return str_contains($cleaned, '@') ? $cleaned : "{$cleaned}@{$safeNamespace}";
            }
        }

        $hash = substr(hash('sha256', "{$safeNamespace}|{$dateKey}|{$summary}"), 0, 32);

        return "{$hash}@{$safeNamespace}";
    }

    private function sanitizeUidToken(string $value): string
    {
        $clean = preg_replace('/[\x00-\x20\x7F;,:\\\\]/', '-', trim($value)) ?? '';

        return trim($clean, '-');
    }

    private static function sanitizeUtf8(string $value): string
    {
        if (function_exists('mb_check_encoding') && mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
            if (is_string($converted)) {
                return $converted;
            }
        }

        return $value;
    }
}
