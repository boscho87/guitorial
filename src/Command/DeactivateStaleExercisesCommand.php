<?php

declare(strict_types=1);

namespace App\Command;

use App\Domain\Diary\StaleExercisePolicy;
use App\Repository\ExerciseRepository;
use App\Repository\PracticeSessionRepository;
use App\Repository\RoutineItemRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Daily sweep (server crontab, see CLAUDE.md) that puts exercises to sleep
 * which their owner keeps skipping while practicing other things - see
 * StaleExercisePolicy for the rule (practice days, not calendar days;
 * never anything in a routine). Reversed the moment it's practiced again
 * (SessionRecorder::start()) or reactivated by hand - this command never
 * un-deactivates anything.
 */
#[AsCommand(name: 'app:deactivate-stale-exercises', description: 'Deactivates exercises skipped on 14 practice days that are in no routine')]
final class DeactivateStaleExercisesCommand extends Command
{
    private const PRACTICE_DAY_LOOKBACK_DAYS = 365;

    public function __construct(
        private readonly ExerciseRepository $exercises,
        private readonly PracticeSessionRepository $sessions,
        private readonly RoutineItemRepository $routineItems,
        private readonly StaleExercisePolicy $policy,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $today = new \DateTimeImmutable('today');

        $lastFinishedByExercise = $this->sessions->latestFinishedAtByExercise();
        $practiceDaysByVisitor = $this->sessions->practiceDaysByVisitor($today->modify(sprintf('-%d days', self::PRACTICE_DAY_LOOKBACK_DAYS)));
        $inRoutine = $this->routineItems->exerciseIdsInAnyRoutine();

        $deactivated = 0;
        foreach ($this->exercises->findActive() as $exercise) {
            $reference = StaleExercisePolicy::referenceDate(
                $exercise->getCreatedAt(),
                $lastFinishedByExercise[$exercise->getId()] ?? null,
                $exercise->getReactivatedAt(),
            );
            if (!$this->policy->isStale($reference, $practiceDaysByVisitor[$exercise->getVisitorId()] ?? [], isset($inRoutine[$exercise->getId()]))) {
                continue;
            }

            $exercise->deactivate($today);
            $deactivated++;
        }

        $this->em->flush();

        $io->writeln(sprintf('Deactivated %d exercise(s) skipped on %d+ practice days.', $deactivated, StaleExercisePolicy::STALE_AFTER_PRACTICE_DAYS));

        return Command::SUCCESS;
    }
}
