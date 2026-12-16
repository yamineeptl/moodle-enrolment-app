<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Domain\LocalTime;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\RowValidator;
use EnrolmentSync\Domain\Text;

final class DomainTest extends TestCase
{
    public function testLocalTimeConvertsAucklandToUtcAcrossDst(): void
    {
        // NZDT (+13) in summer, NZST (+12) in winter
        $this->assertSame('2026-01-14T20:00:00Z', LocalTime::formatUtc((int) LocalTime::parse('2026-01-15T09:00:00')));
        $this->assertSame('2026-07-14T21:00:00Z', LocalTime::formatUtc((int) LocalTime::parse('2026-07-15T09:00:00')));
    }

    public function testLocalTimeRejectsNonexistentAndImpossibleTimes(): void
    {
        $this->assertSame(null, LocalTime::parse('2026-09-27T02:30:00'), 'skipped by the DST jump');
        $this->assertSame(null, LocalTime::parse('2026-02-30T10:00:00'));
        $this->assertSame(null, LocalTime::parse('2026-03-11'), 'date only');
        $this->assertSame(null, LocalTime::parse('11/03/2026 09:00'));
        $this->assertSame(null, LocalTime::parse('2026-03-11T25:00:00'));
    }

    public function testLocalTimeHonoursExplicitOffsets(): void
    {
        $this->assertSame(LocalTime::parse('2026-03-11T09:00:00'), LocalTime::parse('2026-03-10T20:00:00Z'));
        $this->assertSame(LocalTime::parse('2026-03-11T09:00:00'), LocalTime::parse('2026-03-11T09:00:00+13:00'));
    }

    public function testEmailIsTrimmedLowercasedAndValidated(): void
    {
        $this->assertSame('a.b@example.com', Text::email("  A.B@Example.COM\t"));
        foreach (['john@example.com@example.com', 'a b@x.com', 'a@x', '@x.com', 'a@.com', 'a..b@x.com', ''] as $bad) {
            $this->assertSame(false, Text::isValidEmail(Text::email($bad)), $bad);
        }
    }

    public function testNamesAreNormalisedWithoutDamagingMixedCase(): void
    {
        $this->assertSame('Mary-Anne', Text::name('  MARY-ANNE '));
        $this->assertSame("O'Brien", Text::name("o'brien"));
        $this->assertSame('McDonald', Text::name('McDonald'));
        $this->assertSame('Ana María', Text::name("ana   \u{00A0}maría"));
        $this->assertSame('Zoë', Text::name("Zoe\u{0308}"), 'decomposed accents become NFC');
    }

    public function testValidatorReportsReasonsInDocumentedPrecedence(): void
    {
        $v = new RowValidator();
        $ok = ['email' => 'A@x.com', 'first_name' => 'a', 'last_name' => 'b', 'course_code' => 'cs1', 'role' => 'Teacher',
               'starts_at' => '2026-03-01T09:00:00', 'ends_at' => '2026-04-01T09:00:00', 'status' => 'ACTIVE', 'source_updated_at' => '2026-02-01T00:00:00'];
        $e = $v->validate($ok)->enrolment;
        $this->assertSame('a@x.com', $e->email);
        $this->assertSame('CS1', $e->courseCode);
        $this->assertSame('teacher', $e->role->value);
        $this->assertSame('active', $e->status);

        $this->assertSame(Reason::InvalidEmail, $v->validate([...$ok, 'email' => 'nope'])->reason);
        $this->assertSame(Reason::MissingField, $v->validate([...$ok, 'last_name' => '  '])->reason);
        $this->assertSame(Reason::MissingField, $v->validate([...$ok, 'role' => 'principal'])->reason);
        $this->assertSame(Reason::BadDate, $v->validate([...$ok, 'starts_at' => 'tomorrow'])->reason);
        $this->assertSame(Reason::EndsBeforeStart, $v->validate([...$ok, 'ends_at' => '2026-02-01T09:00:00'])->reason);
        $this->assertSame(Reason::InvalidEmail, $v->validate([...$ok, 'email' => 'nope', 'last_name' => ''])->reason);
        $this->assertContains('missing value for last_name', $v->validate([...$ok, 'email' => 'nope', 'last_name' => ''])->message, 'all problems are reported');
    }
}