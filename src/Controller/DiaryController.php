<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\Diary\DiarySuggestions;
use App\Domain\Diary\ExerciseDayViewBuilder;
use App\Domain\Diary\ExerciseGroupProvisioner;
use App\Domain\Diary\ExercisePrioritizer;
use App\Domain\Diary\NoteLinkExtractor;
use App\Domain\Diary\RoutineProvisioner;
use App\Domain\Diary\YouTubeTitleFetcher;
use App\Domain\Diary\YouTubeUrlParser;
use App\Domain\History\HistoryStatsBuilder;
use App\Domain\Quiz\ToolRegistry;
use App\Domain\Session\ReturnRouteResolver;
use App\Domain\Session\SessionRecorder;
use App\Entity\DayNote;
use App\Entity\Exercise;
use App\Entity\ExerciseGroup;
use App\Entity\ExerciseResource;
use App\Entity\ExerciseVersion;
use App\Entity\Routine;
use App\Entity\User;
use App\Repository\DayNoteRepository;
use App\Repository\ExerciseGroupRepository;
use App\Repository\ExerciseRepository;
use App\Repository\ExerciseResourceRepository;
use App\Repository\ExerciseVersionRepository;
use App\Repository\PracticeSessionRepository;
use App\Repository\RoutineRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Manages the plan (groups + exercises + resources) and renders the daily
 * checklist built from it. Starting/running/finishing a session lives in
 * ExerciseSessionController instead - this controller only ever touches
 * Exercise/ExerciseVersion/ExerciseGroup/ExerciseResource, never
 * PracticeSession directly (except the one-tap "als erledigt markieren").
 */
#[Route('/tagebuch')]
final class DiaryController extends AbstractController
{
    private const CSRF_INTENTION = 'diary';
    private const RECENT_DAYS = 7;
    private const TITLE_MAX_LENGTH = 120;
    private const NOTE_MAX_LENGTH = 2000;
    private const DAY_NOTE_MAX_LENGTH = 200;
    private const GROUP_NAME_MAX_LENGTH = 24;
    private const MAX_MINUTES = 180;
    private const MAX_REPEAT_COUNT = 14;
    private const MAX_EXTERNAL_URL_LENGTH = 2048;
    // Set by the profile page's sort_setting_controller.js.
    private const SORT_COOKIE = 'guitorial_sort';

    public function __construct(
        private readonly ToolRegistry $tools,
        private readonly DiarySuggestions $suggestions,
        private readonly ExerciseDayViewBuilder $dayViewBuilder,
        private readonly HistoryStatsBuilder $statsBuilder,
        private readonly ExerciseGroupProvisioner $groupProvisioner,
        private readonly RoutineProvisioner $routineProvisioner,
        private readonly ReturnRouteResolver $returnRoute,
        private readonly YouTubeTitleFetcher $youtubeTitleFetcher,
        private readonly ExercisePrioritizer $exercisePrioritizer,
    ) {
    }

    #[Route('', name: 'diary_index', methods: ['GET'])]
    public function index(
        Request $request,
        ExerciseVersionRepository $versions,
        ExerciseResourceRepository $resources,
        PracticeSessionRepository $sessions,
        DayNoteRepository $dayNotes,
        RoutineRepository $routines,
    ): Response {
        $visitorId = $this->requireVisitorId($request);
        $today = new \DateTimeImmutable('today');
        $viewDate = $this->readViewDate($request, $today);
        $isToday = $viewDate->format('Y-m-d') === $today->format('Y-m-d');
        $dayNote = $visitorId !== '' ? $dayNotes->forVisitorOnDate($visitorId, $viewDate) : null;

        $allVersions = $visitorId !== '' ? $versions->forVisitor($visitorId) : [];
        $allSessions = $visitorId !== '' ? $sessions->forVisitor($visitorId, 300) : [];
        // Heute is always routine-driven - a visitor with at least one
        // exercise always has an active routine (see RoutineProvisioner);
        // a visitor with none yet legitimately has no routine either.
        $activeRoutine = $visitorId !== '' ? $this->routineProvisioner->ensureActiveRoutine($visitorId) : null;
        // Excludes the active routine itself - its name is already shown in
        // the bar right next to these chips, so repeating it there read as
        // cluttered rather than helpful.
        $favoriteRoutines = $isToday && $visitorId !== ''
            ? array_values(array_filter(
                $routines->findFavoritesForVisitor($visitorId),
                static fn (Routine $r): bool => $activeRoutine === null || $r->getId() !== $activeRoutine->getId(),
            ))
            : [];

        // A past day shows everything that was actually active/practiced
        // then, not just today's routine's membership - the routine
        // someone follows today says nothing about what they did
        // yesterday, and switching or editing a routine shouldn't rewrite
        // history.
        $rows = $isToday && $activeRoutine !== null
            ? $this->dayViewBuilder->buildDayForRoutine($activeRoutine, $allVersions, $allSessions, $viewDate)
            : ($isToday ? [] : $this->dayViewBuilder->buildDay($allVersions, $allSessions, $viewDate));
        if (!$isToday) {
            // A past day is a closed record, not a to-do list - what got
            // done that day is the interesting part, so it leads; today
            // keeps the routine's own deliberate order instead, since
            // completed items jumping to the front while you're still
            // working through the list would be disorienting.
            usort($rows, static fn (array $a, array $b): int => $b['checked'] <=> $a['checked']);
        }
        // Opt-in (profile setting, cookie): reorder today's routine by
        // recommended priority - still only the routine's own rows.
        $sortByPriority = $isToday && $activeRoutine !== null && $request->cookies->get(self::SORT_COOKIE) === 'priority';
        if ($sortByPriority) {
            $rows = $this->exercisePrioritizer->sort($rows, $today);
        }
        if ($isToday) {
            // The manual "priorisieren" pin (exercise's own setup page)
            // always wins, on top of whichever order/sort-mode came before -
            // a deliberate per-exercise choice, unlike the opt-in algorithmic
            // sort above. usort() is stable since PHP 8.0, so ties keep
            // whatever relative order they already had.
            usort($rows, static fn (array $a, array $b): int => (int) $b['version']->getExercise()->isPrioritized() <=> (int) $a['version']->getExercise()->isPrioritized());
        }
        $recentPracticeTime = $this->dayViewBuilder->buildRecentPracticeTime($allSessions, $today, self::RECENT_DAYS);

        $resourcesByExerciseId = [];
        foreach ($rows as $row) {
            $exercise = $row['version']->getExercise();
            $resourcesByExerciseId[$exercise->getId()] = $resources->forExercise($exercise);
        }

        $toolTitles = [];
        $toolSettingsRoutes = [];
        $toolPracticeRoutes = [];
        foreach ($this->tools->all() as $tool) {
            $toolTitles[$tool['id']] = $tool['title'];
            $toolSettingsRoutes[$tool['id']] = $tool['route'];
            $toolPracticeRoutes[$tool['id']] = str_replace('_settings', '_practice', $tool['route']);
        }

        return $this->render('diary/index.html.twig', [
            'viewDate' => $viewDate,
            'isToday' => $isToday,
            'previousDate' => $viewDate->modify('-1 day'),
            'nextDate' => $isToday ? null : $viewDate->modify('+1 day'),
            'activeRoutine' => $activeRoutine,
            'favoriteRoutines' => $favoriteRoutines,
            'dayRows' => $rows,
            'dayNote' => $dayNote?->getNote(),
            'dayNoteMaxLength' => self::DAY_NOTE_MAX_LENGTH,
            'resourcesByExerciseId' => $resourcesByExerciseId,
            'toolTitles' => $toolTitles,
            'toolSettingsRoutes' => $toolSettingsRoutes,
            'toolPracticeRoutes' => $toolPracticeRoutes,
            'recentPracticeTime' => $recentPracticeTime,
            'currentStreak' => $this->statsBuilder->build($allSessions, $this->streakGraceDays())['currentStreak'],
            'csrfIntention' => self::CSRF_INTENTION,
            'sessionCsrfIntention' => 'exercise_session',
        ]);
    }

    #[Route('/verwalten', name: 'diary_manage', methods: ['GET'])]
    public function manage(
        Request $request,
        ExerciseRepository $exercises,
        ExerciseVersionRepository $versions,
        ExerciseResourceRepository $resources,
        ExerciseGroupRepository $groups,
        RoutineRepository $routines,
    ): Response {
        $visitorId = $this->requireVisitorId($request);
        $today = new \DateTimeImmutable('today');
        $visitorGroups = $groups->forVisitor($visitorId);
        $visitorRoutines = $visitorId !== '' ? $routines->forVisitor($visitorId) : [];

        // Which routines each exercise already belongs to, so the "zu
        // Routine hinzufügen/entfernen" dropdown on each card only ever
        // offers options that actually change something - adding to a
        // routine it's already in, or removing from one it isn't in,
        // would both be no-ops the visitor can't make sense of.
        $routineIdsByExerciseId = [];
        foreach ($visitorRoutines as $routine) {
            foreach ($routine->getItems() as $item) {
                $routineIdsByExerciseId[$item->getExercise()->getId()][] = $routine->getId();
            }
        }

        // Grouped by ExerciseGroup for the "Aktiv" tab's own display, so a
        // visitor with many active exercises gets the same Theorie/Praxis/
        // custom-group structure they already set up for the exercises
        // themselves, instead of one long undifferentiated grid - the flat
        // $active list stays as the count/empty-check (and drag-source)
        // data, unchanged for every other caller of this value.
        $activeByGroup = [];
        foreach ($visitorGroups as $group) {
            $activeByGroup[$group->getId()] = ['group' => $group, 'entries' => []];
        }

        $active = [];
        $deactivated = [];
        $archived = [];
        foreach ($visitorId !== '' ? $exercises->forVisitor($visitorId) : [] as $exercise) {
            $currentVersion = $versions->currentFor($exercise, $today);
            if ($currentVersion === null) {
                continue;
            }

            $entry = ['exercise' => $exercise, 'version' => $currentVersion, 'resources' => $resources->forExercise($exercise)];
            if ($exercise->isActiveOn($today)) {
                $active[] = $entry;
                $groupId = $currentVersion->getGroup()?->getId();
                if ($groupId !== null && isset($activeByGroup[$groupId])) {
                    $activeByGroup[$groupId]['entries'][] = $entry;
                }
            } elseif ($exercise->isDeactivatedOn($today)) {
                $deactivated[] = $entry;
            } else {
                $archived[] = $entry;
            }
        }

        foreach ($activeByGroup as $groupId => $bucket) {
            usort($activeByGroup[$groupId]['entries'], static fn (array $a, array $b): int => $a['version']->getTitle() <=> $b['version']->getTitle());
        }
        $activeByGroup = array_values(array_filter($activeByGroup, static fn (array $bucket): bool => $bucket['entries'] !== []));

        return $this->render('diary/manage.html.twig', [
            'activeExercises' => $active,
            'activeExercisesByGroup' => $activeByGroup,
            'deactivatedExercises' => $deactivated,
            'archivedExercises' => $archived,
            'groups' => $visitorGroups,
            'routines' => $visitorRoutines,
            'routineIdsByExerciseId' => $routineIdsByExerciseId,
            'rhythms' => ExerciseVersion::RHYTHMS,
            'csrfIntention' => self::CSRF_INTENTION,
        ]);
    }

    #[Route('/gruppen', name: 'diary_groups', methods: ['GET'])]
    public function groupsManage(Request $request, ExerciseGroupRepository $groups): Response
    {
        $visitorId = $this->requireVisitorId($request);

        return $this->render('diary/groups.html.twig', [
            'groups' => $visitorId !== '' ? $groups->forVisitor($visitorId) : [],
            // The two system groups (Theorie/Praxis) don't count against the
            // cap - only custom groups do, same rule addGroup() enforces.
            'customGroupCount' => $visitorId !== '' ? $groups->countCustomForVisitor($visitorId) : 0,
            'maxGroups' => ExerciseGroupRepository::MAX_GROUPS_PER_VISITOR,
            'groupNameMaxLength' => self::GROUP_NAME_MAX_LENGTH,
            'csrfIntention' => self::CSRF_INTENTION,
        ]);
    }

    #[Route('/gruppen/hinzufuegen', name: 'diary_group_add', methods: ['POST'])]
    public function addGroup(Request $request, ExerciseGroupRepository $groups, EntityManagerInterface $em): Response
    {
        $this->assertValidCsrf($request);
        $visitorId = $this->requireVisitorId($request);
        $name = mb_substr(trim((string) $request->request->get('name')), 0, self::GROUP_NAME_MAX_LENGTH);

        if ($visitorId !== '' && $name !== '') {
            if ($this->groupProvisioner->isReservedLabel($name)) {
                $this->addFlash('frame_toast', 'diary.groups.reserved_name');
            } else {
                $customCount = $groups->countCustomForVisitor($visitorId);
                if ($customCount < ExerciseGroupRepository::MAX_GROUPS_PER_VISITOR) {
                    $em->persist(new ExerciseGroup($visitorId, $name, $groups->countForVisitor($visitorId)));
                    $em->flush();
                }
            }
        }

        return $this->redirectToRoute('diary_groups');
    }

    #[Route('/gruppen/{id}/umbenennen', name: 'diary_group_rename', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function renameGroup(int $id, Request $request, ExerciseGroupRepository $groups, EntityManagerInterface $em): Response
    {
        $this->assertValidCsrf($request);
        $group = $groups->findForVisitor($id, $this->requireVisitorId($request));
        $name = mb_substr(trim((string) $request->request->get('name')), 0, self::GROUP_NAME_MAX_LENGTH);

        if ($group !== null && $name !== '') {
            if ($this->groupProvisioner->isReservedLabel($name, $group->getKind())) {
                $this->addFlash('frame_toast', 'diary.groups.reserved_name');
            } else {
                $group->rename($name);
                $em->flush();
            }
        }

        return $this->redirectToRoute('diary_groups');
    }

    #[Route('/gruppen/{id}/verschieben', name: 'diary_group_move', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function moveGroup(int $id, Request $request, ExerciseGroupRepository $groups, EntityManagerInterface $em): Response
    {
        $this->assertValidCsrf($request);
        $visitorId = $this->requireVisitorId($request);
        $group = $groups->findForVisitor($id, $visitorId);
        $direction = (string) $request->request->get('direction');

        if ($group !== null && in_array($direction, ['up', 'down'], true)) {
            $all = $groups->forVisitor($visitorId);
            $index = array_search($group, $all, true);
            $swapWith = $direction === 'up' ? $index - 1 : $index + 1;

            if ($index !== false && $swapWith >= 0 && $swapWith < count($all)) {
                $a = $all[$index];
                $b = $all[$swapWith];
                $aSortIndex = $a->getSortIndex();
                $a->moveTo($b->getSortIndex());
                $b->moveTo($aSortIndex);
                $em->flush();
            }
        }

        return $this->redirectToRoute('diary_groups');
    }

    #[Route('/gruppen/{id}/entfernen', name: 'diary_group_remove', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function removeGroup(
        int $id,
        Request $request,
        ExerciseGroupRepository $groups,
        ExerciseVersionRepository $versions,
        ExerciseResourceRepository $resources,
        EntityManagerInterface $em,
    ): Response {
        $this->assertValidCsrf($request);
        $visitorId = $this->requireVisitorId($request);
        $group = $groups->findForVisitor($id, $visitorId);

        if ($group !== null) {
            // "Keine Gruppe" isn't a state an exercise can fall back to, so
            // every exercise currently in this group gets reassigned to its
            // Theorie/Praxis system group instead - never left dangling.
            $affected = $versions->forGroup($group);
            $isToolLinked = array_map(
                fn (ExerciseVersion $v): bool => $this->hasInternalToolResource($resources->forExercise($v->getExercise())),
                $affected,
            );

            // Remove (and flush) first so the fallback lookup below can never
            // resolve back to the very group being deleted - relevant when
            // deleting a system group itself, which just gets recreated.
            $em->remove($group);
            $em->flush();

            foreach ($affected as $index => $version) {
                $version->reassignGroup($this->groupProvisioner->systemGroupFor($visitorId, $isToolLinked[$index]));
            }
            $em->flush();
            $this->addFlash('frame_toast', 'diary.groups.remove_flash');
        }

        return $this->redirectToRoute('diary_groups');
    }

    #[Route('/hinzufuegen', name: 'diary_add_form', methods: ['GET'])]
    public function addForm(): Response
    {
        return $this->render('diary/add.html.twig', [
            'suggestions' => $this->suggestions->all(),
            'csrfIntention' => self::CSRF_INTENTION,
        ]);
    }

    #[Route('/hinzufuegen', name: 'diary_add', methods: ['POST'])]
    public function add(Request $request, ExerciseGroupRepository $groups, RoutineRepository $routines, EntityManagerInterface $em): Response
    {
        $this->assertValidCsrf($request);
        $visitorId = $this->requireVisitorId($request);
        if ($visitorId === '') {
            return $this->redirectToRoute('diary_add_form');
        }

        $input = $this->readExerciseInput($request, $groups, $visitorId);
        if ($input['title'] === '') {
            return $this->redirectToRoute('diary_add_form');
        }

        // The routine editor's own quick-add box (just a title) must land
        // the new exercise in *that* routine specifically, not whichever
        // one happens to be active - see RoutineProvisioner::appendToRoutine().
        $returnTo = $request->request->get('return_to');
        $targetRoutine = $returnTo === 'routine_edit'
            ? $routines->findForVisitor($request->request->getInt('return_to_id'), $visitorId)
            : null;

        $resourceInputs = $this->readResourceInput($request);
        $resourceInputs = array_merge($resourceInputs, $this->extraResourcesFromNote($input['note'], $resourceInputs));
        $group = $input['group'] ?? $this->groupProvisioner->systemGroupFor($visitorId, $this->hasInternalToolInput($resourceInputs));

        $exercise = new Exercise($visitorId);
        $exercise->applyNote($input['note']);
        $em->persist($exercise);
        $em->persist(new ExerciseVersion(
            $exercise,
            $input['title'],
            $group,
            $input['targetMinutes'],
            $input['rhythm'],
            $input['repeatCount'],
            new \DateTimeImmutable('today'),
        ));

        foreach ($resourceInputs as $sortIndex => $resource) {
            $em->persist($this->buildResource($exercise, $sortIndex, $resource));
        }

        if ($targetRoutine !== null) {
            $this->routineProvisioner->appendToRoutine($targetRoutine, $exercise);
        } else {
            $this->routineProvisioner->appendToActiveRoutine($visitorId, $exercise);
        }

        $em->flush();

        if ($targetRoutine !== null) {
            $this->addFlash('success', 'routine.form.quick_add_flash');

            return $this->redirectToRoute('routine_edit_form', ['id' => $targetRoutine->getId()]);
        }

        // The manage page's own quick-add box (just a title, same defaults
        // as a bare custom title here) wants to stay on the list it was
        // typed from instead - everything else (the dedicated add page's
        // suggestion chips and custom-title form) still always continues
        // into "configure" next, same as before.
        if ($returnTo === 'diary_manage') {
            $this->addFlash('frame_toast', 'diary.manage.add_flash');

            return $this->redirectToRoute('diary_manage');
        }

        return $this->redirectToRoute('diary_setup', ['id' => $exercise->getId()]);
    }

    #[Route('/{id}/einrichten', name: 'diary_setup', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function setup(
        int $id,
        Request $request,
        ExerciseRepository $exercises,
        ExerciseVersionRepository $versions,
        ExerciseResourceRepository $resources,
        ExerciseGroupRepository $groups,
    ): Response {
        $visitorId = $this->requireVisitorId($request);
        $exercise = $exercises->findForVisitor($id, $visitorId);
        $currentVersion = $exercise !== null ? $versions->currentFor($exercise, new \DateTimeImmutable('today')) : null;
        if ($exercise === null || $currentVersion === null) {
            return $this->redirectToRoute('diary_index');
        }

        $target = $this->returnRoute->resolve($request->query->get('return_route'), $request->query->get('return_route_id'));

        return $this->render('diary/setup.html.twig', [
            'exercise' => $exercise,
            'version' => $currentVersion,
            'resources' => $resources->forExercise($exercise),
            'groups' => $groups->forVisitor($visitorId),
            'tools' => $this->tools->all(),
            'rhythms' => ExerciseVersion::RHYTHMS,
            'csrfIntention' => self::CSRF_INTENTION,
            'returnRoute' => $target['route'] ?? null,
            'returnRouteId' => $target['id'] ?? null,
        ]);
    }

    #[Route('/{id}/bearbeiten', name: 'diary_edit', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function edit(
        int $id,
        Request $request,
        ExerciseRepository $exercises,
        ExerciseVersionRepository $versions,
        ExerciseResourceRepository $resources,
        ExerciseGroupRepository $groups,
        EntityManagerInterface $em,
    ): Response {
        $this->assertValidCsrf($request);
        $visitorId = $this->requireVisitorId($request);
        $exercise = $exercises->findForVisitor($id, $visitorId);
        $currentVersion = $exercise !== null ? $versions->currentFor($exercise, new \DateTimeImmutable('today')) : null;
        if ($exercise === null || $currentVersion === null) {
            return $this->redirectToRoute('diary_index');
        }

        $input = $this->readExerciseInput($request, $groups, $visitorId);
        if ($input['title'] === '') {
            return $this->redirectToRoute('diary_index');
        }

        $resourceInputs = $this->readResourceInput($request);
        $resourceInputs = array_merge($resourceInputs, $this->extraResourcesFromNote($input['note'], $resourceInputs));
        $group = $input['group'] ?? $this->groupProvisioner->systemGroupFor($visitorId, $this->hasInternalToolInput($resourceInputs));

        $exercise->applyNote($input['note']);
        $versions->edit(
            $currentVersion,
            $input['title'],
            $group,
            $input['targetMinutes'],
            $input['rhythm'],
            $input['repeatCount'],
            new \DateTimeImmutable('today'),
        );

        foreach ($resources->forExercise($exercise) as $existing) {
            $em->remove($existing);
        }
        foreach ($resourceInputs as $sortIndex => $resource) {
            $em->persist($this->buildResource($exercise, $sortIndex, $resource));
        }

        $em->flush();

        $this->addFlash('success', 'diary.setup.flash.saved');

        return $this->redirectAfterReturnRoute($request);
    }

    /**
     * Quick-edit for just rhythm/repeat-count/group straight from the manage
     * list (dropdowns, auto-submit on change) - everything else on the
     * version (title, target minutes) stays exactly as it was, unlike the
     * full diary_edit form which replaces the whole version.
     */
    #[Route('/{id}/schnelleinstellung', name: 'diary_quick_edit', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function quickEdit(
        int $id,
        Request $request,
        ExerciseRepository $exercises,
        ExerciseVersionRepository $versions,
        ExerciseGroupRepository $groups,
    ): Response {
        $this->assertValidCsrf($request);
        $visitorId = $this->requireVisitorId($request);
        $exercise = $exercises->findForVisitor($id, $visitorId);
        $currentVersion = $exercise !== null ? $versions->currentFor($exercise, new \DateTimeImmutable('today')) : null;
        if ($exercise === null || $currentVersion === null) {
            return $this->redirectToRoute('diary_manage');
        }

        $groupId = (int) $request->request->get('group_id', 0);
        $group = ($groupId > 0 ? $groups->findForVisitor($groupId, $visitorId) : null) ?? $currentVersion->getGroup();

        $rhythm = (string) $request->request->get('rhythm', $currentVersion->getRepeatRhythm());
        if (!in_array($rhythm, ExerciseVersion::RHYTHMS, true)) {
            $rhythm = $currentVersion->getRepeatRhythm();
        }

        $repeatCount = null;
        if ($rhythm === ExerciseVersion::RHYTHM_WEEKLY) {
            $rawCount = (int) $request->request->get('repeat_count', $currentVersion->getRepeatCount() ?? 1);
            $repeatCount = max(1, min(self::MAX_REPEAT_COUNT, $rawCount > 0 ? $rawCount : 1));
        }

        $versions->edit(
            $currentVersion,
            $currentVersion->getTitle(),
            $group,
            $currentVersion->getTargetMinutes(),
            $rhythm,
            $repeatCount,
            new \DateTimeImmutable('today'),
        );

        return $this->redirectToRoute('diary_manage');
    }

    #[Route('/{id}/archivieren', name: 'diary_archive', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function archive(int $id, Request $request, ExerciseRepository $exercises, EntityManagerInterface $em): Response
    {
        $this->assertValidCsrf($request);
        $exercise = $exercises->findForVisitor($id, $this->requireVisitorId($request));
        if ($exercise !== null) {
            $exercise->archive(new \DateTimeImmutable('today'));
            $em->flush();
        }

        return $this->redirectToRoute('diary_manage');
    }

    #[Route('/{id}/reaktivieren', name: 'diary_reactivate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reactivate(int $id, Request $request, ExerciseRepository $exercises, EntityManagerInterface $em): Response
    {
        $this->assertValidCsrf($request);
        $exercise = $exercises->findForVisitor($id, $this->requireVisitorId($request));
        if ($exercise !== null) {
            $exercise->reactivate();
            $em->flush();
            $this->addFlash('frame_toast', 'diary.archive.reactivate_flash');
        }

        return $this->redirectToRoute('diary_manage');
    }

    #[Route('/{id}/reaktivieren-deaktiviert', name: 'diary_reactivate_from_deactivation', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reactivateFromDeactivation(int $id, Request $request, ExerciseRepository $exercises, EntityManagerInterface $em): Response
    {
        $this->assertValidCsrf($request);
        $exercise = $exercises->findForVisitor($id, $this->requireVisitorId($request));
        if ($exercise !== null) {
            $exercise->reactivateFromStaleness(new \DateTimeImmutable('today'));
            $em->flush();
            $this->addFlash('frame_toast', 'diary.deactivate.reactivate_flash');
        }

        return $this->redirectToRoute('diary_manage');
    }

    #[Route('/{id}/priorisieren', name: 'diary_toggle_priority', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function togglePriority(int $id, Request $request, ExerciseRepository $exercises, EntityManagerInterface $em): Response
    {
        $this->assertValidCsrf($request);
        $exercise = $exercises->findForVisitor($id, $this->requireVisitorId($request));
        if ($exercise !== null) {
            $exercise->togglePriority();
            $em->flush();
        }

        return $this->redirectToRoute('diary_setup', ['id' => $id]);
    }

    #[Route('/{id}/loeschen', name: 'diary_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $request, ExerciseRepository $exercises, EntityManagerInterface $em): Response
    {
        $this->assertValidCsrf($request);
        $exercise = $exercises->findForVisitor($id, $this->requireVisitorId($request));
        if ($exercise !== null) {
            // exercise_version/exercise_resource/practice_session.exercise_id
            // are all ON DELETE CASCADE - this removes the whole history too.
            $em->remove($exercise);
            $em->flush();
            $this->addFlash('frame_toast', 'diary.item.delete_flash');
        }

        return $this->redirectToRoute('diary_manage');
    }

    #[Route('/{id}/abhaken', name: 'diary_mark_done', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function markDone(
        int $id,
        Request $request,
        ExerciseRepository $exercises,
        ExerciseVersionRepository $versions,
        SessionRecorder $sessionRecorder,
    ): Response {
        $this->assertValidCsrf($request);
        $visitorId = $this->requireVisitorId($request);
        $exercise = $exercises->findForVisitor($id, $visitorId);
        if ($exercise !== null) {
            $version = $versions->currentFor($exercise, new \DateTimeImmutable('today'));
            $sessionRecorder->completeManually($visitorId, $exercise, $version?->getTargetMinutes());
        }

        // Marking an exercise done from a Routine's own "starten" page
        // should keep you there, not bounce you to Heute - the exact same
        // partial is shared between both pages (see _exercise_row.html.twig).
        return $this->redirectAfterReturnRoute($request);
    }

    /**
     * Today only, by design - like the rest of the diary ("Änderungen ...
     * vergangene Tage bleiben unverändert"), a past day's note is a fixed
     * historical record once the day is over, not something to revise
     * later from the history view.
     */
    #[Route('/notiz', name: 'diary_note_save', methods: ['POST'])]
    public function saveNote(Request $request, DayNoteRepository $dayNotes, EntityManagerInterface $em): Response
    {
        $this->assertValidCsrf($request);
        $visitorId = $this->requireVisitorId($request);
        $today = new \DateTimeImmutable('today');
        $note = mb_substr(trim((string) $request->request->get('note')), 0, self::DAY_NOTE_MAX_LENGTH);

        if ($visitorId !== '') {
            $existing = $dayNotes->forVisitorOnDate($visitorId, $today);
            if ($note === '') {
                if ($existing !== null) {
                    $em->remove($existing);
                    $em->flush();
                }
            } elseif ($existing !== null) {
                $existing->setNote($note);
                $em->flush();
                $this->addFlash('success', 'diary.day_note.saved_flash');
            } else {
                $em->persist(new DayNote($visitorId, $today, $note));
                $em->flush();
                $this->addFlash('success', 'diary.day_note.saved_flash');
            }
        }

        return $this->redirectToRoute('diary_index');
    }

    /**
     * A link pasted into the note is enough on its own - it doesn't also
     * need to be manually re-entered as a resource. Skips any URL already
     * present among the explicitly submitted resources.
     *
     * @param list<array{type: string, toolId: ?string, url: ?string}> $existing
     * @return list<array{type: string, toolId: ?string, url: ?string}>
     */
    private function extraResourcesFromNote(?string $note, array $existing): array
    {
        $existingUrls = array_column($existing, 'url');

        $extra = [];
        foreach (NoteLinkExtractor::extract($note) as $url) {
            if (mb_strlen($url) <= self::MAX_EXTERNAL_URL_LENGTH && !in_array($url, $existingUrls, true)) {
                $extra[] = ['type' => ExerciseResource::TYPE_EXTERNAL_LINK, 'toolId' => null, 'url' => $url];
            }
        }

        return $extra;
    }

    /**
     * @param list<array{type: string, toolId: ?string, url: ?string}> $resourceInputs
     */
    private function hasInternalToolInput(array $resourceInputs): bool
    {
        foreach ($resourceInputs as $resource) {
            if ($resource['type'] === ExerciseResource::TYPE_INTERNAL_TOOL) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param ExerciseResource[] $resources
     */
    private function hasInternalToolResource(array $resources): bool
    {
        foreach ($resources as $resource) {
            if ($resource->isInternalTool()) {
                return true;
            }
        }

        return false;
    }

    private function requireVisitorId(Request $request): string
    {
        $v = $request->attributes->get('visitorId');

        return is_string($v) ? $v : '';
    }

    private function streakGraceDays(): int
    {
        $user = $this->getUser();

        return $user instanceof User ? $user->getStreakGraceDays() : HistoryStatsBuilder::DEFAULT_GRACE_DAYS;
    }

    /**
     * Reads the ?datum=YYYY-MM-DD paging param, clamped to never exceed
     * today - future days have no checklist yet.
     */
    private function readViewDate(Request $request, \DateTimeImmutable $today): \DateTimeImmutable
    {
        $raw = (string) $request->query->get('datum');
        if ($raw !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', $raw);
            if ($parsed !== false) {
                $parsed = $parsed->setTime(0, 0);
                if ($parsed <= $today) {
                    return $parsed;
                }
            }
        }

        return $today;
    }

    private function assertValidCsrf(Request $request): void
    {
        $token = (string) $request->request->get('_token');
        if (!$this->isCsrfTokenValid(self::CSRF_INTENTION, $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    private function redirectAfterReturnRoute(Request $request): Response
    {
        $target = $this->returnRoute->resolveFromRequestBody($request);

        return $target !== null
            ? $this->redirectToRoute($target['route'], ['id' => $target['id']])
            : $this->redirectToRoute('diary_index');
    }

    /**
     * @return array{title: string, note: ?string, group: ?ExerciseGroup, targetMinutes: ?int, rhythm: string, repeatCount: ?int}
     */
    private function readExerciseInput(Request $request, ExerciseGroupRepository $groups, string $visitorId): array
    {
        $title = mb_substr(trim((string) $request->request->get('title')), 0, self::TITLE_MAX_LENGTH);
        $note = mb_substr(trim((string) $request->request->get('note')), 0, self::NOTE_MAX_LENGTH);

        $groupId = (int) $request->request->get('group_id', 0);
        $group = $groupId > 0 ? $groups->findForVisitor($groupId, $visitorId) : null;

        $rhythm = (string) $request->request->get('rhythm');
        if (!in_array($rhythm, ExerciseVersion::RHYTHMS, true)) {
            $rhythm = ExerciseVersion::RHYTHM_NONE;
        }

        $targetMinutes = null;
        $rawMinutes = (int) $request->request->get('target_minutes', 0);
        if ($rawMinutes > 0) {
            $targetMinutes = max(1, min(self::MAX_MINUTES, $rawMinutes));
        }

        $repeatCount = null;
        if ($rhythm === ExerciseVersion::RHYTHM_WEEKLY) {
            $rawCount = (int) $request->request->get('repeat_count', 0);
            $repeatCount = max(1, min(self::MAX_REPEAT_COUNT, $rawCount > 0 ? $rawCount : 1));
        }

        return [
            'title' => $title,
            'note' => $note !== '' ? $note : null,
            'group' => $group,
            'targetMinutes' => $targetMinutes,
            'rhythm' => $rhythm,
            'repeatCount' => $repeatCount,
        ];
    }

    /**
     * Reads parallel resource_type[]/resource_tool_id[]/resource_url[]
     * arrays (one entry per resource row in the form) rather than a nested
     * resources[N][...] shape - simpler to grow/shrink client-side.
     *
     * @return list<array{type: string, toolId: ?string, url: ?string}>
     */
    private function readResourceInput(Request $request): array
    {
        $rows = [];
        $types = $request->request->all('resource_type');
        $toolIds = $request->request->all('resource_tool_id');
        $urls = $request->request->all('resource_url');

        foreach ($types as $index => $type) {
            if ($type === ExerciseResource::TYPE_INTERNAL_TOOL) {
                $toolId = (string) ($toolIds[$index] ?? '');
                if ($toolId !== '' && $this->isKnownTool($toolId)) {
                    $rows[] = ['type' => $type, 'toolId' => $toolId, 'url' => null];
                }
            } elseif ($type === ExerciseResource::TYPE_EXTERNAL_LINK) {
                $url = trim((string) ($urls[$index] ?? ''));
                if (str_starts_with($url, 'https://') && mb_strlen($url) <= self::MAX_EXTERNAL_URL_LENGTH) {
                    $rows[] = ['type' => $type, 'toolId' => null, 'url' => $url];
                }
            }
        }

        return $rows;
    }

    /**
     * @param array{type: string, toolId: ?string, url: ?string} $resource
     */
    private function buildResource(Exercise $exercise, int $sortIndex, array $resource): ExerciseResource
    {
        if ($resource['type'] === ExerciseResource::TYPE_INTERNAL_TOOL) {
            return ExerciseResource::internalTool($exercise, $sortIndex, $resource['toolId']);
        }

        // Best-effort title lookup so the resource button can show "Reckless
        // Love - Bethel Music" instead of the raw URL, the same way a
        // browser bookmark shows a page's <title> on hover - never blocks
        // saving if YouTube is slow/unreachable (see YouTubeTitleFetcher).
        $videoId = YouTubeUrlParser::videoId($resource['url']);
        $title = $videoId !== null ? $this->youtubeTitleFetcher->fetch($videoId) : null;

        return ExerciseResource::externalLink($exercise, $sortIndex, $resource['url'], title: $title);
    }

    private function isKnownTool(string $id): bool
    {
        try {
            $this->tools->get($id);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }
}
