<?php

declare(strict_types=1);

namespace App\Import;

final class RowValidator
{
    private const array VALID_ROLES = ['student', 'teacher', 'assistant'];
    private const array VALID_STATUSES = ['active', 'suspended'];

    public function __construct(
        private readonly RowNormalizer $normalizer,
    ) {
    }

    public function validate(ParsedRow $row): ValidatedRow
    {
        if ($row->malformedError !== null) {
            return $this->skip($row, Reason::MissingField, $row->malformedError);
        }

        foreach ($row->fields as $column => $value) {
            if (!$this->normalizer->isValidUtf8($value)) {
                return $this->skip(
                    $row,
                    Reason::MissingField,
                    sprintf('Column "%s" contains invalid UTF-8 bytes.', $column),
                );
            }
        }

        foreach (CsvRowParser::REQUIRED_COLUMNS as $requiredColumn) {
            $raw = $row->fields[$requiredColumn] ?? '';
            if ($this->normalizer->trimUnicode($raw) === '') {
                return $this->skip(
                    $row,
                    Reason::MissingField,
                    sprintf('Required field "%s" is empty.', $requiredColumn),
                );
            }
        }

        $role = $this->normalizer->normalizeToken($row->fields['role']);
        if (!in_array($role, self::VALID_ROLES, true)) {
            return $this->skip(
                $row,
                Reason::MissingField,
                sprintf('Invalid role "%s"; expected student, teacher, or assistant.', $row->fields['role']),
            );
        }

        $status = $this->normalizer->normalizeToken($row->fields['status']);
        if (!in_array($status, self::VALID_STATUSES, true)) {
            return $this->skip(
                $row,
                Reason::MissingField,
                sprintf('Invalid status "%s"; expected active or suspended.', $row->fields['status']),
            );
        }

        $email = $this->normalizer->normalizeEmail($row->fields['email']);
        if (!$this->isValidEmail($email)) {
            return $this->skip(
                $row,
                Reason::InvalidEmail,
                sprintf('Invalid email address "%s".', $row->fields['email']),
            );
        }

        $startsAt = $this->normalizer->parseLocalTimestampToUtc($row->fields['starts_at']);
        if ($startsAt === null) {
            return $this->skip(
                $row,
                Reason::BadDate,
                sprintf('Invalid starts_at timestamp "%s".', $row->fields['starts_at']),
            );
        }

        $endsAt = $this->normalizer->parseLocalTimestampToUtc($row->fields['ends_at']);
        if ($endsAt === null) {
            return $this->skip(
                $row,
                Reason::BadDate,
                sprintf('Invalid ends_at timestamp "%s".', $row->fields['ends_at']),
            );
        }

        $sourceUpdatedAt = $this->normalizer->parseLocalTimestampToUtc($row->fields['source_updated_at']);
        if ($sourceUpdatedAt === null) {
            return $this->skip(
                $row,
                Reason::BadDate,
                sprintf('Invalid source_updated_at timestamp "%s".', $row->fields['source_updated_at']),
            );
        }

        if ($endsAt < $startsAt) {
            return $this->skip(
                $row,
                Reason::EndsBeforeStart,
                sprintf(
                    'ends_at (%s) is earlier than starts_at (%s).',
                    $row->fields['ends_at'],
                    $row->fields['starts_at'],
                ),
            );
        }

        $firstName = $this->normalizer->normalizeDisplayName($row->fields['first_name']);
        $lastName = $this->normalizer->normalizeDisplayName($row->fields['last_name']);
        $courseCode = $this->normalizer->normalizeCourseCode($row->fields['course_code']);

        return new ValidatedRow(
            lineNumber: $row->lineNumber,
            rawRow: $row->rawRow,
            emailNorm: $email,
            firstNameNorm: $firstName,
            lastNameNorm: $lastName,
            courseCodeNorm: $courseCode,
            roleNorm: $role,
            startsAtUtc: $this->normalizer->formatUtc($startsAt),
            endsAtUtc: $this->normalizer->formatUtc($endsAt),
            statusNorm: $status,
            sourceUpdatedAtUtc: $this->normalizer->formatUtc($sourceUpdatedAt),
            action: null,
            reason: null,
            detail: null,
        );
    }

    private function isValidEmail(string $email): bool
    {
        if ($email === '' || strlen($email) > 254 || substr_count($email, '@') !== 1) {
            return false;
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function skip(ParsedRow $row, Reason $reason, string $detail): ValidatedRow
    {
        return new ValidatedRow(
            lineNumber: $row->lineNumber,
            rawRow: $row->rawRow,
            emailNorm: null,
            firstNameNorm: null,
            lastNameNorm: null,
            courseCodeNorm: null,
            roleNorm: null,
            startsAtUtc: null,
            endsAtUtc: null,
            statusNorm: null,
            sourceUpdatedAtUtc: null,
            action: Action::Skip,
            reason: $reason,
            detail: $detail,
        );
    }
}
