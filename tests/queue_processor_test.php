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
 * Tests for modulegen queue submit and background processor scheduling.
 *
 * @package    block_dixeo_modulegen
 * @category   test
 * @copyright  2026 Edunao SAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_dixeo_modulegen;

use advanced_testcase;
use local_dixeo\dto\operation_result;
use local_dixeo\external\service_factory;
use local_dixeo\service\file_sync_service;
use local_dixeo\service\module_generation_service;
use block_dixeo_modulegen\task\process_modulegen_queue;

/**
 * Tests for modulegen queue submit and background processor scheduling.
 *
 * @covers \block_dixeo_modulegen\queue_service
 * @covers \block_dixeo_modulegen\queue_processor
 */
final class queue_processor_test extends advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->getDataGenerator()->get_plugin_generator('local_dixeo')->enable_dixeo();
    }

    protected function tearDown(): void {
        service_factory::set_test_file_sync_service(null);
        service_factory::set_test_module_generation_service(null);
        parent::tearDown();
    }

    public function test_submit_always_creates_pending_and_schedules_adhoc(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        $result = queue_service::submit(
            (int) $course->id,
            'page',
            'Write a short intro',
            1,
            null,
            'en'
        );

        $this->assertSame('queued', $result['status']);
        $this->assertNull($result['jobid']);

        $row = $DB->get_record(queue_repository::TABLE, ['id' => $result['queueid']], '*', MUST_EXIST);
        $this->assertSame(queue_status::STATUS_PENDING, (int) $row->status);
        $params = json_decode($row->params, true);
        $this->assertIsArray($params);
        $this->assertArrayHasKey('submittedby', $params);

        $tasks = \core\task\manager::get_adhoc_tasks(process_modulegen_queue::class);
        $found = false;
        foreach ($tasks as $task) {
            $data = $task->get_custom_data();
            if ((int) ($data->courseid ?? 0) === (int) $course->id) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found);
    }

    public function test_queue_processor_schedule_dedupes_by_course(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        queue_processor::schedule((int) $course->id);
        queue_processor::schedule((int) $course->id);

        $count = 0;
        foreach (\core\task\manager::get_adhoc_tasks(process_modulegen_queue::class) as $task) {
            $data = $task->get_custom_data();
            if ((int) ($data->courseid ?? 0) === (int) $course->id) {
                $count++;
            }
        }
        $this->assertSame(1, $count);
    }

    public function test_process_next_pending_marks_failed_when_sync_fails(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $userid = (int) get_admin()->id;
        $this->getDataGenerator()->get_plugin_generator('local_dixeo')->create_terms_acceptance(['userid' => $userid]);

        $syncmock = $this->createMock(file_sync_service::class);
        $syncmock->expects($this->once())
            ->method('ensure_enabled_and_synchronized')
            ->willThrowException(new \moodle_exception('filesync_timeout', 'local_dixeo'));
        service_factory::set_test_file_sync_service($syncmock);

        $modulemock = $this->createMock(module_generation_service::class);
        $modulemock->method('set_component')->willReturnSelf();
        $modulemock->expects($this->never())->method('submit_generate_job_for_course');
        service_factory::set_test_module_generation_service($modulemock);

        $record = queue_repository::create_base_record(
            (int) $course->id,
            'page',
            'Instructions',
            1,
            null,
            'en'
        );
        $record->status = queue_status::STATUS_PENDING;
        $record->params = json_encode(['submittedby' => $userid]);
        $queueid = queue_repository::insert($record);

        $this->assertNull(queue_service::process_next_pending((int) $course->id));

        $row = $DB->get_record(queue_repository::TABLE, ['id' => $queueid], '*', MUST_EXIST);
        $this->assertSame(queue_status::STATUS_FAILED, (int) $row->status);
        $params = json_decode($row->params, true);
        $this->assertNotEmpty($params['error'] ?? '');
    }

    public function test_process_next_pending_promotes_to_processing_after_sync(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $userid = (int) get_admin()->id;
        $this->getDataGenerator()->get_plugin_generator('local_dixeo')->create_terms_acceptance(['userid' => $userid]);

        $syncmock = $this->createMock(file_sync_service::class);
        $syncmock->expects($this->once())->method('ensure_enabled_and_synchronized');
        service_factory::set_test_file_sync_service($syncmock);

        $jobid = '11111111-2222-4333-8444-555555555555';
        $modulemock = $this->createMock(module_generation_service::class);
        $modulemock->method('set_component')->willReturnSelf();
        $modulemock->expects($this->once())
            ->method('submit_generate_job_for_course')
            ->willReturn(operation_result::pending($jobid));
        service_factory::set_test_module_generation_service($modulemock);

        $record = queue_repository::create_base_record(
            (int) $course->id,
            'page',
            'Instructions',
            1,
            null,
            'en'
        );
        $record->status = queue_status::STATUS_PENDING;
        $record->params = json_encode(['submittedby' => $userid]);
        $queueid = queue_repository::insert($record);

        $started = queue_service::process_next_pending((int) $course->id);

        $this->assertIsArray($started);
        $this->assertSame($queueid, $started['queueid']);
        $this->assertSame($jobid, $started['jobid']);

        $row = $DB->get_record(queue_repository::TABLE, ['id' => $queueid], '*', MUST_EXIST);
        $this->assertSame(queue_status::STATUS_PROCESSING, (int) $row->status);
        $this->assertSame($jobid, $row->jobid);
    }

    public function test_process_next_pending_claims_row_before_api_submit(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $userid = (int) get_admin()->id;
        $this->getDataGenerator()->get_plugin_generator('local_dixeo')->create_terms_acceptance(['userid' => $userid]);

        $record = queue_repository::create_base_record(
            (int) $course->id,
            'page',
            'Instructions',
            1,
            null,
            'en'
        );
        $record->status = queue_status::STATUS_PENDING;
        $record->params = json_encode(['submittedby' => $userid]);
        $queueid = queue_repository::insert($record);

        $syncmock = $this->createMock(file_sync_service::class);
        $syncmock->expects($this->once())->method('ensure_enabled_and_synchronized');
        service_factory::set_test_file_sync_service($syncmock);

        $jobid = '11111111-2222-4333-8444-555555555555';
        $observed = [];
        $modulemock = $this->createMock(module_generation_service::class);
        $modulemock->method('set_component')->willReturnSelf();
        $modulemock->expects($this->once())
            ->method('submit_generate_job_for_course')
            ->willReturnCallback(function () use (&$observed, $queueid, $jobid): operation_result {
                global $DB;
                $row = $DB->get_record(queue_repository::TABLE, ['id' => $queueid], '*', MUST_EXIST);
                $observed['status'] = (int) $row->status;
                $observed['jobid'] = (string) $row->jobid;
                $observed['timestarted'] = (int) $row->timestarted;
                return operation_result::pending($jobid);
            });
        service_factory::set_test_module_generation_service($modulemock);

        $started = queue_service::process_next_pending((int) $course->id);

        // The row must already be claimed when the API is called, with no job id yet.
        $this->assertSame(queue_status::STATUS_PROCESSING, $observed['status']);
        $this->assertSame('', $observed['jobid']);
        $this->assertGreaterThan(0, $observed['timestarted']);

        $this->assertIsArray($started);
        $this->assertSame($jobid, $started['jobid']);
        $row = $DB->get_record(queue_repository::TABLE, ['id' => $queueid], '*', MUST_EXIST);
        $this->assertSame($jobid, $row->jobid);
    }

    public function test_process_next_pending_marks_failed_when_api_fails(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $userid = (int) get_admin()->id;
        $this->getDataGenerator()->get_plugin_generator('local_dixeo')->create_terms_acceptance(['userid' => $userid]);

        $syncmock = $this->createMock(file_sync_service::class);
        $syncmock->expects($this->once())->method('ensure_enabled_and_synchronized');
        service_factory::set_test_file_sync_service($syncmock);

        $modulemock = $this->createMock(module_generation_service::class);
        $modulemock->method('set_component')->willReturnSelf();
        $modulemock->expects($this->once())
            ->method('submit_generate_job_for_course')
            ->willThrowException(new \moodle_exception('error_queue_failed', 'block_dixeo_modulegen'));
        service_factory::set_test_module_generation_service($modulemock);

        $record = queue_repository::create_base_record(
            (int) $course->id,
            'page',
            'Instructions',
            1,
            null,
            'en'
        );
        $record->status = queue_status::STATUS_PENDING;
        $record->params = json_encode(['submittedby' => $userid]);
        $queueid = queue_repository::insert($record);

        $this->assertNull(queue_service::process_next_pending((int) $course->id));

        $row = $DB->get_record(queue_repository::TABLE, ['id' => $queueid], '*', MUST_EXIST);
        $this->assertSame(queue_status::STATUS_FAILED, (int) $row->status);
        $this->assertSame('', $row->jobid);
        $params = json_decode($row->params, true);
        $this->assertNotEmpty($params['error'] ?? '');
    }

    public function test_process_next_pending_returns_null_when_course_lock_is_held(): void {
        global $CFG, $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $userid = (int) get_admin()->id;

        // Row locks are never stacked within a process, unlike the DB-native factories.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';

        $syncmock = $this->createMock(file_sync_service::class);
        $syncmock->expects($this->never())->method('ensure_enabled_and_synchronized');
        service_factory::set_test_file_sync_service($syncmock);

        $record = queue_repository::create_base_record(
            (int) $course->id,
            'page',
            'Instructions',
            1,
            null,
            'en'
        );
        $record->status = queue_status::STATUS_PENDING;
        $record->params = json_encode(['submittedby' => $userid]);
        $queueid = queue_repository::insert($record);

        $lock = \core\lock\lock_config::get_lock_factory('block_dixeo_modulegen')
            ->get_lock('course_' . (int) $course->id, 0);
        $this->assertNotFalse($lock);

        try {
            $this->assertNull(queue_service::process_next_pending((int) $course->id));
        } finally {
            $lock->release();
        }

        $row = $DB->get_record(queue_repository::TABLE, ['id' => $queueid], '*', MUST_EXIST);
        $this->assertSame(queue_status::STATUS_PENDING, (int) $row->status);
        $this->assertSame(0, (int) $row->timestarted);
    }

    public function test_process_next_pending_skips_when_already_processing(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        $processing = queue_repository::create_base_record(
            (int) $course->id,
            'page',
            'Running',
            1,
            null,
            'en'
        );
        $processing->status = queue_status::STATUS_PROCESSING;
        $processing->jobid = \core\uuid::generate();
        $processing->timestarted = time();
        queue_repository::insert($processing);

        $pending = queue_repository::create_base_record(
            (int) $course->id,
            'page',
            'Waiting',
            1,
            null,
            'en'
        );
        $pending->status = queue_status::STATUS_PENDING;
        $pending->params = json_encode(['submittedby' => (int) get_admin()->id]);
        queue_repository::insert($pending);

        $syncmock = $this->createMock(file_sync_service::class);
        $syncmock->expects($this->never())->method('ensure_enabled_and_synchronized');
        service_factory::set_test_file_sync_service($syncmock);

        $this->assertNull(queue_service::process_next_pending((int) $course->id));
    }

    public function test_job_is_submitted_as_the_teacher_who_queued_it(): void {
        global $DB, $USER;

        $this->resetAfterTest(true);
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->getDataGenerator()->get_plugin_generator('local_dixeo')->create_terms_acceptance(['userid' => $teacher->id]);
        $queueid = $this->insert_pending((int) $course->id, (int) $teacher->id);
        $this->setAdminUser();

        $syncmock = $this->createMock(file_sync_service::class);
        $syncmock->expects($this->once())
            ->method('ensure_enabled_and_synchronized')
            ->willReturnCallback(function () use ($teacher): void {
                global $USER;
                $this->assertSame((int) $teacher->id, (int) $USER->id);
            });
        service_factory::set_test_file_sync_service($syncmock);

        $jobid = \core\uuid::generate();
        $client = $this->createMock(\local_dixeo\api\client::class);
        $client->expects($this->once())->method('post')->willReturn(['id' => $jobid]);
        service_factory::set_test_module_generation_service(
            new module_generation_service(new \local_dixeo\service\job_service($client), 'default')
        );

        $started = queue_service::process_next_pending((int) $course->id);

        $this->assertSame($queueid, $started['queueid']);
        $this->assertSame(
            (int) $teacher->id,
            (int) $DB->get_field(\local_dixeo\repository\job_repository::TABLE, 'userid', ['jobid' => $jobid], MUST_EXIST)
        );
        $this->assertSame((int) get_admin()->id, (int) $USER->id);
    }

    public function test_row_of_a_teacher_who_lost_generate_is_failed_without_sending(): void {
        global $DB;

        $this->resetAfterTest(true);
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $queueid = $this->insert_pending((int) $course->id, (int) $teacher->id);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('local/dixeo:generate', CAP_PROHIBIT, $roleid, \context_course::instance($course->id)->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->setAdminUser();
        $this->expect_nothing_sent();

        $this->assertNull(queue_service::process_next_pending((int) $course->id));

        $this->assert_failed_with($queueid, get_string('error:generation_not_allowed', 'local_dixeo'));
    }

    public function test_row_of_a_teacher_without_accepted_terms_is_failed_without_sending(): void {
        $this->resetAfterTest(true);
        $this->getDataGenerator()->get_plugin_generator('local_dixeo')->set_consent_enabled(true);
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $queueid = $this->insert_pending((int) $course->id, (int) $teacher->id);
        $this->setAdminUser();
        $this->expect_nothing_sent();
        $sink = $this->redirectEvents();

        $this->assertNull(queue_service::process_next_pending((int) $course->id));

        $this->assert_failed_with($queueid, get_string('error:consentrequired', 'local_dixeo'));
        $failed = array_values(array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof \block_dixeo_modulegen\event\queue_task_failed
        ));
        $sink->close();
        $this->assertCount(1, $failed);
        $this->assertSame(\block_dixeo_modulegen\event\queue_task_failed::REASON_NOT_ALLOWED, $failed[0]->other['reason']);
        $this->assertSame((int) $teacher->id, (int) $failed[0]->userid);
    }

    public function test_row_of_a_teacher_without_accepted_terms_is_sent_when_the_switch_is_off(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->getDataGenerator()->get_plugin_generator('local_dixeo')->set_consent_enabled(false);
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->assertFalse($DB->record_exists('local_dixeo_consent', ['userid' => $teacher->id]));
        $queueid = $this->insert_pending((int) $course->id, (int) $teacher->id);
        $this->setAdminUser();

        $syncmock = $this->createMock(file_sync_service::class);
        $syncmock->expects($this->once())->method('ensure_enabled_and_synchronized');
        service_factory::set_test_file_sync_service($syncmock);
        $jobid = \core\uuid::generate();
        $client = $this->createMock(\local_dixeo\api\client::class);
        $client->expects($this->once())->method('post')->willReturn(['id' => $jobid]);
        service_factory::set_test_module_generation_service(
            new module_generation_service(new \local_dixeo\service\job_service($client), 'default')
        );

        $started = queue_service::process_next_pending((int) $course->id);

        $this->assertSame($queueid, $started['queueid']);
        $this->assertNotSame(queue_status::STATUS_FAILED, (int) queue_repository::get_by_id($queueid)->status);
        $this->assertSame(
            (int) $teacher->id,
            (int) $DB->get_field(\local_dixeo\repository\job_repository::TABLE, 'userid', ['jobid' => $jobid], MUST_EXIST)
        );
    }

    public function test_row_is_failed_without_sending_when_dixeo_is_off(): void {
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $queueid = $this->insert_pending((int) $course->id, (int) get_admin()->id);
        service_factory::get_settings_config()->set('local_dixeo', 'enabled', \context_course::instance($course->id), '0');
        $this->expect_nothing_sent();

        $this->assertNull(queue_service::process_next_pending((int) $course->id));

        $this->assert_failed_with($queueid, get_string('error:dixeo_disabled', 'local_dixeo'));
    }

    /**
     * Insert a pending generate row queued by a user.
     *
     * @param int $courseid Course id.
     * @param int $userid Submitter.
     * @return int Queue row id.
     */
    private function insert_pending(int $courseid, int $userid): int {
        $record = queue_repository::create_base_record($courseid, 'page', 'Instructions', null, null, 'en');
        $record->status = queue_status::STATUS_PENDING;
        $record->params = json_encode(['submittedby' => $userid]);
        return queue_repository::insert($record);
    }

    /**
     * Fail the test when the processor syncs or submits.
     *
     * @return void
     */
    private function expect_nothing_sent(): void {
        $syncmock = $this->createMock(file_sync_service::class);
        $syncmock->expects($this->never())->method('ensure_enabled_and_synchronized');
        service_factory::set_test_file_sync_service($syncmock);

        $modulemock = $this->createMock(module_generation_service::class);
        $modulemock->method('set_component')->willReturnSelf();
        $modulemock->expects($this->never())->method('submit_generate_job_for_course');
        service_factory::set_test_module_generation_service($modulemock);
    }

    /**
     * Assert a queue row failed with the given stored message.
     *
     * @param int $queueid Queue row id.
     * @param string $error Expected params.error.
     * @return void
     */
    private function assert_failed_with(int $queueid, string $error): void {
        $row = queue_repository::get_by_id($queueid);
        $this->assertSame(queue_status::STATUS_FAILED, (int) $row->status);
        $this->assertSame($error, json_decode($row->params, true)['error'] ?? '');
    }
}
