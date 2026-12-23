<?php

declare(strict_types=1);

namespace App\Tests\Domain\History;

use App\Domain\History\HistoryFilter;
use App\Entity\PracticeSession;
use PHPUnit\Framework\TestCase;

final class HistoryFilterTest extends TestCase
{
    private int $counter = 0;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-23 15:00');
    }

    public function testInvalidQueryValuesFallBackToDefaults(): void
    {
        $filter = HistoryFilter::fromQuery(['zeitraum' => '5', 'quelle' => '<script>', 'status' => 'x', 'sortierung' => 'id', 'richtung' => 'quer']);

        self::assertFalse($filter->isActive());
        self::assertSame([], $filter->toQuery());
    }

    public function testQueryRoundTripKeepsOnlyNonDefaults(): void
    {
        $query = ['zeitraum' => '30', 'quelle' => 'griffbrett', 'status' => 'abgeschlossen', 'sortierung' => 'ergebnis', 'richtung' => 'auf'];

        self::assertSame(
            ['zeitraum' => 30, 'quelle' => 'griffbrett', 'status' => 'abgeschlossen', 'sortierung' => 'ergebnis', 'richtung' => 'auf'],
            HistoryFilter::fromQuery($query)->toQuery(),
        );
        self::assertSame(['sortierung' => 'titel'], HistoryFilter::fromQuery(['sortierung' => 'titel', 'richtung' => 'auf'])->toQuery());
    }

    public function testSortQueryFlipsSameColumnAndResetsNewColumn(): void
    {
        $byDate = HistoryFilter::fromQuery(['zeitraum' => '7']);

        self::assertSame(['zeitraum' => 7, 'richtung' => 'auf'], $byDate->sortQuery('datum'));
        self::assertSame(['zeitraum' => 7, 'sortierung' => 'ergebnis'], $byDate->sortQuery('ergebnis'));
    }

    public function testPeriodIncludesTodayAsDayOne(): void
    {
        $today = $this->session('griffbrett', daysAgo: 0);
        $sixDaysAgo = $this->session('griffbrett', daysAgo: 6);
        $sevenDaysAgo = $this->session('griffbrett', daysAgo: 7);

        $result = HistoryFilter::fromQuery(['zeitraum' => '7'])->apply([$today, $sixDaysAgo, $sevenDaysAgo], $this->now, $this->title(...));

        self::assertSame([$today, $sixDaysAgo], $result);
    }

    public function testSourceAndStatusFilter(): void
    {
        $fretboardDone = $this->session('griffbrett', daysAgo: 1);
        $fretboardDiscarded = $this->session('griffbrett', daysAgo: 2, discarded: true);
        $capo = $this->session('kapo-trainer', daysAgo: 1);

        $result = HistoryFilter::fromQuery(['quelle' => 'griffbrett', 'status' => 'abgeschlossen'])
            ->apply([$fretboardDone, $fretboardDiscarded, $capo], $this->now, $this->title(...));

        self::assertSame([$fretboardDone], $result);
    }

    public function testDateSortNewestFirstByDefault(): void
    {
        $old = $this->session('griffbrett', daysAgo: 5);
        $new = $this->session('griffbrett', daysAgo: 1);

        self::assertSame([$new, $old], HistoryFilter::none()->apply([$old, $new], $this->now, $this->title(...)));
        self::assertSame([$old, $new], HistoryFilter::fromQuery(['richtung' => 'auf'])->apply([$new, $old], $this->now, $this->title(...)));
    }

    public function testResultSortBestFirstWithUngradedAlwaysLast(): void
    {
        $half = $this->session('griffbrett', daysAgo: 1, total: 10, correct: 5);
        $perfect = $this->session('griffbrett', daysAgo: 2, total: 10, correct: 10);
        $ungraded = $this->session('skalen-generator', daysAgo: 0, total: 12, correct: null);

        $bestFirst = HistoryFilter::fromQuery(['sortierung' => 'ergebnis'])->apply([$half, $ungraded, $perfect], $this->now, $this->title(...));
        $worstFirst = HistoryFilter::fromQuery(['sortierung' => 'ergebnis', 'richtung' => 'auf'])->apply([$perfect, $ungraded, $half], $this->now, $this->title(...));

        self::assertSame([$perfect, $half, $ungraded], $bestFirst);
        self::assertSame([$half, $perfect, $ungraded], $worstFirst);
    }

    public function testTitleSortAlphabeticalByDefault(): void
    {
        $capo = $this->session('kapo-trainer', daysAgo: 1);
        $fretboard = $this->session('griffbrett', daysAgo: 2);

        self::assertSame([$fretboard, $capo], HistoryFilter::fromQuery(['sortierung' => 'titel'])->apply([$capo, $fretboard], $this->now, $this->title(...)));
    }

    private function title(PracticeSession $session): string
    {
        return (string) $session->getTool();
    }

    private function session(string $tool, int $daysAgo, int $total = 4, ?int $correct = 3, bool $discarded = false): PracticeSession
    {
        $session = new PracticeSession('visitor-1', 'session-' . ++$this->counter, $tool);
        if ($discarded) {
            $session->discard();
        } else {
            $session->applySync(questionIndex: $total, totalQuestions: $total, correctCount: $correct, finished: true);
        }

        $startedAt = $this->now->modify(sprintf('-%d days', $daysAgo))->setTime(10, 0);
        // No public setter for startedAt - pin it directly, as HistoryStatsBuilderTest does for finishedAt.
        (\Closure::bind(function () use ($startedAt): void {
            $this->startedAt = $startedAt;
        }, $session, PracticeSession::class))();

        return $session;
    }
}
