<?php

declare(strict_types=1);

namespace App\Tests\Domain\Diary;

use App\Domain\Diary\StaleExercisePolicy;
use PHPUnit\Framework\TestCase;

final class StaleExercisePolicyTest extends TestCase
{
    private StaleExercisePolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new StaleExercisePolicy();
    }

    public function testBreakWithoutAnyPracticeNeverDeactivates(): void
    {
        $lastPracticed = new \DateTimeImmutable('2026-11-30');

        self::assertFalse($this->policy->isStale($lastPracticed, $this->days('2026-11-01', 30), inRoutine: false));
    }

    public function testDeactivatesAfter14PracticeDaysWithoutThisExercise(): void
    {
        $lastPracticed = new \DateTimeImmutable('2026-12-01');

        self::assertFalse($this->policy->isStale($lastPracticed, $this->days('2026-12-02', 13), inRoutine: false));
        self::assertTrue($this->policy->isStale($lastPracticed, $this->days('2026-12-02', 14), inRoutine: false));
    }

    public function testPracticeDaysBeforeOrOnReferenceDayDoNotCount(): void
    {
        $lastPracticed = new \DateTimeImmutable('2026-12-10 18:00');

        self::assertFalse($this->policy->isStale($lastPracticed, $this->days('2026-11-27', 14), inRoutine: false));
    }

    public function testExerciseInARoutineIsNeverDeactivated(): void
    {
        self::assertFalse($this->policy->isStale(new \DateTimeImmutable('2026-01-01'), $this->days('2026-06-01', 100), inRoutine: true));
    }

    public function testReactivationResetsTheReference(): void
    {
        $reference = StaleExercisePolicy::referenceDate(
            createdAt: new \DateTimeImmutable('2026-09-01'),
            lastPracticedAt: new \DateTimeImmutable('2026-10-01'),
            reactivatedAt: new \DateTimeImmutable('2026-12-20'),
        );

        self::assertSame('2026-12-20', $reference->format('Y-m-d'));
        self::assertFalse($this->policy->isStale($reference, $this->days('2026-10-02', 80), inRoutine: false));
    }

    public function testReferenceFallsBackToCreatedAt(): void
    {
        self::assertSame('2026-09-01', StaleExercisePolicy::referenceDate(new \DateTimeImmutable('2026-09-01'), null, null)->format('Y-m-d'));
    }

    /** @return array<string, true> */
    private function days(string $from, int $count): array
    {
        $days = [];
        $day = new \DateTimeImmutable($from);
        for ($i = 0; $i < $count; $i++) {
            $days[$day->format('Y-m-d')] = true;
            $day = $day->modify('+1 day');
        }

        return $days;
    }
}
