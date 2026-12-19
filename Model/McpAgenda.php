<?php

declare(strict_types=1);

namespace Kanboard\Plugin\CalendarPlugin\Model;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/**
 * The MCP agenda tool. McpServer has already authenticated a named token.
 * Days are the caller's own, as on the calendar page.
 */
final class McpAgenda extends Base
{
    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 200;
    private const MAX_DAYS = 366;
    private const MAX_TEXT = 200;

    public function listDue(array $args): array
    {
        $user = (int) $this->userSession->getId();
        if ($user < 1) {
            throw new AccessDeniedException();
        }
        // McpServer signs in after Kanboard has set the timezone, so it is set again here.
        $this->timezoneModel->setCurrentTimezone();

        $project = $args['project_id'] ?? null;
        if ($project !== null && ! in_array($project, $this->calendarQueryModel->accessibleProjectIds($user), true)) {
            throw new AccessDeniedException();
        }
        [$start, $end] = self::range($args['from'], $args['to']);
        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('limit must be from 1 to ' . self::MAX_LIMIT . '.');
        }
        $offset = $args['offset'] ?? 0;
        if ($offset < 0) {
            throw new InvalidArgumentException('offset must be 0 or more.');
        }

        // One row more than asked for tells whether there is a next page.
        $rows = $this->calendarQueryModel->dueTasks($user, [
            'project_ids'    => $project === null ? [] : [$project],
            'assignee_id'    => $args['assignee_id'] ?? 0,
            'hide_completed' => $args['open_only'] ?? true,
        ], $start, $end, $limit + 1, $offset);

        return [
            'tasks'       => array_map($this->task(...), array_slice($rows, 0, $limit)),
            'timezone'    => $this->timezoneModel->getCurrentTimezone(),
            'next_offset' => count($rows) > $limit ? $offset + $limit : null,
        ];
    }

    private function task(array $row): array
    {
        return [
            'task_id'         => (int) $row['id'],
            'title'           => self::text($row['title']),
            'project_id'      => (int) $row['project_id'],
            'project'         => self::text($row['project_name']),
            'column'          => self::text($row['column_name']),
            'assignee'        => self::text($row['assignee_name'] ?: $row['assignee_username']),
            'due'             => date('c', (int) $row['date_due']),
            'is_open'         => (bool) $row['is_active'],
            'overdue'         => $this->calendarQueryModel->isOverdue($row),
            'estimated_hours' => (float) $row['time_estimated'],
        ];
    }

    /** @return array{0: int, 1: int} midnight on the first day, and midnight after the last one */
    private static function range(string $from, string $to): array
    {
        [$first, $last] = [self::day($from), self::day($to)];
        if ($first === null || $last === null || $first > $last) {
            throw new InvalidArgumentException('from and to must be real days as YYYY-MM-DD, with from first.');
        }
        if ($first->diff($last)->days > self::MAX_DAYS) {
            throw new InvalidArgumentException('to can be at most ' . self::MAX_DAYS . ' days after from.');
        }

        return [$first->getTimestamp(), $last->modify('tomorrow')->getTimestamp()];
    }

    /** Midnight on a real day, or null. PHP would roll 31 February over, so the text must come back unchanged. */
    private static function day(string $text): ?DateTimeImmutable
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $day !== false && $day->format('Y-m-d') === $text ? $day : null;
    }

    private static function text(?string $text): ?string
    {
        return $text === null ? null : mb_substr($text, 0, self::MAX_TEXT);
    }
}
