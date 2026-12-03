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

namespace block_dixeo_modulegen;

use block_dixeo_modulegen\privacy\provider;
use block_dixeo_modulegen\task\cleanup_modulegen_queue;
use core_privacy\local\request\userlist;

/**
 * Queue rows are removed with their course, and rows of a missing course never stop the cleanup.
 *
 * @package    block_dixeo_modulegen
 * @category   test
 * @copyright  2026 Edunao SAS (contact@edunao.com)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_dixeo_modulegen\observer\course_observer
 * @covers     \block_dixeo_modulegen\queue_repository::delete_for_course
 * @covers     \block_dixeo_modulegen\queue_repository::delete_orphaned
 * @covers     \block_dixeo_modulegen\queue_repository::get_stale
 * @covers     \block_dixeo_modulegen\task\cleanup_modulegen_queue
 */
final class course_deletion_test extends \advanced_testcase {
    public function test_deleting_a_course_deletes_its_rows_only(): void {
        $this->resetAfterTest();
        $course1 = $this->getDataGenerator()->create_course();
        $course2 = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course1, 'editingteacher');
        $other = $this->getDataGenerator()->create_and_enrol($course2, 'editingteacher');
        $now = time();
        $courseid = (int) $course1->id;
        $teacherid = (int) $teacher->id;
        $this->insert_row($courseid, queue_status::STATUS_PENDING, $now, 0, 0, $teacherid);
        $this->insert_row($courseid, queue_status::STATUS_PROCESSING, $now - DAYSECS, $now - 7 * HOURSECS, 0, $teacherid);
        $this->insert_row($courseid, queue_status::STATUS_COMPLETED, $now - DAYSECS, $now - DAYSECS, $now, $teacherid);
        $kept = $this->insert_row((int) $course2->id, queue_status::STATUS_PENDING, $now, 0, 0, (int) $other->id);
        $this->assertSame(
            [(int) \context_course::instance($course1->id)->id],
            array_map('intval', provider::get_contexts_for_userid((int) $teacher->id)->get_contextids())
        );

        ob_start();
        delete_course($course1, false);
        ob_end_clean();

        $this->assertSame([], queue_repository::get_all_by_course((int) $course1->id));
        $this->assertNotNull(queue_repository::get_by_id($kept));
        $this->assertSame([], provider::get_contexts_for_userid((int) $teacher->id)->get_contextids());
        $userlist = new userlist(\context_course::instance($course2->id), 'block_dixeo_modulegen');
        provider::get_users_in_context($userlist);
        $this->assertSame([(int) $other->id], array_map('intval', $userlist->get_userids()));
    }

    public function test_cleanup_deletes_orphaned_rows_before_expiring_and_purging(): void {
        global $DB;

        $this->resetAfterTest();
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $missingcourseid = (int) $DB->get_field_sql('SELECT MAX(id) FROM {course}') + 1000;
        $now = time();
        $orphan = $this->insert_row($missingcourseid, queue_status::STATUS_PROCESSING, $now - DAYSECS, $now - 7 * HOURSECS);
        $retention = cleanup_modulegen_queue::RETENTION_DAYS * DAYSECS;
        $expired = $now - $retention - DAYSECS;
        $old = $this->insert_row($courseid, queue_status::STATUS_COMPLETED, $expired, $expired, $now - $retention - 1);

        $this->expectOutputRegex('/Deleted 1 queue row\(s\) of deleted courses\..*Deleted 1 terminal queue row\(s\)/s');
        (new cleanup_modulegen_queue())->execute();

        $this->assertNull(queue_repository::get_by_id($orphan));
        $this->assertNull(queue_repository::get_by_id($old));
    }

    public function test_stale_rows_of_a_missing_course_are_never_returned(): void {
        global $DB;

        $this->resetAfterTest();
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $missingcourseid = (int) $DB->get_field_sql('SELECT MAX(id) FROM {course}') + 1000;
        $now = time();
        $orphan = $this->insert_row($missingcourseid, queue_status::STATUS_PROCESSING, $now - DAYSECS, $now - 7 * HOURSECS);
        $live = $this->insert_row($courseid, queue_status::STATUS_PROCESSING, $now - DAYSECS, $now - 7 * HOURSECS);

        $stale = queue_repository::get_stale($now - 6 * HOURSECS, $now - 7 * DAYSECS, null, 500);
        $this->assertSame([$live], array_map('intval', array_keys($stale)));
        $this->assertSame([], queue_repository::get_stale($now - 6 * HOURSECS, $now - 7 * DAYSECS, $missingcourseid, 500));
        $this->assertNotNull(queue_repository::get_by_id($orphan));
    }

    /**
     * Insert a generate queue row.
     *
     * @param int $courseid Course id, which may name a course that does not exist.
     * @param int $status Queue status.
     * @param int $timecreated Creation time.
     * @param int $timestarted Start time, 0 when not started.
     * @param int $timecompleted Completion time, 0 when not finished.
     * @param int|null $submittedby Submitting user, the admin when null.
     * @return int Queue row id.
     */
    private function insert_row(
        int $courseid,
        int $status,
        int $timecreated,
        int $timestarted,
        int $timecompleted = 0,
        ?int $submittedby = null
    ): int {
        $record = queue_repository::create_base_record($courseid, 'page', 'Instructions', null, null, 'en');
        $record->status = $status;
        $record->timecreated = $timecreated;
        $record->timestarted = $timestarted;
        $record->timecompleted = $timecompleted;
        $record->params = json_encode(['submittedby' => $submittedby ?? (int) get_admin()->id]);
        if ($status !== queue_status::STATUS_PENDING) {
            $record->jobid = \core\uuid::generate();
        }
        return queue_repository::insert($record);
    }
}
