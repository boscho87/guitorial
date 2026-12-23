<?php

declare(strict_types=1);

namespace App\Domain\Mail;

/**
 * Decides whether someone who stopped practicing gets a "comeback" mail.
 * At most one mail per break: once sent, the next one only becomes due
 * after a new practice day starts a new break - otherwise someone who
 * quit for good would get the same mail every single evening.
 */
final class ComebackReminderPolicy
{
    public const ALLOWED_DAYS = [0, 3, 7, 14];
    public const DEFAULT_DAYS = 7;

    /**
     * @return int|null days since the last practice day if a mail is due, otherwise null
     */
    public function dueDays(
        ?\DateTimeImmutable $lastPracticedAt,
        ?\DateTimeImmutable $lastSentAt,
        int $thresholdDays,
        \DateTimeImmutable $today,
    ): ?int {
        if ($thresholdDays <= 0 || $lastPracticedAt === null) {
            return null;
        }

        $lastPracticeDay = $lastPracticedAt->setTime(0, 0);
        $days = (int) $lastPracticeDay->diff($today->setTime(0, 0))->format('%r%a');
        if ($days < $thresholdDays) {
            return null;
        }

        if ($lastSentAt !== null && $lastSentAt->setTime(0, 0) > $lastPracticeDay) {
            return null;
        }

        return $days;
    }

    public static function normalizeDays(int $days): int
    {
        return in_array($days, self::ALLOWED_DAYS, true) ? $days : self::DEFAULT_DAYS;
    }
}
