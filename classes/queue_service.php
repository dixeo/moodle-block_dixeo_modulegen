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
 * Service for queue business logic and state transitions.
 *
 * Handles submit, complete, fail, cancel operations and task state management.
 * Handles state transitions and orchestrates repository and API interactions.
 *
 * @package    block_dixeo_modulegen
 * @copyright  2026 Edunao SAS (contact@edunao.com)
 * @author     Josemaria Bolanos <admin@mako.digital>
 * @author     Pierre FACQ <pierre.facq@edunao.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_dixeo_modulegen;

use block_dixeo_modulegen\event\queue_task_failed;
use block_dixeo_modulegen\local\exception_message;
use local_dixeo\external\service_factory;
use local_dixeo\api\exception\api_exception;
use local_dixeo\service\generation_access;
use local_dixeo\util\input_limits;

/**
 * Service class for queue business logic.
 *
 * Handles all business logic related to the module generation queue including:
 * - Task submission and queuing
 * - Task state transitions (pending, processing, completed, failed, cancelled)
 * - Automatic queue processing (starting next task when current completes)
 * - Integration with external API for job submission
 *
 * @package    block_dixeo_modulegen
 * @copyright  2026 Edunao SAS (contact@edunao.com)
 * @author     Josemaria Bolanos <admin@mako.digital>
 * @author     Pierre FACQ <pierre.facq@edunao.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class queue_service {
    /** @var int Seconds to wait for the per-course claim lock before giving up. */
    private const CLAIM_LOCK_TIMEOUT = 2;

    /** @var int Seconds after which a PROCESSING row is considered abandoned. */
    public const STALE_PROCESSING_SECS = 6 * HOURSECS;

    /** @var int Seconds after which a PENDING row is considered abandoned. */
    public const STALE_PENDING_SECS = 7 * DAYSECS;

    /** @var int Maximum rows expired by one call. */
    private const STALE_BATCH_SIZE = 500;

    /**
     * Submit a generation request.
     *
     * Always inserts a PENDING row and schedules background processing (sync then API submit).
     *
     * @param int $courseid The course ID.
     * @param string $modulename The module type to generate.
     * @param string $instructions Instructions for the AI.
     * @param int|null $sectionid Target course section id.
     * @param int|null $beforemod Course module ID to insert before.
     * @param string|null $lang Language code for content.
     * @return array Result with queue_id, job_id (null until processed), and status.
     */
    public static function submit(
        int $courseid,
        string $modulename,
        string $instructions,
        ?int $sectionid = null,
        ?int $beforemod = null,
        ?string $lang = null
    ): array {
        global $USER;

        // Use current language if not specified.
        if (empty($lang)) {
            $lang = current_language();
        }

        $userid = (int) ($USER->id ?? 0);

        $queueid = self::add_task(
            $courseid,
            $modulename,
            $instructions,
            queue_status::STATUS_PENDING,
            null,
            $sectionid,
            $beforemod,
            $lang,
            $userid > 0 ? $userid : null
        );

        queue_processor::schedule($courseid);

        return [
            'queueid' => $queueid,
            'jobid' => null,
            'status' => 'queued',
        ];
    }

    /**
     * Mark a task as completed and schedule processing of the next pending task.
     *
     * Only allowed when the task is currently PROCESSING.
     *
     * @param int $queueid The queue record ID.
     * @param int $cmid The created course module ID.
     * @return bool True when the task was finalized, false otherwise.
     */
    public static function complete(int $queueid, int $cmid): bool {
        $task = queue_repository::get_by_id($queueid);
        if (!$task || (int) $task->status !== queue_status::STATUS_PROCESSING) {
            return false;
        }

        self::finalize_task($task, queue_status::STATUS_COMPLETED, function ($task) use ($cmid) {
            $task->cmid = $cmid;
        });

        self::schedule_queue_processing((int) $task->courseid);

        return true;
    }

    /**
     * Mark a task as failed and schedule processing of the next pending task.
     *
     * Only allowed when the task is currently PROCESSING.
     *
     * @param int $queueid The queue record ID.
     * @param string $error The error message.
     * @return bool True when the task was finalized, false otherwise.
     */
    public static function fail(int $queueid, string $error): bool {
        $task = queue_repository::get_by_id($queueid);
        if (!$task || (int) $task->status !== queue_status::STATUS_PROCESSING) {
            return false;
        }

        self::finalize_task($task, queue_status::STATUS_FAILED, function ($task) use ($error) {
            self::update_task_params($task, ['error' => $error]);
        });

        self::schedule_queue_processing((int) $task->courseid);

        return true;
    }

    /**
     * Cancel a pending or processing task.
     *
     * PENDING: mark as CANCELLED only.
     * PROCESSING: tell the Dixeo API to cancel the job, mark task CANCELLED, then start the next pending task.
     *
     * @param int $queueid The queue record ID.
     * @return bool True if cancelled successfully, false otherwise.
     */
    public static function cancel(int $queueid): bool {
        $task = queue_repository::get_by_id($queueid);
        if (!$task) {
            return false;
        }

        $status = (int) $task->status;

        if ($status === queue_status::STATUS_PENDING) {
            $task->status = queue_status::STATUS_CANCELLED;
            $task->timecompleted = time();
            return queue_repository::update($task);
        }

        if ($status === queue_status::STATUS_PROCESSING) {
            if (!empty($task->jobid)) {
                try {
                    service_factory::get_job_service()->cancel_job(
                        $task->jobid,
                        (int) $task->courseid,
                        self::resolve_submitter_userid($task)
                    );
                } catch (\Exception $e) {
                    // Still mark as cancelled and start next so the queue does not get stuck.
                    debugging('Failed to cancel Dixeo job: ' . $e->getMessage(), DEBUG_DEVELOPER);
                }
            }
            $task->status = queue_status::STATUS_CANCELLED;
            $task->timecompleted = time();
            queue_repository::update($task);
            self::schedule_queue_processing((int) $task->courseid);
            return true;
        }

        return false;
    }

    /**
     * Delete a task from the queue (remove from queue or remove from display).
     * Allowed for PENDING, COMPLETED, FAILED, CANCELLED. Not allowed for PROCESSING.
     *
     * @param int $queueid The queue record ID.
     * @return bool True if deleted, false if task not found or status not allowed.
     */
    public static function delete(int $queueid): bool {
        $task = queue_repository::get_by_id($queueid);
        if (!$task) {
            return false;
        }

        if ((int) $task->status === queue_status::STATUS_PROCESSING) {
            return false;
        }

        return queue_repository::delete($queueid);
    }

    /**
     * Check if a course has an active (PROCESSING) job.
     *
     * @param int $courseid The course ID.
     * @return bool True if there is an active job.
     */
    public static function has_active_job(int $courseid): bool {
        return queue_repository::exists_with_status($courseid, queue_status::STATUS_PROCESSING);
    }

    /**
     * Process the next pending generate task: claim it, ensure file sync, then submit to the API.
     *
     * Called from the adhoc queue processor; it switches the session user, so it must only run from
     * CLI (cron or tests). The row is promoted to PROCESSING under a per-course lock before any remote
     * call, so concurrent runs can never submit the same task twice. The user who queued the row is
     * re-authorised, and the sync and submission run as that user, so the job is bound to them.
     * Processes one successful promotion per run; fails refused rows and rows whose sync or submission
     * fails, then moves on to the next.
     *
     * @param int $courseid The course ID.
     * @return array|null Task info with job_id if started, null if nothing was claimed.
     */
    public static function process_next_pending(int $courseid): ?array {
        while (true) {
            $task = self::claim_next_pending($courseid);
            if (!$task) {
                return null;
            }

            $userid = self::resolve_submitter_userid($task);
            $reason = generation_access::denial_reason($userid, $courseid, (string) $task->modulename);
            if ($reason !== null) {
                self::fail_task_with_error($task, (string) $reason, $userid, queue_task_failed::REASON_NOT_ALLOWED);
                continue;
            }

            \core\cron::setup_user(\core_user::get_user($userid, '*', MUST_EXIST));
            try {
                try {
                    service_factory::get_file_sync_service()->ensure_enabled_and_synchronized($courseid, $userid);
                } catch (\Throwable $e) {
                    self::fail_task_with_error(
                        $task,
                        exception_message::format_for_queue($e, 'generationfailed'),
                        $userid,
                        queue_task_failed::REASON_SYNC
                    );
                    continue;
                }

                try {
                    $result = self::submit_to_api(
                        $task->modulename,
                        $task->instructions,
                        $courseid,
                        section_resolver::get_number($courseid, (int) ($task->sectionid ?? 0))
                    );
                } catch (\Throwable $e) {
                    self::fail_task_with_error(
                        $task,
                        exception_message::format_for_queue($e, 'generationfailed'),
                        $userid,
                        queue_task_failed::REASON_SUBMIT
                    );
                    continue;
                }
            } finally {
                \core\cron::setup_user();
            }

            $task->jobid = $result->jobid;
            self::update_task_params($task, ['jobid' => $result->jobid]);
            queue_repository::update($task);

            return [
                'queueid' => (int) $task->id,
                'jobid' => $result->jobid,
                'modulename' => $task->modulename,
                'courseid' => $courseid,
                'sectionid' => $task->sectionid,
                'beforemod' => $task->beforemod,
            ];
        }
    }

    /**
     * Claim the next pending generate task for a course, marking it PROCESSING under a lock.
     *
     * Invalid pending rows (fill, manual, unknown submitter) are failed and skipped. Returns null
     * when the course lock is held elsewhere, another job is already active, or nothing is pending.
     *
     * @param int $courseid The course ID.
     * @return object|null The claimed task, already PROCESSING with an empty jobid, or null.
     */
    private static function claim_next_pending(int $courseid): ?object {
        global $USER;

        $lockfactory = \core\lock\lock_config::get_lock_factory('block_dixeo_modulegen');
        $lock = $lockfactory->get_lock('course_' . $courseid, self::CLAIM_LOCK_TIMEOUT);
        if (!$lock) {
            return null;
        }

        try {
            self::expire_stale(time(), $courseid);
            if (self::has_active_job($courseid)) {
                return null;
            }

            while (true) {
                $task = queue_repository::get_next_pending($courseid, queue_status::STATUS_PENDING);
                if (!$task) {
                    return null;
                }

                $rejection = self::pending_rejection_reason($task);
                if ($rejection !== null) {
                    self::fail_task_with_error($task, $rejection, (int) $USER->id, queue_task_failed::REASON_NOT_ALLOWED);
                    continue;
                }

                $task->status = queue_status::STATUS_PROCESSING;
                $task->timestarted = time();
                queue_repository::update($task);

                return $task;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Reason why a pending row cannot be submitted to the generate API, if any.
     *
     * @param object $task Queue row.
     * @return string|null Error message to store on the row, or null when the row is valid.
     */
    private static function pending_rejection_reason(object $task): ?string {
        // Terminal log rows (fill / manual) must never run through the generate API.
        if (queue_task_mode::is_fill($task->params ?? null)) {
            return get_string('error_invalid_fill_pending', 'block_dixeo_modulegen');
        }
        if (queue_task_mode::is_manual($task->params ?? null)) {
            return get_string('error_invalid_manual_pending', 'block_dixeo_modulegen');
        }
        if (self::resolve_submitter_userid($task) <= 0) {
            return get_string('error_missing_submitter', 'block_dixeo_modulegen');
        }
        return null;
    }

    /**
     * Fail rows that waited or processed for longer than their limit.
     *
     * A PROCESSING row older than {@see self::STALE_PROCESSING_SECS} or a PENDING row older than
     * {@see self::STALE_PENDING_SECS} is failed, so it no longer blocks its course queue and the
     * retention rule for terminal rows applies to it. No remote call is made: a job that old is
     * finished at Dixeo.
     *
     * @param int $now Current time.
     * @param int|null $courseid Only this course, or every course when null.
     * @return int Number of rows failed, at most 500 per call.
     */
    public static function expire_stale(int $now, ?int $courseid = null): int {
        global $USER;

        $tasks = queue_repository::get_stale(
            $now - self::STALE_PROCESSING_SECS,
            $now - self::STALE_PENDING_SECS,
            $courseid,
            self::STALE_BATCH_SIZE
        );
        if ($tasks === []) {
            return 0;
        }

        $error = get_string('error_stale_task', 'block_dixeo_modulegen');
        foreach ($tasks as $task) {
            $task->status = queue_status::STATUS_FAILED;
            $task->timecompleted = $now;
            self::update_task_params($task, ['error' => $error]);
            queue_repository::update($task);
            self::trigger_failed_event($task, (int) ($USER->id ?? 0), queue_task_failed::REASON_STALE);
        }

        return count($tasks);
    }

    /**
     * Mark a task failed with an error message stored in params, and log the failure.
     *
     * @param object $task Queue row.
     * @param string $error Error message.
     * @param int $userid User the task ran for, or the cron user when there is none.
     * @param string $reason One of the queue_task_failed::REASON_* codes.
     * @return void
     */
    private static function fail_task_with_error(object $task, string $error, int $userid, string $reason): void {
        self::finalize_task($task, queue_status::STATUS_FAILED, function ($task) use ($error) {
            self::update_task_params($task, ['error' => $error]);
        });
        self::trigger_failed_event($task, $userid, $reason);
    }

    /**
     * Log a failed queue row, unless its course no longer exists.
     *
     * The event belongs to the course context, so a row whose course was deleted is failed without one.
     *
     * @param object $task Queue row.
     * @param int $userid User the task ran for, or the cron user when there is none.
     * @param string $reason One of the queue_task_failed::REASON_* codes.
     * @return void
     */
    private static function trigger_failed_event(object $task, int $userid, string $reason): void {
        if (!\context_course::instance((int) $task->courseid, IGNORE_MISSING)) {
            return;
        }
        queue_task_failed::create_from_task($task, $userid, $reason)->trigger();
    }

    /**
     * Start the next pending task for a course (synchronous; used in tests).
     *
     * @param int $courseid The course ID.
     * @return array|null Task info with job_id if started, null if no pending tasks.
     */
    public static function start_next(int $courseid): ?array {
        return self::process_next_pending($courseid);
    }

    /**
     * Add a task to the queue with the specified status.
     *
     * Consolidates add_pending() and add_processing() into a single method
     * to eliminate code duplication.
     *
     * @param int $courseid The course ID.
     * @param string $modulename The module type.
     * @param string $instructions The AI instructions.
     * @param int $status The initial task status.
     * @param string|null $jobid The Dixeo job UUID (for processing tasks).
     * @param int|null $sectionid Target course section id.
     * @param int|null $beforemod Course module to insert before.
     * @param string|null $lang Language code.
     * @param int|null $submittedby User who submitted the generate request (for file sync).
     * @return int The queue record ID.
     */
    protected static function add_task(
        int $courseid,
        string $modulename,
        string $instructions,
        int $status,
        ?string $jobid = null,
        ?int $sectionid = null,
        ?int $beforemod = null,
        ?string $lang = null,
        ?int $submittedby = null
    ): int {
        $record = queue_repository::create_base_record(
            $courseid,
            $modulename,
            $instructions,
            $sectionid,
            $beforemod,
            $lang
        );

        $record->status = $status;

        // Set processing-specific fields when job is already submitted.
        if ($jobid !== null) {
            $record->jobid = $jobid;
            $record->params = json_encode(['jobid' => $jobid]);
            $record->timestarted = time();
        } else if ($submittedby !== null && $submittedby > 0) {
            $record->params = json_encode(['submittedby' => $submittedby]);
        }

        return queue_repository::insert($record);
    }

    /**
     * Schedule background queue processing after a terminal state change.
     *
     * @param int $courseid The course ID.
     * @return void
     */
    private static function schedule_queue_processing(int $courseid): void {
        queue_processor::schedule($courseid);
    }

    /**
     * User who queued a row, read from params.submittedby.
     *
     * @param object $task Queue row.
     * @return int User ID or 0 if unknown.
     */
    private static function resolve_submitter_userid(object $task): int {
        if (!empty($task->params)) {
            $params = json_decode($task->params, true);
            if (is_array($params) && !empty($params['submittedby'])) {
                return (int) $params['submittedby'];
            }
        }
        return 0;
    }

    /**
     * Finalize a task with a terminal status.
     *
     * Consolidates common logic between complete() and fail() methods.
     *
     * @param object $task The task record to finalize.
     * @param int $status The terminal status (COMPLETED or FAILED).
     * @param callable|null $customizer Optional callback to apply additional changes.
     */
    private static function finalize_task(object $task, int $status, ?callable $customizer = null): void {
        $task->status = $status;
        $task->timecompleted = time();

        if ($customizer !== null) {
            $customizer($task);
        }

        queue_repository::update($task);
    }

    /**
     * Submit a job to the Dixeo API.
     *
     * Extracted helper to avoid duplicating API service instantiation.
     *
     * @param string $modulename The module type.
     * @param string $instructions The AI instructions.
     * @param int $courseid The course ID.
     * @param int|null $sectionnumber Section number.
     * @return object The API result with jobid.
     * @throws api_exception If API call fails.
     */
    private static function submit_to_api(
        string $modulename,
        string $instructions,
        int $courseid,
        ?int $sectionnumber
    ): object {
        return service_factory::get_module_generation_service()
            ->set_component('block_dixeo_modulegen')
            ->submit_generate_job_for_course(
                $modulename,
                $instructions,
                $courseid,
                $sectionnumber
            );
    }

    /**
     * Update task params JSON field with new values.
     *
     * @param object $task The task record.
     * @param array $updates Key-value pairs to merge into params.
     */
    private static function update_task_params(object $task, array $updates): void {
        $params = $task->params ? json_decode($task->params, true) : [];
        $params = array_merge($params, $updates);
        $task->params = json_encode($params);
    }

    /**
     * Insert a completed fill log row (terminal; does not start queue processing).
     *
     * @param int $courseid Course id.
     * @param string $modulename Dixeo module type identifier.
     * @param string $instructions Fill instructions submitted by the user.
     * @param int $sectionnumber Number of the section the module was placed in.
     * @param int|null $beforemod Insert-before cm id or null.
     * @param int $cmid Created course module id.
     * @param string $displaytitle Display title for the queue row.
     * @param string $summaryraw Fill summary payload stored in params.
     * @param string $filljobid Dixeo fill job id (generated if empty).
     * @param int|null $submittedby User who submitted the fill request (defaults to current user).
     * @return int Inserted queue row id.
     */
    public static function log_fill_completed(
        int $courseid,
        string $modulename,
        string $instructions,
        int $sectionnumber,
        ?int $beforemod,
        int $cmid,
        string $displaytitle,
        string $summaryraw,
        string $filljobid,
        ?int $submittedby = null
    ): int {
        $lang = current_language();
        $title = self::log_title($displaytitle);
        $record = queue_repository::create_base_record(
            $courseid,
            $modulename,
            self::log_text($instructions),
            section_resolver::get_id($courseid, $sectionnumber) ?: null,
            $beforemod,
            $lang
        );
        $record->title = $title;
        $record->status = queue_status::STATUS_COMPLETED;
        $record->cmid = $cmid;
        $jobid = $filljobid !== '' ? $filljobid : \core\uuid::generate();
        $record->jobid = $jobid;
        $record->timecompleted = time();
        $record->params = json_encode(self::fill_params_payload(
            $title,
            self::log_text($summaryraw),
            $jobid,
            null,
            self::resolve_submittedby_for_logging($submittedby)
        ));
        return queue_repository::insert($record);
    }

    /**
     * Insert a completed manual-upload log row (terminal; does not start queue processing).
     *
     * @param int $courseid Course id.
     * @param string $modulename Dixeo module type identifier.
     * @param int $sectionnumber Number of the section the module was placed in.
     * @param int|null $beforemod Insert-before cm id or null.
     * @param int $cmid Created course module id.
     * @param string $displaytitle Display title for the queue row.
     * @param string $filename Uploaded file name stored in params.
     * @param int|null $submittedby User who uploaded the file (defaults to current user).
     * @return int Inserted queue row id.
     */
    public static function log_manual_upload_completed(
        int $courseid,
        string $modulename,
        int $sectionnumber,
        ?int $beforemod,
        int $cmid,
        string $displaytitle,
        string $filename,
        ?int $submittedby = null
    ): int {
        $lang = current_language();
        $title = self::log_title($displaytitle);
        $record = queue_repository::create_base_record(
            $courseid,
            $modulename,
            get_string('queue_manual_upload_label', 'block_dixeo_modulegen'),
            section_resolver::get_id($courseid, $sectionnumber) ?: null,
            $beforemod,
            $lang
        );
        $record->title = $title;
        $record->status = queue_status::STATUS_COMPLETED;
        $record->cmid = $cmid;
        $jobid = \core\uuid::generate();
        $record->jobid = $jobid;
        $record->timecompleted = time();
        $record->params = json_encode(self::manual_params_payload(
            $title,
            $filename,
            $jobid,
            self::resolve_submittedby_for_logging($submittedby)
        ));
        return queue_repository::insert($record);
    }

    /**
     * Insert a failed fill log row (retryable from modulegen UI).
     *
     * @param int $courseid Course id.
     * @param string $modulename Dixeo module type identifier.
     * @param string $instructions Fill instructions submitted by the user.
     * @param int $sectionnumber Number of the section the module was placed in.
     * @param int|null $beforemod Insert-before cm id or null.
     * @param string $displaytitle Display title for the queue row.
     * @param string $summaryraw Fill summary payload stored in params.
     * @param string $filljobid Dixeo fill job id (generated if empty).
     * @param string $errormessage Not stored: the row always records the generic generation failure message.
     * @param int|null $submittedby User who submitted the fill request (defaults to current user).
     * @return int Inserted queue row id.
     */
    public static function log_fill_failed(
        int $courseid,
        string $modulename,
        string $instructions,
        int $sectionnumber,
        ?int $beforemod,
        string $displaytitle,
        string $summaryraw,
        string $filljobid,
        string $errormessage,
        ?int $submittedby = null
    ): int {
        $lang = current_language();
        $title = self::log_title($displaytitle);
        $record = queue_repository::create_base_record(
            $courseid,
            $modulename,
            self::log_text($instructions),
            section_resolver::get_id($courseid, $sectionnumber) ?: null,
            $beforemod,
            $lang
        );
        $record->title = $title;
        $record->status = queue_status::STATUS_FAILED;
        $record->cmid = 0;
        $jobid = $filljobid !== '' ? $filljobid : \core\uuid::generate();
        $record->jobid = $jobid;
        $record->timecompleted = time();
        $record->params = json_encode(self::fill_params_payload(
            $title,
            self::log_text($summaryraw),
            $filljobid !== '' ? $filljobid : $jobid,
            get_string('generationfailed', 'block_dixeo_modulegen'),
            self::resolve_submittedby_for_logging($submittedby)
        ));
        return queue_repository::insert($record);
    }

    /**
     * Claim a failed fill row for retry: mark it PROCESSING and clear the previous error.
     *
     * Callers must hold the per-task lock so two retries cannot claim the same row.
     *
     * @param int $queueid Queue row id.
     * @return bool True when the row was claimed.
     */
    public static function start_fill_retry(int $queueid): bool {
        $task = queue_repository::get_by_id($queueid);
        if (!$task || (int) $task->status !== queue_status::STATUS_FAILED) {
            return false;
        }
        if (!queue_task_mode::is_fill($task->params)) {
            return false;
        }
        $params = $task->params ? json_decode($task->params, true) : [];
        if (!is_array($params)) {
            $params = [];
        }
        unset($params['error']);
        $task->params = json_encode($params);
        $task->status = queue_status::STATUS_PROCESSING;
        // Keep jobid empty: a processing row with a jobid is a generate job awaiting module creation.
        $task->jobid = '';
        $task->timestarted = time();
        $task->timecompleted = 0;
        return queue_repository::update($task);
    }

    /**
     * Mark a fill row being retried completed, and resume queue processing.
     *
     * @param int $queueid Queue row id.
     * @param int $cmid Created course module id.
     * @param string $filljobid Dixeo fill job id to store when non-empty.
     * @return bool True when the row was updated.
     */
    public static function complete_failed_fill_retry(int $queueid, int $cmid, string $filljobid = ''): bool {
        $task = queue_repository::get_by_id($queueid);
        if (!$task || (int) $task->status !== queue_status::STATUS_PROCESSING) {
            return false;
        }
        if (!queue_task_mode::is_fill($task->params)) {
            return false;
        }
        $params = $task->params ? json_decode($task->params, true) : [];
        if (!is_array($params)) {
            $params = [];
        }
        unset($params['error']);
        if ($filljobid !== '') {
            $params['dixeo_jobid'] = $filljobid;
            $task->jobid = $filljobid;
        }
        $task->params = json_encode($params);
        $task->status = queue_status::STATUS_COMPLETED;
        $task->cmid = $cmid;
        $task->timecompleted = time();
        $updated = queue_repository::update($task);
        self::schedule_queue_processing((int) $task->courseid);
        return $updated;
    }

    /**
     * Return a fill row being retried to failed, and resume queue processing.
     *
     * @param int $queueid Queue row id.
     * @param string $error Failure message to store in params.
     * @return bool True when the row was updated.
     */
    public static function fail_fill_retry(int $queueid, string $error): bool {
        $task = queue_repository::get_by_id($queueid);
        if (!$task || (int) $task->status !== queue_status::STATUS_PROCESSING) {
            return false;
        }
        if (!queue_task_mode::is_fill($task->params)) {
            return false;
        }
        self::update_task_params($task, ['error' => $error]);
        $task->status = queue_status::STATUS_FAILED;
        $task->timecompleted = time();
        $updated = queue_repository::update($task);
        self::schedule_queue_processing((int) $task->courseid);
        return $updated;
    }

    /**
     * Title of a log row, cut to the title column.
     *
     * Log rows record what happened and never fail their caller, so values are cut, not refused.
     *
     * @param string $title Display title.
     * @return string Plain text of at most 255 characters.
     */
    private static function log_title(string $title): string {
        return \core_text::substr(clean_param($title, PARAM_TEXT), 0, 255);
    }

    /**
     * Fill instructions or summary of a log row, cut to the Dixeo instructions limit.
     *
     * @param string $text Instructions or summary.
     * @return string Text of at most {@see input_limits::MAX_INSTRUCTIONS_CHARS} characters.
     */
    private static function log_text(string $text): string {
        return \core_text::substr($text, 0, input_limits::MAX_INSTRUCTIONS_CHARS);
    }

    /**
     * Build params JSON payload for a fill queue row.
     *
     * @param string $title Display title.
     * @param string $summary Fill summary text.
     * @param string $dixeojobid Dixeo fill job id.
     * @param string|null $error Optional failure message.
     * @param int $submittedby User who submitted the fill request (0 = omit from payload).
     * @return array<string, mixed>
     */
    private static function fill_params_payload(
        string $title,
        string $summary,
        string $dixeojobid,
        ?string $error,
        int $submittedby = 0
    ): array {
        $p = [
            'mode' => queue_task_mode::MODE_FILL,
            'title' => $title,
            'summary' => $summary,
            'dixeo_jobid' => $dixeojobid,
        ];
        if ($submittedby > 0) {
            $p['submittedby'] = $submittedby;
        }
        if ($error !== null && $error !== '') {
            $p['error'] = $error;
        }
        return $p;
    }

    /**
     * Build params JSON payload for a manual-upload queue row.
     *
     * @param string $title Display title.
     * @param string $filename Uploaded file name.
     * @param string $jobid Queue/Dixeo job id stored in params.
     * @param int $submittedby User who uploaded the file.
     * @return array<string, mixed>
     */
    private static function manual_params_payload(
        string $title,
        string $filename,
        string $jobid,
        int $submittedby = 0
    ): array {
        $p = [
            'mode' => queue_task_mode::MODE_MANUAL,
            'title' => $title,
            'filename' => $filename,
            'dixeo_jobid' => $jobid,
        ];
        if ($submittedby > 0) {
            $p['submittedby'] = $submittedby;
        }
        return $p;
    }

    /**
     * Resolve submitter user id for fill/manual log rows.
     *
     * @param int|null $submittedby Explicit submitter when provided.
     * @return int
     */
    private static function resolve_submittedby_for_logging(?int $submittedby): int {
        global $USER;

        if ($submittedby !== null && $submittedby > 0) {
            return $submittedby;
        }

        return (int) ($USER->id ?? 0);
    }
}
