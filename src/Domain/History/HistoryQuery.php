<?php

declare(strict_types=1);

namespace App\Domain\History;

use App\Domain\Quiz\ToolRegistry;
use App\Entity\PracticeSession;
use App\Repository\ExerciseVersionRepository;
use App\Repository\PracticeSessionRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One place that loads a visitor's history, names each row and applies a
 * HistoryFilter - shared by the /verlauf page and both exports, so what
 * you see filtered on screen is exactly what a filtered export contains.
 * Filtering happens in PHP over a bounded window rather than in SQL: a
 * visitor's history is small, and it keeps HistoryFilter a pure,
 * DB-free class the tests can cover directly.
 */
final class HistoryQuery
{
    public const WINDOW = 1000;

    public function __construct(
        private readonly PracticeSessionRepository $sessions,
        private readonly ExerciseVersionRepository $versions,
        private readonly ToolRegistry $tools,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array{
     *     all: list<PracticeSession>,
     *     filtered: list<PracticeSession>,
     *     titleOf: \Closure(PracticeSession): string,
     *     sources: array<string, array{label: string, count: int}>,
     *     summary: list<string>,
     * }
     */
    public function run(string $visitorId, HistoryFilter $filter, \DateTimeImmutable $now = new \DateTimeImmutable()): array
    {
        $all = $visitorId !== '' ? array_values($this->sessions->forVisitor($visitorId, self::WINDOW)) : [];
        $exerciseTitles = $this->latestTitleByExerciseId($visitorId);
        $titleOf = fn (PracticeSession $s): string => $this->resolveTitle($s, $exerciseTitles);

        $sources = [];
        foreach ($all as $session) {
            $key = HistoryFilter::sourceKey($session);
            $sources[$key] ??= ['label' => $titleOf($session), 'count' => 0];
            $sources[$key]['count']++;
        }
        uasort($sources, static fn ($a, $b) => strcasecmp($a['label'], $b['label']));

        return [
            'all' => $all,
            'filtered' => $filter->apply($all, $now, $titleOf),
            'titleOf' => $titleOf,
            'sources' => $sources,
            'summary' => $this->summary($filter, $sources),
        ];
    }

    /**
     * Human-readable filter description for export headers, e.g.
     * ["Letzte 30 Tage", "Griffbrett", "Abgeschlossen"].
     *
     * @param array<string, array{label: string, count: int}> $sources
     * @return list<string>
     */
    private function summary(HistoryFilter $filter, array $sources): array
    {
        $parts = [];
        if ($filter->periodDays !== null) {
            $parts[] = $this->translator->trans('history.filter.period_option', ['%days%' => $filter->periodDays]);
        }
        if ($filter->source !== null) {
            $parts[] = $sources[$filter->source]['label'] ?? $filter->source;
        }
        if ($filter->status !== null) {
            $parts[] = $this->translator->trans('history.status.' . $filter->status);
        }

        return $parts;
    }

    /**
     * Checks the linked Exercise's own title first - a diary exercise has
     * no tool, and "which exercise was this" is the whole point of the row.
     *
     * @param array<int, string> $exerciseTitles
     */
    private function resolveTitle(PracticeSession $session, array $exerciseTitles): string
    {
        $exerciseId = $session->getExercise()?->getId();
        if ($exerciseId !== null && isset($exerciseTitles[$exerciseId])) {
            return $exerciseTitles[$exerciseId];
        }

        $toolId = $session->getTool() ?? $session->getResource()?->getInternalToolId();
        if ($toolId !== null) {
            try {
                return $this->translator->trans($this->tools->get($toolId)['title']);
            } catch (\InvalidArgumentException) {
                return $toolId;
            }
        }

        return $session->getResource()?->getExternalTitle() ?? $this->translator->trans('history.untitled_session');
    }

    /**
     * @return array<int, string> exercise id => its most recent version's
     *   title, whether or not that exercise is still active - an archived
     *   exercise's old rows still need a name.
     */
    private function latestTitleByExerciseId(string $visitorId): array
    {
        if ($visitorId === '') {
            return [];
        }

        $titles = [];
        foreach ($this->versions->forVisitor($visitorId) as $version) {
            $exerciseId = $version->getExercise()->getId();
            if (!isset($titles[$exerciseId]) || $version->getValidFrom() > $titles[$exerciseId]['validFrom']) {
                $titles[$exerciseId] = ['title' => $version->getTitle(), 'validFrom' => $version->getValidFrom()];
            }
        }

        return array_map(static fn (array $t) => $t['title'], $titles);
    }
}
