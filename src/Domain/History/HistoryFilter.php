<?php

declare(strict_types=1);

namespace App\Domain\History;

use App\Entity\PracticeSession;

/**
 * The /verlauf filter + sort state, read from and written back to the
 * query string (German keys/values, like the route paths) so a filtered
 * view is a plain shareable URL and the exports can receive the very same
 * filter. Invalid values silently fall back to the default instead of
 * erroring - these come straight from a URL anyone can edit.
 */
final class HistoryFilter
{
    public const PERIODS = [7, 30, 90];
    public const STATUSES = [
        PracticeSession::STATUS_FINISHED,
        PracticeSession::STATUS_STARTED,
        PracticeSession::STATUS_RUNNING,
        PracticeSession::STATUS_DISCARDED,
    ];
    public const SORTS = ['datum', 'titel', 'ergebnis'];

    private function __construct(
        public readonly ?int $periodDays,
        public readonly ?string $source,
        public readonly ?string $status,
        public readonly string $sort,
        public readonly bool $ascending,
    ) {
    }

    public static function none(): self
    {
        return new self(null, null, null, 'datum', false);
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        $period = filter_var($query['zeitraum'] ?? null, FILTER_VALIDATE_INT);
        $source = is_string($query['quelle'] ?? null) && preg_match('/^[a-z0-9-]{1,60}$/', $query['quelle']) ? $query['quelle'] : null;
        $status = in_array($query['status'] ?? null, self::STATUSES, true) ? $query['status'] : null;
        $sort = in_array($query['sortierung'] ?? null, self::SORTS, true) ? $query['sortierung'] : 'datum';
        $direction = $query['richtung'] ?? null;
        // Date defaults to newest first, the text/number columns to A-Z / best first.
        $ascending = $direction === 'auf' || ($direction !== 'ab' && $sort === 'titel');

        return new self(
            in_array($period, self::PERIODS, true) ? $period : null,
            $source,
            $status,
            $sort,
            $ascending,
        );
    }

    public function isActive(): bool
    {
        return $this->periodDays !== null || $this->source !== null || $this->status !== null;
    }

    /**
     * @param array<string, int|string|null> $overrides null removes a key
     * @return array<string, int|string>
     */
    public function toQuery(array $overrides = []): array
    {
        $query = array_merge([
            'zeitraum' => $this->periodDays,
            'quelle' => $this->source,
            'status' => $this->status,
            'sortierung' => $this->sort === 'datum' ? null : $this->sort,
            'richtung' => $this->isDefaultDirection() ? null : ($this->ascending ? 'auf' : 'ab'),
        ], $overrides);

        return array_filter($query, static fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Query for a column header link: same column flips direction, a new
     * column starts at its natural default direction.
     *
     * @return array<string, int|string>
     */
    public function sortQuery(string $column): array
    {
        if ($column !== $this->sort) {
            return $this->toQuery(['sortierung' => $column === 'datum' ? null : $column, 'richtung' => null]);
        }

        return $this->toQuery(['richtung' => $this->ascending ? 'ab' : 'auf']);
    }

    public static function sourceKey(PracticeSession $session): string
    {
        $exerciseId = $session->getExercise()?->getId();
        if ($exerciseId !== null) {
            return 'uebung-' . $exerciseId;
        }

        return $session->getTool() ?? $session->getResource()?->getInternalToolId() ?? 'sonstige';
    }

    /**
     * @param PracticeSession[] $sessions
     * @param callable(PracticeSession): string $titleOf only used for the title sort
     * @return list<PracticeSession>
     */
    public function apply(array $sessions, \DateTimeImmutable $now, callable $titleOf): array
    {
        $since = $this->periodDays !== null ? $now->setTime(0, 0)->modify(sprintf('-%d days', $this->periodDays - 1)) : null;

        $filtered = array_values(array_filter($sessions, function (PracticeSession $s) use ($since): bool {
            if ($since !== null && $s->getStartedAt() < $since) {
                return false;
            }
            if ($this->source !== null && self::sourceKey($s) !== $this->source) {
                return false;
            }

            return $this->status === null || $s->getStatus() === $this->status;
        }));

        $direction = $this->ascending ? 1 : -1;
        usort($filtered, match ($this->sort) {
            'titel' => static fn ($a, $b) => $direction * strcasecmp($titleOf($a), $titleOf($b))
                ?: $b->getStartedAt() <=> $a->getStartedAt(),
            'ergebnis' => static function ($a, $b) use ($direction): int {
                $ra = self::accuracy($a);
                $rb = self::accuracy($b);
                // Ungraded rounds always last, whichever way the column is sorted.
                if ($ra === null || $rb === null) {
                    return ($ra === null) <=> ($rb === null) ?: $b->getStartedAt() <=> $a->getStartedAt();
                }

                return $direction * ($ra <=> $rb) ?: $b->getStartedAt() <=> $a->getStartedAt();
            },
            default => static fn ($a, $b) => $direction * ($a->getStartedAt() <=> $b->getStartedAt()),
        });

        return $filtered;
    }

    public static function accuracy(PracticeSession $session): ?float
    {
        $total = $session->getTotalQuestions();
        $correct = $session->getCorrectCount();
        if ($session->getFinishedAt() === null || $total === null || $total === 0 || $correct === null) {
            return null;
        }

        return $correct / $total;
    }

    private function isDefaultDirection(): bool
    {
        return $this->ascending === ($this->sort === 'titel');
    }
}
