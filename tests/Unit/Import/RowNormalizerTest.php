<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\RowNormalizer;
use PHPUnit\Framework\TestCase;

final class RowNormalizerTest extends TestCase
{
    private RowNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new RowNormalizer();
    }

    public function testNormalizesEmailCaseAndWhitespace(): void
    {
        self::assertSame(
            'user15@example.com',
            $this->normalizer->normalizeEmail(" \u{00A0}USER15@EXAMPLE.COM  "),
        );
    }

    public function testNormalizesDisplayNamesWithUnicodeNfcAndPreservesCasing(): void
    {
        // Decomposed NFD "Ma\u{0304}ori" (a + combining macron) should become NFC "Māori"
        $nfdName = "  Ma\u{0304}ori\u{00A0}\u{00A0}O'Brien  ";
        $expectedNfc = "M\u{0101}ori O'Brien";

        self::assertSame($expectedNfc, $this->normalizer->normalizeDisplayName($nfdName));
        self::assertSame('McDonald', $this->normalizer->normalizeDisplayName('  McDonald '));
    }

    public function testConvertsAucklandSummerAndWinterLocalTimesToUtc(): void
    {
        // NZDT (+13:00): 2026-03-11 09:00 Auckland -> 2026-03-10 20:00 UTC
        $summer = $this->normalizer->parseLocalTimestampToUtc('2026-03-11T09:00:00');
        self::assertNotNull($summer);
        self::assertSame('2026-03-10T20:00:00Z', $this->normalizer->formatUtc($summer));

        // NZST (+12:00): 2026-06-15 09:00 Auckland -> 2026-06-14 21:00 UTC
        $winter = $this->normalizer->parseLocalTimestampToUtc('2026-06-15T09:00:00');
        self::assertNotNull($winter);
        self::assertSame('2026-06-14T21:00:00Z', $this->normalizer->formatUtc($winter));
    }

    public function testRejectsAucklandDstSpringForwardGapAndOffsetsAndImpossibleDates(): void
    {
        // Clocks jump from 02:00 to 03:00 on 2026-09-27 in Pacific/Auckland
        self::assertNull($this->normalizer->parseLocalTimestampToUtc('2026-09-27T02:30:00'));

        // Explicit timezone offsets are disallowed by the brief
        self::assertNull($this->normalizer->parseLocalTimestampToUtc('2026-03-11T09:00:00Z'));
        self::assertNull($this->normalizer->parseLocalTimestampToUtc('2026-03-11T09:00:00+13:00'));

        // Impossible calendar dates and date-only strings
        self::assertNull($this->normalizer->parseLocalTimestampToUtc('2026-02-30T09:00:00'));
        self::assertNull($this->normalizer->parseLocalTimestampToUtc('2026-03-11'));
    }
}
