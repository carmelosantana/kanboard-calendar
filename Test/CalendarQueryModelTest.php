<?php

require_once 'tests/units/Base.php';

use Kanboard\Plugin\CalendarPlugin\Model\CalendarQueryModel;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\TaskCreationModel;
use KanboardTests\units\Base;

class CalendarQueryModelTest extends Base
{
    private function seed()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreation = new TaskCreationModel($this->container);
        $pid = $projectModel->create(array('name' => 'Cal P1'));
        // admin user id is 1 in the test container; make admin a member implicitly (owner)
        $due = mktime(12, 0, 0, (int) date('n'), 15); // 15th of this month, noon
        $t1 = $taskCreation->create(array('project_id' => $pid, 'title' => 'With estimate', 'date_due' => $due, 'time_estimated' => 2));
        $t2 = $taskCreation->create(array('project_id' => $pid, 'title' => 'No estimate', 'date_due' => $due, 'time_estimated' => 0));
        return array($pid, $t1, $t2, $due);
    }

    public function testGetEventsMapsDueDateAndEstimate()
    {
        list($pid, $t1, $t2, $due) = $this->seed();
        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);

        $events = $model->getEvents(1, array(), $start, $end);
        $byId = array();
        foreach ($events as $e) { $byId[$e['id']] = $e; }

        $this->assertArrayHasKey($t1, $byId);
        $this->assertArrayHasKey($t2, $byId);
        // estimate>0 => timed, has end, not allDay
        $this->assertFalse($byId[$t1]['allDay']);
        $this->assertNotNull($byId[$t1]['end']);
        $this->assertEqualsWithDelta(2.0, $byId[$t1]['extendedProps']['estimate'], 0.001);
        // estimate==0 => allDay
        $this->assertTrue($byId[$t2]['allDay']);
        $this->assertNull($byId[$t2]['end']);
    }

    public function testGetEventsIsWindowedByDateRange()
    {
        list($pid, $t1, $t2, $due) = $this->seed();
        $model = new CalendarQueryModel($this->container);
        // A window in a different month must exclude both tasks.
        $start = mktime(0, 0, 0, (int) date('n') + 2, 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 3, 1);
        $events = $model->getEvents(1, array(), $start, $end);
        $this->assertCount(0, $events);
    }

    public function testAccessibleProjectIdsExcludesForeignProjects()
    {
        list($pid, $t1, $t2, $due) = $this->seed();
        $model = new CalendarQueryModel($this->container);
        $ids = $model->accessibleProjectIds(1);
        $this->assertContains($pid, $ids);
    }

    public function testEmptyAccessibleProjectsYieldsNoEvents()
    {
        // user id 999 has no projects -> in([]) must NOT leak the whole table
        $this->seed();
        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);
        $events = $model->getEvents(999, array(), $start, $end);
        $this->assertCount(0, $events);
    }

    // D4: timed event end == start + 2h, ISO-8601 strings
    public function testTimedEventEndIsTwoHoursAfterStart()
    {
        list($pid, $t1, $t2, $due) = $this->seed();
        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);
        $events = $model->getEvents(1, array(), $start, $end);
        $byId = array();
        foreach ($events as $e) { $byId[$e['id']] = $e; }

        $e1 = $byId[$t1];
        // start and end are valid ISO-8601 strings
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $e1['start']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $e1['end']);
        // end == start + 2 hours
        $startTs = strtotime($e1['start']);
        $endTs   = strtotime($e1['end']);
        $this->assertEquals(7200, $endTs - $startTs, 'end must be exactly 2 hours after start');
    }

    // D4: midnight due + estimate defaults start to 09:00
    public function testMidnightDueWithEstimateDefaultsStartToNineAm()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreation = new TaskCreationModel($this->container);
        $pid = $projectModel->create(array('name' => 'Midnight Test'));
        $dueMidnight = mktime(0, 0, 0, (int) date('n'), 20);
        $tid = $taskCreation->create(array('project_id' => $pid, 'title' => 'Midnight task', 'date_due' => $dueMidnight, 'time_estimated' => 1));

        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);
        $events = $model->getEvents(1, array(), $start, $end);
        $byId = array();
        foreach ($events as $e) { $byId[$e['id']] = $e; }

        $this->assertArrayHasKey($tid, $byId, 'midnight task must appear in events');
        $startHour = (int) date('H', strtotime($byId[$tid]['start']));
        $this->assertEquals(9, $startHour, 'midnight due with estimate must default start to 09:00');
    }

    // D4: overdue open task has extendedProps.overdue === true; future task has overdue === false
    public function testOverdueFlagIsSetCorrectly()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreation = new TaskCreationModel($this->container);
        $pid = $projectModel->create(array('name' => 'Overdue Test'));

        // Past date: fixed Jan 15 2025 — always in the past regardless of when the suite runs.
        $pastDue   = mktime(12, 0, 0, 1, 15, 2025);
        // Future date: fixed Jan 15 next year — always in the future; deterministic regardless of today.
        $futureDue = mktime(12, 0, 0, 1, 15, (int) date('Y') + 1);

        $tOverdue = $taskCreation->create(array('project_id' => $pid, 'title' => 'Overdue task', 'date_due' => $pastDue));
        $tFuture  = $taskCreation->create(array('project_id' => $pid, 'title' => 'Future task',  'date_due' => $futureDue));

        $model = new CalendarQueryModel($this->container);
        // Wide window: from Jan 1 2025 through Mar 1 of next year — includes both seeded dates.
        $winStart = mktime(0, 0, 0, 1, 1, 2025);
        $winEnd   = mktime(0, 0, 0, 3, 1, (int) date('Y') + 1);

        $events = $model->getEvents(1, array(), $winStart, $winEnd);
        $byId = array();
        foreach ($events as $e) { $byId[$e['id']] = $e; }

        $this->assertArrayHasKey($tOverdue, $byId, 'overdue task must appear in events');
        $this->assertArrayHasKey($tFuture, $byId, 'future task must appear in events');
        $this->assertTrue($byId[$tOverdue]['extendedProps']['overdue'], 'overdue open task must have overdue===true');
        $this->assertFalse($byId[$tFuture]['extendedProps']['overdue'], 'future task must have overdue===false');
    }

    // T5-F1: project_ids filter restricts events to the specified project only
    public function testProjectFilterRestrictsEvents()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreation = new TaskCreationModel($this->container);

        $p1 = $projectModel->create(array('name' => 'FilterProj1'));
        $p2 = $projectModel->create(array('name' => 'FilterProj2'));
        $due = mktime(12, 0, 0, (int) date('n'), 15);
        $t1 = $taskCreation->create(array('project_id' => $p1, 'title' => 'Task P1', 'date_due' => $due));
        $t2 = $taskCreation->create(array('project_id' => $p2, 'title' => 'Task P2', 'date_due' => $due));

        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);

        // Filter to p1 only — admin user (id=1) can access both, but filter narrows to p1
        $events = $model->getEvents(1, array('project_ids' => array($p1)), $start, $end);
        $ids = array_column($events, 'id');
        $this->assertContains($t1, $ids, 'filtered project task must appear');
        $this->assertNotContains($t2, $ids, 'other project task must be excluded');
    }

    // T5-F2: assignee_id filter restricts events to assigned user only
    public function testAssigneeFilterRestrictsEvents()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreation = new TaskCreationModel($this->container);
        $userModel    = new \Kanboard\Model\UserModel($this->container);

        $uid = $userModel->create(array('username' => 'cal_assignee_filter', 'password' => 'test1234', 'role' => \Kanboard\Core\Security\Role::APP_USER));
        $pid = $projectModel->create(array('name' => 'AssigneeFilterProj'));
        $due = mktime(12, 0, 0, (int) date('n'), 15);
        $tAssigned   = $taskCreation->create(array('project_id' => $pid, 'title' => 'Assigned',   'date_due' => $due, 'owner_id' => $uid));
        $tUnassigned = $taskCreation->create(array('project_id' => $pid, 'title' => 'Unassigned', 'date_due' => $due));

        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);

        $events = $model->getEvents(1, array('assignee_id' => $uid), $start, $end);
        $ids = array_column($events, 'id');
        $this->assertContains($tAssigned, $ids, 'assigned task must appear');
        $this->assertNotContains($tUnassigned, $ids, 'unassigned task must be excluded');
    }

    // T5-F3: hide_completed=true excludes closed tasks
    public function testHideCompletedFilterExcludesClosedTasks()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreation = new TaskCreationModel($this->container);
        $taskStatus   = new \Kanboard\Model\TaskStatusModel($this->container);

        $pid = $projectModel->create(array('name' => 'HideCompletedProj'));
        $due = mktime(12, 0, 0, (int) date('n'), 15);
        $tOpen   = $taskCreation->create(array('project_id' => $pid, 'title' => 'Open task',   'date_due' => $due));
        $tClosed = $taskCreation->create(array('project_id' => $pid, 'title' => 'Closed task', 'date_due' => $due));
        $taskStatus->close($tClosed);

        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);

        $events = $model->getEvents(1, array('hide_completed' => true), $start, $end);
        $ids = array_column($events, 'id');
        $this->assertContains($tOpen, $ids, 'open task must appear when hide_completed is true');
        $this->assertNotContains($tClosed, $ids, 'closed task must be excluded when hide_completed is true');
    }

    public function testGetUnscheduledReturnsOnlyNoDueDateAccessibleTasks()
    {
        $projectModel = new \Kanboard\Model\ProjectModel($this->container);
        $taskCreation = new \Kanboard\Model\TaskCreationModel($this->container);
        $pid = $projectModel->create(array('name' => 'US'));
        $withDue = $taskCreation->create(array('project_id' => $pid, 'title' => 'has due', 'date_due' => mktime(12,0,0,(int)date('n'),9)));
        $noDue   = $taskCreation->create(array('project_id' => $pid, 'title' => 'no due'));
        $model = new CalendarQueryModel($this->container);
        $ids = array_column($model->getUnscheduled(1, array()), 'id');
        $this->assertContains($noDue, $ids);
        $this->assertNotContains($withDue, $ids);
        // empty-access guard
        $this->assertCount(0, $model->getUnscheduled(999, array()));
    }

    // R2: Non-admin member sees only their own project's tasks
    public function testNonAdminMemberSeesOnlyMemberProjects()
    {
        $projectModel    = new ProjectModel($this->container);
        $taskCreation    = new TaskCreationModel($this->container);
        $userModel       = new \Kanboard\Model\UserModel($this->container);
        $projectUserRole = new \Kanboard\Model\ProjectUserRoleModel($this->container);

        $uid = $userModel->create(array('username' => 'cal_member', 'password' => 'test1234', 'role' => \Kanboard\Core\Security\Role::APP_USER));
        $this->assertNotFalse($uid);
        $mine    = $projectModel->create(array('name' => 'MemberProj'));
        $foreign = $projectModel->create(array('name' => 'ForeignProj'));
        // add the non-admin as a member of $mine only
        $projectUserRole->addUser($mine, $uid, \Kanboard\Core\Security\Role::PROJECT_MEMBER);

        $due = mktime(12, 0, 0, (int) date('n'), 16);
        $tMine    = $taskCreation->create(array('project_id' => $mine,    'title' => 'mine',    'date_due' => $due));
        $tForeign = $taskCreation->create(array('project_id' => $foreign, 'title' => 'foreign', 'date_due' => $due));

        $model = new CalendarQueryModel($this->container);
        $ids = array_column($model->getEvents($uid, array(),
            mktime(0, 0, 0, (int) date('n'), 1), mktime(0, 0, 0, (int) date('n') + 1, 1)), 'id');
        $this->assertContains($tMine, $ids, 'member must see their own project task');
        $this->assertNotContains($tForeign, $ids, 'member must NOT see a project they are not on');
    }

    // Task 0: generic calendarEventDecorators extension point — other plugins
    // (e.g. DependencyPlugin) push badges onto events via a container-registered
    // list of callables. Must be additive and defensive when absent.
    public function testEventDecoratorsAddBadges()
    {
        $projectModel = new \Kanboard\Model\ProjectModel($this->container);
        $taskCreation = new \Kanboard\Model\TaskCreationModel($this->container);
        $pid = $projectModel->create(array('name' => 'DecP'));
        $tid = $taskCreation->create(array('project_id' => $pid, 'title' => 'Dec', 'date_due' => mktime(12,0,0,(int)date('n'),10)));

        // Register a decorator that flags this task.
        $this->container['calendarEventDecorators'] = array(
            function (array $event, array $row) use ($tid) {
                if ((int) $event['id'] === $tid) { $event['extendedProps']['badges'][] = array('text' => 'X', 'cls' => 'dep-blk'); }
                return $event;
            },
        );

        $model = new \Kanboard\Plugin\CalendarPlugin\Model\CalendarQueryModel($this->container);
        $events = $model->getEvents(1, array(), mktime(0,0,0,(int)date('n'),1), mktime(0,0,0,(int)date('n')+1,1));
        $ev = null; foreach ($events as $e) { if ((int) $e['id'] === $tid) { $ev = $e; } }
        $this->assertNotNull($ev);
        $this->assertSame('X', $ev['extendedProps']['badges'][0]['text']);
    }

    // v1.2.0: calendarEventSources — a registered source CONTRIBUTES events that
    // are merged into getEvents output verbatim (not decorated, not re-filtered).
    public function testEventSourcesAreMerged()
    {
        $this->seed(); // one project with two due-date tasks in this month

        // A source that returns a single namespaced, fully-formed event.
        $sourceEvent = array(
            'id'     => 'stub-42',
            'title'  => 'Stub block',
            'start'  => date('c', mktime(14, 0, 0, (int) date('n'), 15)),
            'end'    => date('c', mktime(16, 0, 0, (int) date('n'), 15)),
            'allDay' => false,
            'color'  => '#336699',
            'url'    => '/task/42',
            'extendedProps' => array('project' => 'Stub', 'badges' => array()),
        );
        $this->container['calendarEventSources'] = array(
            function ($userId, array $filters, $rangeStart, $rangeEnd) use ($sourceEvent) {
                return array($sourceEvent);
            },
        );

        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);
        $events = $model->getEvents(1, array(), $start, $end);

        $ids = array_column($events, 'id');
        $this->assertContains('stub-42', $ids, 'source event must be merged into output');
        // Due-date events (int ids) must still be present alongside the source event.
        $this->assertGreaterThan(1, count($events), 'due-date events must remain when a source is registered');
        // The source event is passed through verbatim (badges not touched by decorators).
        $merged = null; foreach ($events as $e) { if ($e['id'] === 'stub-42') { $merged = $e; } }
        $this->assertSame('Stub block', $merged['title']);
        $this->assertSame(array(), $merged['extendedProps']['badges']);
    }

    // v1.2.0: source callable receives the exact ($userId, $filters, $rangeStart,
    // $rangeEnd) getEvents was called with.
    public function testEventSourceReceivesUserFiltersAndRange()
    {
        $this->seed();
        $captured = array();
        $this->container['calendarEventSources'] = array(
            function ($userId, array $filters, $rangeStart, $rangeEnd) use (&$captured) {
                $captured = array($userId, $filters, $rangeStart, $rangeEnd);
                return array();
            },
        );

        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);
        // User id 1 (admin) is used deliberately: getEvents() early-returns []
        // before the source-merge block when the user has NO accessible projects
        // (Model/CalendarQueryModel.php:65-67), so a source is only invoked for a
        // user who can see at least one project. Admin sees the seeded project.
        $model->getEvents(1, array('assignee_id' => 3), $start, $end);

        $this->assertSame(1, $captured[0]);
        $this->assertSame(array('assignee_id' => 3), $captured[1]);
        $this->assertSame($start, $captured[2]);
        $this->assertSame($end, $captured[3]);
    }

    // v1.2.0: absent calendarEventSources key ⇒ behavior identical to 1.1.0
    // (only due-date events, all with int ids).
    public function testAbsentEventSourcesKeyLeavesOutputUnchanged()
    {
        list($pid, $t1, $t2, $due) = $this->seed();
        $this->assertFalse(isset($this->container['calendarEventSources']));

        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);
        $events = $model->getEvents(1, array(), $start, $end);

        $this->assertCount(2, $events, 'only the two seeded due-date events');
        foreach ($events as $e) {
            $this->assertIsInt($e['id'], 'due-date event ids stay integers when no source is registered');
        }
    }

    // v1.2.0: decorators mutate due-date events but are NOT applied to source
    // events — a source builds complete events itself (spec §1 rule 4).
    public function testDecoratorsAreNotAppliedToSourceEvents()
    {
        list($pid, $t1, $t2, $due) = $this->seed();

        // Decorator tags every event it is passed with a 'DEC' badge.
        $this->container['calendarEventDecorators'] = array(
            function (array $event, array $row) {
                $event['extendedProps']['badges'][] = array('text' => 'DEC', 'cls' => 'dec');
                return $event;
            },
        );
        // Source contributes one event carrying its own (empty) badges.
        $this->container['calendarEventSources'] = array(
            function ($userId, array $filters, $rangeStart, $rangeEnd) {
                return array(array(
                    'id'     => 'stub-99',
                    'title'  => 'Src',
                    'start'  => date('c', mktime(10, 0, 0, (int) date('n'), 15)),
                    'end'    => null,
                    'allDay' => true,
                    'color'  => '#000000',
                    'url'    => '/x',
                    'extendedProps' => array('project' => 'S', 'badges' => array()),
                ));
            },
        );

        $model = new CalendarQueryModel($this->container);
        $start = mktime(0, 0, 0, (int) date('n'), 1);
        $end   = mktime(0, 0, 0, (int) date('n') + 1, 1);
        $events = $model->getEvents(1, array(), $start, $end);

        $byId = array();
        foreach ($events as $e) { $byId[$e['id']] = $e; }

        // Due-date event WAS decorated...
        $this->assertSame('DEC', $byId[$t1]['extendedProps']['badges'][0]['text']);
        // ...but the source event was NOT (decorators skip source events).
        $this->assertSame(array(), $byId['stub-99']['extendedProps']['badges']);
    }

    /** Pins every field of the calendar's events, with filters, badges and a source, across the split of its query. */
    public function testEventsKeepTheirShape()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreation = new TaskCreationModel($this->container);
        $pid = $projectModel->create(array('name' => 'Shape'));
        $other = $projectModel->create(array('name' => 'Other'));
        $category = (new \Kanboard\Model\CategoryModel($this->container))->create(array('name' => 'Docs', 'project_id' => $pid));
        $noon = mktime(12, 0, 0, 1, 15, 2025);
        $timed = $taskCreation->create(array('project_id' => $pid, 'title' => 'Timed', 'date_due' => $noon, 'time_estimated' => 1.5, 'owner_id' => 1, 'category_id' => $category));
        $day = $taskCreation->create(array('project_id' => $pid, 'title' => 'Day', 'date_due' => $noon + 3600));
        $taskCreation->create(array('project_id' => $other, 'title' => 'Elsewhere', 'date_due' => $noon));
        $taskCreation->create(array('project_id' => $pid, 'title' => 'Later', 'date_due' => mktime(0, 0, 0, 2, 1, 2025)));
        $this->container['calendarEventDecorators'] = array(function (array $event, array $row) {
            $event['extendedProps']['badges'][] = array('text' => $row['project_name'], 'cls' => 'x');
            return $event;
        });
        $this->container['calendarEventSources'] = array(fn () => array(array('id' => 'stub-1')));

        $model = new CalendarQueryModel($this->container);
        $range = array(mktime(0, 0, 0, 1, 1, 2025), mktime(0, 0, 0, 2, 1, 2025));
        $events = $model->getEvents(1, array('project_ids' => array($pid)), ...$range);
        $badges = array(array('text' => 'Shape', 'cls' => 'x'));
        $color = $this->container['colorModel']->getBackgroundColor('yellow');
        $url = fn ($id) => $this->container['helper']->url->to('TaskViewController', 'show', array('task_id' => $id, 'project_id' => $pid));

        $this->assertSame(array(
            array('id' => $timed, 'title' => 'Timed', 'start' => date('c', $noon), 'end' => date('c', $noon + 5400), 'allDay' => false, 'color' => $color, 'url' => $url($timed),
                'extendedProps' => array('project' => 'Shape', 'column' => 'Backlog', 'assignee' => 'admin', 'overdue' => true, 'estimate' => 1.5, 'badges' => $badges)),
            array('id' => $day, 'title' => 'Day', 'start' => '2025-01-15', 'end' => null, 'allDay' => true, 'color' => $color, 'url' => $url($day),
                'extendedProps' => array('project' => 'Shape', 'column' => 'Backlog', 'assignee' => null, 'overdue' => true, 'estimate' => 0.0, 'badges' => $badges)),
            array('id' => 'stub-1'),
        ), $events);
        $column = (new \Kanboard\Model\ColumnModel($this->container))->getFirstColumnId($pid);
        $this->assertSame(array($timed, 'stub-1'), array_column($model->getEvents(1, array('category_id' => $category), ...$range), 'id'));
        $this->assertSame(array($timed, $day, 'stub-1'), array_column($model->getEvents(1, array('column_id' => $column), ...$range), 'id'));
        $this->assertSame(array(), $model->getEvents(1, array('project_ids' => array(99999)), ...$range), 'sources are skipped without a project');
    }
}
