<?php

declare(strict_types=1);

namespace App\Domain\Session;

use App\Entity\Exercise;
use App\Entity\ExerciseResource;
use App\Entity\PracticeSession;
use App\Repository\PracticeSessionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one place that creates/advances/closes a PracticeSession, whether
 * it's a bare tool round, a plan exercise, or (later) an external
 * resource. Called synchronously at round-start (not lazily from a
 * background sync beacon) so "laufend" is real from the first request.
 */
final class SessionRecorder
{
    public function __construct(
        private readonly PracticeSessionRepository $sessions,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function start(
        string $visitorId,
        ?string $tool,
        ?Exercise $exercise = null,
        ?ExerciseResource $resource = null,
        ?array $configSnapshot = null,
    ): PracticeSession {
        $this->discardDanglingSession($visitorId, $tool);

        // Practicing it is proof enough that it's not stale anymore - no
        // reason to also require a manual "reaktivieren" click right as
        // someone starts doing the exact thing that disproves it. Archived
        // exercises are excluded from this on purpose (see Exercise's
        // docblock) - archiving stays a deliberate, final action.
        if ($exercise !== null && $exercise->getDeactivatedAt() !== null) {
            $exercise->reactivateFromStaleness(new \DateTimeImmutable('today'));
        }

        $session = new PracticeSession($visitorId, $this->generateClientSessionId(), $tool, $exercise, $resource, $configSnapshot);
        $this->em->persist($session);
        $this->em->flush();

        return $session;
    }

    /**
     * A manual "mark done" click rather than real, timed practice - credits
     * exactly creditMinutes (backdating startedAt) so a minute-target
     * exercise is satisfied immediately, the same as genuinely practicing
     * that long would. creditMinutes null (no target) just needs to exist
     * at all, so an instant 0-minute session is fine as-is. Never carries a
     * note - notes are only ever entered via a real exercise session's
     * finish() (see there for the "one note per exercise per day" rule).
     */
    public function completeManually(string $visitorId, Exercise $exercise, ?int $creditMinutes): PracticeSession
    {
        $session = new PracticeSession($visitorId, $this->generateClientSessionId(), null, $exercise);
        if ($creditMinutes !== null && $creditMinutes > 0) {
            $session->backdateStart($creditMinutes);
        }
        $this->em->persist($session);
        $session->finish();
        $this->em->flush();

        return $session;
    }

    /**
     * Idempotent - only the first call per session actually writes.
     */
    public function markInteraction(PracticeSession $session): void
    {
        if ($session->hasInteraction()) {
            return;
        }
        $session->markInteraction();
        $this->em->flush();
    }

    /**
     * At most one note per exercise per day - a note here isn't a log of
     * every single run, just "what's worth remembering about today". If a
     * note is being set and an earlier session today (for the same
     * exercise) already carries one, that older one is cleared first so
     * there's exactly one, and re-finishing the exercise later the same
     * day effectively "edits" today's note rather than piling up a second
     * one next to it.
     */
    public function finish(PracticeSession $session, ?string $learningState = null, ?int $points = null, ?int $timeBonusPoints = null, ?string $note = null): void
    {
        $exercise = $session->getExercise();
        if ($note !== null && $exercise !== null) {
            foreach ($this->sessions->finishedForExerciseOnDate($exercise, new \DateTimeImmutable('today')) as $other) {
                if ($other !== $session && $other->getNote() !== null) {
                    $other->clearNote();
                }
            }
        }

        $session->finish($learningState, $points, $timeBonusPoints, $note);
        $this->em->flush();
    }

    public function discard(PracticeSession $session): void
    {
        $session->discard();
        $this->em->flush();
    }

    /**
     * Resuming (or heartbeating into) a session abandoned long enough to
     * exceed the hard finish() cap should start its clock fresh, not keep
     * the true, possibly days-old startedAt - see PracticeSession::
     * rebaseIfAbandoned() for why.
     */
    public function rebaseIfAbandoned(PracticeSession $session): void
    {
        if ($session->rebaseIfAbandoned()) {
            $this->em->flush();
        }
    }

    /**
     * A previous round for this exact tool that was started but never
     * touched (no answer/next ever posted) has no browser tab left to
     * resume by the time a *new* round for the same tool starts - resolve
     * it as discarded rather than leaving it "laufend" forever.
     */
    private function discardDanglingSession(string $visitorId, ?string $tool): void
    {
        if ($tool === null) {
            return;
        }

        $dangling = $this->sessions->findRunningWithoutInteraction($visitorId, $tool);
        if ($dangling === []) {
            return;
        }

        foreach ($dangling as $session) {
            $session->discard();
        }
        $this->em->flush();
    }

    private function generateClientSessionId(): string
    {
        return bin2hex(random_bytes(18));
    }
}
