<?php

declare(strict_types=1);

namespace App\Tests\Domain\Mail;

use App\Domain\Mail\ComebackReminderPolicy;
use PHPUnit\Framework\TestCase;

final class ComebackReminderPolicyTest extends TestCase
{
    private ComebackReminderPolicy $policy;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        $this->policy = new ComebackReminderPolicy();
        $this->today = new \DateTimeImmutable('2026-12-23');
    }

    public function testDueOnceThresholdIsReached(): void
    {
        self::assertSame(7, $this->policy->dueDays(new \DateTimeImmutable('2026-12-16 21:30'), null, 7, $this->today));
    }

    public function testNotDueBeforeThreshold(): void
    {
        self::assertNull($this->policy->dueDays(new \DateTimeImmutable('2026-12-17 08:00'), null, 7, $this->today));
    }

    public function testLongBreakIsStillDueWhenNeverReminded(): void
    {
        self::assertSame(83, $this->policy->dueDays(new \DateTimeImmutable('2026-10-01'), null, 7, $this->today));
    }

    public function testOnlyOneMailPerBreak(): void
    {
        $lastPractice = new \DateTimeImmutable('2026-12-01');

        self::assertNull($this->policy->dueDays($lastPractice, new \DateTimeImmutable('2026-12-08'), 7, $this->today));
    }

    public function testNewBreakAfterPracticingAgainIsDueAgain(): void
    {
        $remindedInEarlierBreak = new \DateTimeImmutable('2026-12-08');
        $practicedAgain = new \DateTimeImmutable('2026-12-10');

        self::assertSame(13, $this->policy->dueDays($practicedAgain, $remindedInEarlierBreak, 7, $this->today));
    }

    public function testPracticingOnTheReminderDayStartsANewBreak(): void
    {
        $sameDay = new \DateTimeImmutable('2026-12-08');

        self::assertSame(15, $this->policy->dueDays(new \DateTimeImmutable('2026-12-08 20:00'), $sameDay, 7, $this->today));
    }

    public function testDisabledWithZeroDays(): void
    {
        self::assertNull($this->policy->dueDays(new \DateTimeImmutable('2026-10-01'), null, 0, $this->today));
    }

    public function testNeverPracticedGetsNoMail(): void
    {
        self::assertNull($this->policy->dueDays(null, null, 7, $this->today));
    }

    public function testNormalizeDaysFallsBackToDefault(): void
    {
        self::assertSame(14, ComebackReminderPolicy::normalizeDays(14));
        self::assertSame(0, ComebackReminderPolicy::normalizeDays(0));
        self::assertSame(ComebackReminderPolicy::DEFAULT_DAYS, ComebackReminderPolicy::normalizeDays(5));
    }
}
