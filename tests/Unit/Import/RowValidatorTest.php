<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\Action;
use App\Import\ParsedRow;
use App\Import\Reason;
use App\Import\RowNormalizer;
use App\Import\RowValidator;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private RowValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new RowValidator(new RowNormalizer());
    }

    public function testAcceptsAndNormalizesValidRow(): void
    {
        $result = $this->validator->validate($this->makeRow([
            'email' => ' USER1@EXAMPLE.COM ',
            'first_name' => '  Sofia ',
            'last_name' => "O'Brien",
            'course_code' => ' cs101 ',
            'role' => 'Student',
            'status' => 'ACTIVE',
        ]));

        self::assertTrue($result->isValid());
        self::assertSame('user1@example.com', $result->emailNorm);
        self::assertSame('Sofia', $result->firstNameNorm);
        self::assertSame("O'Brien", $result->lastNameNorm);
        self::assertSame('CS101', $result->courseCodeNorm);
        self::assertSame('student', $result->roleNorm);
        self::assertSame('active', $result->statusNorm);
        self::assertSame('2026-03-10T20:00:00Z', $result->startsAtUtc);
    }

    public function testRejectsDoubleAtEmailFromSampleFile(): void
    {
        $result = $this->validator->validate($this->makeRow([
            'email' => 'john@example.com@example.com',
        ]));

        self::assertSame(Action::Skip, $result->action);
        self::assertSame(Reason::InvalidEmail, $result->reason);
    }

    public function testRejectsEmptyRequiredFieldBeforeEmailCheck(): void
    {
        // Both last_name and email are invalid; missing_field must take precedence.
        $result = $this->validator->validate($this->makeRow([
            'email' => 'not-an-email',
            'last_name' => '   ',
        ]));

        self::assertSame(Action::Skip, $result->action);
        self::assertSame(Reason::MissingField, $result->reason);
    }

    public function testRejectsInvalidRoleAndStatus(): void
    {
        $badRole = $this->validator->validate($this->makeRow(['role' => 'admin']));
        self::assertSame(Action::Skip, $badRole->action);
        self::assertSame(Reason::MissingField, $badRole->reason);

        $badStatus = $this->validator->validate($this->makeRow(['status' => 'deleted']));
        self::assertSame(Action::Skip, $badStatus->action);
        self::assertSame(Reason::MissingField, $badStatus->reason);
    }

    public function testRejectsEndsBeforeStartButAllowsEqualTimestamps(): void
    {
        $before = $this->validator->validate($this->makeRow([
            'starts_at' => '2026-05-01T10:00:00',
            'ends_at' => '2026-05-01T09:59:59',
        ]));
        self::assertSame(Action::Skip, $before->action);
        self::assertSame(Reason::EndsBeforeStart, $before->reason);

        $equal = $this->validator->validate($this->makeRow([
            'starts_at' => '2026-05-01T10:00:00',
            'ends_at' => '2026-05-01T10:00:00',
        ]));
        self::assertTrue($equal->isValid());
    }

    public function testRejectsInvalidUtf8Bytes(): void
    {
        $result = $this->validator->validate($this->makeRow([
            'first_name' => "\xC3\x28",
        ]));

        self::assertSame(Action::Skip, $result->action);
        self::assertSame(Reason::MissingField, $result->reason);
    }

    /**
     * @param array<string, string> $overrides
     */
    private function makeRow(array $overrides = []): ParsedRow
    {
        $fields = array_merge([
            'email' => 'user1@example.com',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ], $overrides);

        return new ParsedRow(
            lineNumber: 1,
            fields: $fields,
            rawRow: $fields,
        );
    }
}
