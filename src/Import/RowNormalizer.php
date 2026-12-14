<?php

declare(strict_types=1);

namespace App\Import;

use DateTimeImmutable;
use DateTimeZone;
use Normalizer;

final class RowNormalizer
{
    private const string LOCAL_ISO8601_PATTERN = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?$/';

    private readonly DateTimeZone $institutionTimezone;
    private readonly DateTimeZone $utcTimezone;

    public function __construct(string $institutionTimezone = 'Pacific/Auckland')
    {
        $this->institutionTimezone = new DateTimeZone($institutionTimezone);
        $this->utcTimezone = new DateTimeZone('UTC');
    }

    public function isValidUtf8(string $value): bool
    {
        return preg_match('//u', $value) === 1;
    }

    public function trimUnicode(string $value): string
    {
        $trimmed = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $value);

        return $trimmed ?? trim($value);
    }

    public function normalizeEmail(string $email): string
    {
        return strtolower($this->trimUnicode($email));
    }

    public function normalizeDisplayName(string $name): string
    {
        $normalized = Normalizer::normalize($name, Normalizer::FORM_C);
        $value = is_string($normalized) ? $normalized : $name;
        $trimmed = $this->trimUnicode($value);
        $collapsed = preg_replace('/[\p{Z}\s]+/u', ' ', $trimmed);

        return $collapsed ?? $trimmed;
    }

    public function normalizeCourseCode(string $courseCode): string
    {
        $trimmed = $this->trimUnicode($courseCode);
        $collapsed = preg_replace('/[\p{Z}\s]+/u', ' ', $trimmed) ?? $trimmed;

        return strtoupper($collapsed);
    }

    public function normalizeToken(string $value): string
    {
        return strtolower($this->trimUnicode($value));
    }

    public function parseLocalTimestampToUtc(string $rawValue): ?DateTimeImmutable
    {
        $trimmed = $this->trimUnicode($rawValue);

        if (preg_match(self::LOCAL_ISO8601_PATTERN, $trimmed, $matches) !== 1) {
            return null;
        }

        $dateTimePart = $matches[1];
        $fractionPart = $matches[2] ?? null;

        if ($fractionPart !== null) {
            $paddedFraction = str_pad($fractionPart, 6, '0', STR_PAD_RIGHT);
            $local = DateTimeImmutable::createFromFormat(
                '!Y-m-d\TH:i:s.u',
                $dateTimePart . '.' . $paddedFraction,
                $this->institutionTimezone,
            );
        } else {
            $local = DateTimeImmutable::createFromFormat(
                '!Y-m-d\TH:i:s',
                $dateTimePart,
                $this->institutionTimezone,
            );
        }

        $errors = DateTimeImmutable::getLastErrors();
        if ($local === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        // Round-trip check rejects non-existent DST spring-forward local times (e.g. Auckland 02:00-02:59).
        if ($local->format('Y-m-d\TH:i:s') !== $dateTimePart) {
            return null;
        }

        return $local->setTimezone($this->utcTimezone);
    }

    public function formatUtc(DateTimeImmutable $utcDateTime): string
    {
        $utc = $utcDateTime->setTimezone($this->utcTimezone);
        $microseconds = $utc->format('u');

        if ($microseconds === '000000') {
            return $utc->format('Y-m-d\TH:i:s\Z');
        }

        return $utc->format('Y-m-d\TH:i:s') . '.' . rtrim($microseconds, '0') . 'Z';
    }
}
