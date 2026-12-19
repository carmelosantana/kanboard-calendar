<?php

require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\CalendarPlugin\Model\CalendarQueryModel;
use Kanboard\Plugin\CalendarPlugin\Model\McpAgenda;
use KanboardTests\units\Base;

/** The MCP agenda tool, called as McpServer calls it. */
class McpAgendaTest extends Base
{
    private int $projectId;
    private array $users = array();

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['calendarQueryModel'] = fn ($c) => new CalendarQueryModel($c);
        $this->projectId = $this->project('Plan');
        foreach (array('manager' => 'project-manager', 'member' => 'project-member', 'viewer' => 'project-viewer', 'stranger' => '') as $name => $role) {
            $this->users[$name] = (int) $this->container['userModel']->create(array('username' => $name, 'password' => 'x1234567', 'role' => 'app-user'));
            if ($role !== '') {
                $this->container['projectUserRoleModel']->addUser($this->projectId, $this->users[$name], $role);
            }
        }
        $this->users['admin'] = 1;
        $this->signIn('viewer');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    private function project(string $name): int
    {
        return (int) $this->container['projectModel']->create(array('name' => $name));
    }

    private function task(string $title, string $due = '2026-07-14 12:00', array $extra = array()): int
    {
        return (int) $this->container['taskCreationModel']->create($extra + array('project_id' => $this->projectId, 'title' => $title, 'date_due' => strtotime($due . ' UTC')));
    }

    private function signIn(string $name, string $timezone = 'UTC'): void
    {
        $this->container['userModel']->update(array('id' => $this->users[$name], 'timezone' => $timezone));
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->users[$name]));
        // Core caches project access for the request, which has one user.
        $this->container['memoryCache']->flush();
    }

    private function due(array $args = array()): array
    {
        return (new McpAgenda($this->container))->listDue($args + array('from' => '2026-07-14', 'to' => '2026-07-14'));
    }

    private function ids(array $args = array()): array
    {
        return array_column($this->due($args)['tasks'], 'task_id');
    }

    private function assertDenied(callable $call): void
    {
        try {
            $call();
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('The call was allowed');
    }

    private function assertInvalid(callable $call, string $contains): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString($contains, $error->getMessage());
            return;
        }
        $this->fail('The call was accepted');
    }

    /** Catches: titles leaking from other projects, and "nothing is due" as the answer for a project the caller cannot open. */
    public function testEveryoneSeesTheirOwnActiveProjects(): void
    {
        $mine = $this->task('Report');
        $foreign = $this->project('Foreign');
        $secret = $this->task('Secret', extra: array('project_id' => $foreign));

        foreach (array('viewer', 'member', 'manager') as $name) {
            $this->signIn($name);
            $this->assertSame(array($mine), $this->ids(), $name);
            $this->assertSame(array($mine), $this->ids(array('project_id' => $this->projectId)), $name);
            $this->assertDenied(fn () => $this->due(array('project_id' => $foreign)));
            $this->assertDenied(fn () => $this->due(array('project_id' => 99999)));
        }
        $this->signIn('stranger');
        $this->assertSame(array(), $this->ids());
        $this->assertDenied(fn () => $this->due(array('project_id' => $this->projectId)));
        $this->signIn('admin');
        $this->assertSame(array($mine, $secret), $this->ids());
        $this->assertSame(array($secret), $this->ids(array('project_id' => $foreign)));
        $this->assertDenied(fn () => $this->due(array('project_id' => 99999)));
        $_SESSION = array();
        $this->assertDenied(fn () => $this->due());
    }

    /** Catches: a disabled project that stays readable, for members or for administrators. */
    public function testADisabledProjectIsRefused(): void
    {
        $this->task('Report');
        $this->project('Other');
        $this->container['projectModel']->disable($this->projectId);
        foreach (array('member', 'admin') as $name) {
            $this->signIn($name);
            $this->assertSame(array(), $this->ids(), $name);
            $this->assertDenied(fn () => $this->due(array('project_id' => $this->projectId)));
        }
    }

    /** Catches: a raw task row in the reply, a missing field, and a wrong overdue flag. */
    public function testATaskHasTenFieldsAndNoDescription(): void
    {
        $task = $this->task('Report', '2025-07-14 12:30', array('description' => 'Private words', 'owner_id' => $this->users['member'], 'time_estimated' => 1.5));
        $reply = $this->due(array('from' => '2025-07-14', 'to' => '2025-07-14'));

        $this->assertSame(array('tasks' => array(array(
            'task_id'         => $task,
            'title'           => 'Report',
            'project_id'      => $this->projectId,
            'project'         => 'Plan',
            'column'          => 'Backlog',
            'assignee'        => 'member',
            'due'             => '2025-07-14T12:30:00+00:00',
            'is_open'         => true,
            'overdue'         => true,
            'estimated_hours' => 1.5,
        )), 'timezone' => 'UTC', 'next_offset' => null), $reply);

        $this->container['taskStatusModel']->close($task);
        $closed = $this->due(array('from' => '2025-07-14', 'to' => '2025-07-14', 'open_only' => false))['tasks'][0];
        $this->assertSame(array(false, false), array($closed['is_open'], $closed['overdue']));
        $this->task(str_repeat('é', 250));
        $this->assertSame(200, mb_strlen($this->due()['tasks'][0]['title']));
    }

    /** Catches: a filter that is ignored, and closed tasks in the default answer. */
    public function testFilters(): void
    {
        $open = $this->task('Open');
        $mine = $this->task('Mine', extra: array('owner_id' => $this->users['member']));
        $closed = $this->task('Closed');
        $this->container['taskStatusModel']->close($closed);

        $this->assertSame(array($open, $mine), $this->ids());
        $this->assertSame(array($open, $mine), $this->ids(array('open_only' => true)));
        $this->assertSame(array($open, $mine, $closed), $this->ids(array('open_only' => false)));
        $this->assertSame(array($mine), $this->ids(array('assignee_id' => $this->users['member'])));
    }

    /** Catches: an off-by-one at either end of the range. */
    public function testBothDaysAreIncludedAndTheNextMidnightIsNot(): void
    {
        $this->task('Before', '2026-07-13 23:59');
        $first = $this->task('First', '2026-07-14 00:00');
        $last = $this->task('Last', '2026-07-16 23:59');
        $this->task('Next', '2026-07-17 00:00');

        $this->assertSame(array($first, $last), $this->ids(array('to' => '2026-07-16')));
    }

    /** Catches: removing setCurrentTimezone(), which would cut days in the application timezone. */
    public function testDaysAreTheCallersOwn(): void
    {
        $this->task('Evening before', '2026-07-14 03:59');
        $morning = $this->task('Morning', '2026-07-14 04:00');
        $evening = $this->task('Evening', '2026-07-15 03:59');
        $this->signIn('viewer', 'America/New_York');
        date_default_timezone_set('UTC');
        $reply = $this->due();

        $this->assertSame(array($morning, $evening), array_column($reply['tasks'], 'task_id'));
        $this->assertSame(array('America/New_York', '2026-07-14T00:00:00-04:00'), array($reply['timezone'], $reply['tasks'][0]['due']));
    }

    /** Catches: a last day without a midnight, whose shifted start would carry the next midnight into the range. */
    public function testADayThatStartsAtOneEndsAtMidnight(): void
    {
        $inside = $this->task('First hour', '2026-03-08 05:00');
        $this->task('Next midnight', '2026-03-09 04:00');
        $this->signIn('viewer', 'America/Havana');
        $this->assertSame(array($inside), $this->ids(array('from' => '2026-03-08', 'to' => '2026-03-08')));
    }

    /** Catches: handing the text to strtotime(), which accepts relative words and rolls 31 February over. */
    public function testBadRangesAndBoundsAreRefused(): void
    {
        $this->assertSame(array(), $this->ids(array('from' => '2026-01-01', 'to' => '2027-01-02')), '366 days');
        $this->assertInvalid(fn () => $this->due(array('from' => '2026-01-01', 'to' => '2027-01-03')), '366 days');
        foreach (array(
            array('2026-07-15', '2026-07-14'), array('2026-02-31', '2026-03-02'), array('2026-02-01', '2026-02-31'), array('', ''),
            array('today', 'tomorrow'), array('2026-7-14', '2026-7-15'), array("2026-07-14\n", "2026-07-14\n"),
        ) as [$from, $to]) {
            $this->assertInvalid(fn () => $this->due(array('from' => $from, 'to' => $to)), 'YYYY-MM-DD');
        }
        $this->assertInvalid(fn () => $this->due(array('limit' => 0)), 'limit');
        $this->assertInvalid(fn () => $this->due(array('limit' => 201)), 'limit');
        $this->assertInvalid(fn () => $this->due(array('offset' => -1)), 'offset');
    }

    /** Catches: an unbounded list, and pages that repeat or skip a task when due dates tie. */
    public function testTasksPageByDueDateThenId(): void
    {
        $this->container['db']->startTransaction();
        for ($i = 0; $i < 51; $i++) {
            $ids[$i % 3][] = $this->task('T' . $i, '2026-07-14 1' . (2 - $i % 3) . ':00');
        }
        $this->container['db']->closeTransaction();
        $expected = array_merge($ids[2], $ids[1], $ids[0]);

        $first = $this->due();
        $last = $this->due(array('offset' => 50));
        $this->assertSame(array(50, 50), array(count($first['tasks']), $first['next_offset']));
        $this->assertSame(array(1, null), array(count($last['tasks']), $last['next_offset']));
        $this->assertSame($expected, array_column(array_merge($first['tasks'], $last['tasks']), 'task_id'));
        $this->assertNull($this->due(array('limit' => 51))['next_offset']);
        $this->assertSame(array_slice($expected, 10, 7), $this->ids(array('limit' => 7, 'offset' => 10)));
    }

    /** Catches: a calendar that changed when its query was shared with the tool. */
    public function testTheCalendarShowsTheSameTasks(): void
    {
        $this->task('One', '2026-07-14 09:00');
        $this->task('Two', '2026-07-14 08:00');
        $events = $this->container['calendarQueryModel']->getEvents($this->users['viewer'], array(), strtotime('2026-07-14'), strtotime('2026-07-15'));

        $this->assertCount(2, $events);
        $this->assertSame(array_column($events, 'id'), $this->ids());
    }

    /** Catches: any write behind a tool that read-only tokens may call. */
    public function testReadsWriteNothing(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Counts writes with SQLite\'s total_changes().');
        }
        $this->task('Report');
        $writes = fn (): int => (int) $this->container['db']->getConnection()->query('SELECT total_changes()')->fetchColumn();
        $before = $writes();
        $this->assertCount(1, $this->ids());
        $this->assertSame($before, $writes());
    }
}
