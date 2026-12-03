<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Repository for queue database operations.
 *
 * Handles all CRUD operations for the module generation queue table.
 * Provides a clean data access layer for the generation queue.
 *
 * @package    block_dixeo_modulegen
 * @copyright  2026 Edunao SAS (contact@edunao.com)
 * @author     Josemaria Bolanos <admin@mako.digital>
 * @author     Pierre FACQ <pierre.facq@edunao.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_dixeo_modulegen;

/**
 * Repository class for queue database operations.
 *
 * Provides a clean data access layer for all queue-related database operations.
 * All database queries for the queue table should go through this repository.
 *
 * @package    block_dixeo_modulegen
 * @copyright  2026 Edunao SAS (contact@edunao.com)
 * @author     Josemaria Bolanos <admin@mako.digital>
 * @author     Pierre FACQ <pierre.facq@edunao.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class queue_repository {
    /** @var string Database table name for the queue. */
    public const TABLE = 'block_dixeo_modulegen_queue';

    /**
     * Get a task by its ID.
     *
     * @param int $id The task ID.
     * @return object|null The task record or null if not found.
     */
    public static function get_by_id(int $id): ?object {
        global $DB;

        $task = $DB->get_record(self::TABLE, ['id' => $id]);
        return $task ?: null;
    }

    /**
     * Get all tasks for a course in reverse queue order (newest first, oldest last).
     * Includes all statuses: queued, processing, completed, failed, cancelled.
     *
     * @param int $courseid The course ID.
     * @return array Array of task records.
     */
    public static function get_all_by_course(int $courseid): array {
        global $DB;

        $records = $DB->get_records(self::TABLE, ['courseid' => $courseid], 'timecreated DESC');
        return $records ?: [];
    }

    /**
     * Check if a course has a task with the given status.
     *
     * @param int $courseid The course ID.
     * @param int $status The status to check for.
     * @return bool True if a matching task exists.
     */
    public static function exists_with_status(int $courseid, int $status): bool {
        global $DB;

        return $DB->record_exists(self::TABLE, [
            'courseid' => $courseid,
            'status' => $status,
        ]);
    }

    /**
     * Get the next pending task for a course (oldest first - FIFO).
     *
     * @param int $courseid The course ID.
     * @param int $pendingstatus The pending status constant.
     * @return object|null The next pending task or null.
     */
    public static function get_next_pending(int $courseid, int $pendingstatus): ?object {
        global $DB;

        $sql = <<<SQL
            SELECT *
              FROM {block_dixeo_modulegen_queue}
             WHERE courseid = :courseid
               AND status = :status
          ORDER BY timecreated ASC
             LIMIT 1
        SQL;

        $task = $DB->get_record_sql($sql, [
            'courseid' => $courseid,
            'status' => $pendingstatus,
        ]);

        return $task ?: null;
    }

    /**
     * Get status counts grouped by status for a course.
     *
     * @param int $courseid The course ID.
     * @return array Array of records with status and count fields.
     */
    public static function get_status_counts(int $courseid): array {
        global $DB;

        $sql = <<<SQL
            SELECT status, COUNT(*) as count
              FROM {block_dixeo_modulegen_queue}
             WHERE courseid = :courseid
          GROUP BY status
        SQL;

        return $DB->get_records_sql($sql, ['courseid' => $courseid]);
    }

    /**
     * Insert a new task record.
     *
     * @param object $record The task record to insert.
     * @return int The new record ID.
     */
    public static function insert(object $record): int {
        global $DB;

        return $DB->insert_record(self::TABLE, $record);
    }

    /**
     * Update an existing task record.
     *
     * @param object $record The task record to update (must have id field).
     * @return bool True on success.
     */
    public static function update(object $record): bool {
        global $DB;

        return $DB->update_record(self::TABLE, $record);
    }

    /**
     * Delete a task record.
     *
     * @param int $id The task ID.
     * @return bool True on success.
     */
    public static function delete(int $id): bool {
        global $DB;

        return $DB->delete_records(self::TABLE, ['id' => $id]);
    }

    /**
     * Delete terminal queue rows (completed, failed, cancelled) older than a cutoff.
     *
     * Uses timecompleted when set; rows still pending or processing are never removed.
     *
     * @param int $cutoff Unix timestamp; rows with timecompleted older than this are deleted.
     * @return int Number of rows deleted.
     */
    public static function delete_terminal_older_than(int $cutoff): int {
        global $DB;

        if ($cutoff <= 0) {
            return 0;
        }

        $statuses = [
            queue_status::STATUS_COMPLETED,
            queue_status::STATUS_FAILED,
            queue_status::STATUS_CANCELLED,
        ];
        [$statussql, $params] = $DB->get_in_or_equal($statuses, SQL_PARAMS_NAMED, 'st');
        $params['cutoff'] = $cutoff;

        $select = "status {$statussql} AND timecompleted > 0 AND timecompleted < :cutoff";
        $count = $DB->count_records_select(self::TABLE, $select, $params);
        if ($count === 0) {
            return 0;
        }

        $DB->delete_records_select(self::TABLE, $select, $params);
        return $count;
    }

    /**
     * Delete every queue row of a course, whatever its status.
     *
     * Local delete only: no remote job is cancelled and no event is logged.
     *
     * @param int $courseid Course id.
     * @return int Number of rows deleted.
     */
    public static function delete_for_course(int $courseid): int {
        global $DB;

        if ($courseid <= 0) {
            return 0;
        }

        $count = $DB->count_records(self::TABLE, ['courseid' => $courseid]);
        if ($count === 0) {
            return 0;
        }

        $DB->delete_records(self::TABLE, ['courseid' => $courseid]);
        return $count;
    }

    /**
     * Delete queue rows whose course no longer exists.
     *
     * @return int Number of rows deleted.
     */
    public static function delete_orphaned(): int {
        global $DB;

        $ids = $DB->get_fieldset_sql(
            "SELECT q.id
               FROM {" . self::TABLE . "} q
          LEFT JOIN {course} c ON c.id = q.courseid
              WHERE c.id IS NULL"
        );
        foreach (array_chunk($ids, 1000) as $chunk) {
            $DB->delete_records_list(self::TABLE, 'id', $chunk);
        }

        return count($ids);
    }

    /**
     * Rows of existing courses that waited or processed for longer than their limit, oldest first.
     *
     * @param int $processingcutoff PROCESSING rows started before this time match.
     * @param int $pendingcutoff PENDING rows created before this time match.
     * @param int|null $courseid Only this course, or every course when null.
     * @param int $limit Maximum number of rows returned.
     * @return \stdClass[] Matching rows keyed by id.
     */
    public static function get_stale(int $processingcutoff, int $pendingcutoff, ?int $courseid, int $limit): array {
        global $DB;

        $where = '((q.status = :processing AND q.timestarted < :processingcutoff)
                   OR (q.status = :pending AND q.timecreated < :pendingcutoff))';
        $params = [
            'processing' => queue_status::STATUS_PROCESSING,
            'processingcutoff' => $processingcutoff,
            'pending' => queue_status::STATUS_PENDING,
            'pendingcutoff' => $pendingcutoff,
        ];
        if ($courseid !== null) {
            $where .= ' AND q.courseid = :courseid';
            $params['courseid'] = $courseid;
        }

        // Rows of a deleted course are never returned: they are removed, not failed.
        $sql = "SELECT q.*
                  FROM {" . self::TABLE . "} q
                  JOIN {course} c ON c.id = q.courseid
                 WHERE $where
              ORDER BY q.id ASC";

        return $DB->get_records_sql($sql, $params, 0, $limit);
    }

    /**
     * Create base record structure for queue entries.
     *
     * Caller must set status and optionally jobid/timestarted before insert.
     *
     * @param int $courseid The course ID.
     * @param string $modulename The module type.
     * @param string $instructions The AI instructions.
     * @param int|null $sectionid Target course section id.
     * @param int|null $beforemod Course module to insert before.
     * @param string|null $lang Language code.
     * @return \stdClass The base record object.
     */
    public static function create_base_record(
        int $courseid,
        string $modulename,
        string $instructions,
        ?int $sectionid,
        ?int $beforemod,
        ?string $lang
    ): \stdClass {
        $record = new \stdClass();
        $record->courseid = $courseid;
        $record->modulename = $modulename;
        $record->title = '';
        $record->description = '';
        $record->instructions = clean_param($instructions, PARAM_RAW_TRIMMED);
        $record->sectionid = $sectionid;
        $record->beforemod = $beforemod;
        $record->cmid = 0;
        $record->lang = $lang;
        $record->params = null;
        $record->jobid = '';
        $record->sortorder = 0;
        $record->timecreated = time();
        $record->timestarted = 0;
        $record->timecompleted = 0;

        return $record;
    }
}
