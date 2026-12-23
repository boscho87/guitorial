<?php

declare(strict_types=1);

namespace App\Domain\Diary;

/**
 * When app:deactivate-stale-exercises may put an exercise to sleep.
 *
 * Counts practice days (days the visitor practiced anything at all), not
 * calendar days: the original calendar-day rule deactivated every single
 * exercise during a two-week break, so a returning visitor found an empty
 * Heute page. An exercise in any routine is never deactivated - putting it
 * in a routine is an explicit "I want to see this".
 */
final class StaleExercisePolicy
{
    public const STALE_AFTER_PRACTICE_DAYS = 14;

    /**
     * @param \DateTimeImmutable $referenceDate latest of: last practiced, created, manually reactivated
     * @param array<string, true> $visitorPracticeDays set of 'Y-m-d' days the visitor practiced anything
     */
    public function isStale(\DateTimeImmutable $referenceDate, array $visitorPracticeDays, bool $inRoutine): bool
    {
        if ($inRoutine) {
            return false;
        }

        $reference = $referenceDate->format('Y-m-d');
        $daysSince = 0;
        foreach (array_keys($visitorPracticeDays) as $day) {
            if ($day > $reference) {
                $daysSince++;
            }
        }

        return $daysSince >= self::STALE_AFTER_PRACTICE_DAYS;
    }

    public static function referenceDate(\DateTimeImmutable $createdAt, ?\DateTimeImmutable $lastPracticedAt, ?\DateTimeImmutable $reactivatedAt): \DateTimeImmutable
    {
        return max(array_filter([$createdAt, $lastPracticedAt, $reactivatedAt]));
    }
}
