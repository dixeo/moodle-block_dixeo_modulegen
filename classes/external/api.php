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
 * Unified external API for the Dixeo Module Generator block.
 *
 * Consolidates all web service functions:
 * - submit_generation: Queue a new module generation
 * - get_queue_status: Get tasks and stats for a course
 * - update_task: Fail or cancel a task
 * - create_module_for_task: Idempotently create a module for a completed job
 * - retry_fill_task: Retry a failed fill-mode queue row
 *
 * @package    block_dixeo_modulegen
 * @copyright  2026 Edunao SAS (contact@edunao.com)
 * @author     Josemaria Bolanos <admin@mako.digital>
 * @author     Pierre FACQ <pierre.facq@edunao.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_dixeo_modulegen\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use block_dixeo_modulegen\queue_service;
use block_dixeo_modulegen\queue_repository;
use block_dixeo_modulegen\queue_presenter;
use block_dixeo_modulegen\queue_status;
use block_dixeo_modulegen\queue_task_mode;
use block_dixeo_modulegen\section_resolver;
use block_dixeo_modulegen\event\fill_task_retried;
use block_dixeo_modulegen\event\queue_task_cancelled;
use block_dixeo_modulegen\event\queue_task_completed;
use block_dixeo_modulegen\event\queue_task_deleted;
use block_dixeo_modulegen\event\queue_task_failed;
use block_dixeo_modulegen\event\queue_task_submitted;
use block_dixeo_modulegen\local\exception_message;
use local_dixeo\api\exception\api_exception;
use local_dixeo\external\create_module_from_job;
use local_dixeo\external\service_factory;
use local_dixeo\external\traits\capability_check;
use local_dixeo\service\module_addinstance_service;
use local_dixeo\util\generated_text;
use local_dixeo\util\input_limits;

/**
 * Unified external API class for module generation.
 *
 * Provides all web service functions for the block:
 * - submit_generation: Queue a new module generation request
 * - get_queue_status: Get tasks and statistics for a course
 * - update_task: Fail or cancel a task
 *
 * All methods include proper parameter validation, capability checks,
 * and standardized error handling.
 *
 * @package    block_dixeo_modulegen
 * @copyright  2026 Edunao SAS (contact@edunao.com)
 * @author     Josemaria Bolanos <admin@mako.digital>
 * @author     Pierre FACQ <pierre.facq@edunao.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api extends external_api {
    use capability_check;

    /** @var string[] create_module_from_job error codes after which the job can never create the activity. */
    private const TERMINAL_CREATE_ERRORS = ['module_type_mismatch', 'no_creation_instructions', 'dsl_execution_error'];

    /**
     * Validate course access and capabilities.
     *
     * Ensures the user is logged into the course and has manageactivities capability.
     * Sets PAGE context for security and correct output during the request. Endpoints
     * that send data to Dixeo or create activities use validate_course_capability(),
     * which also requires Dixeo to be on; this check lets teachers see, cancel and
     * remove queue rows while Dixeo is off.
     *
     * @param int $courseid The course ID.
     * @return \context_course The course context.
     * @throws \required_capability_exception If user lacks capability.
     */
    private static function validate_course_access(int $courseid): \context_course {
        global $PAGE;
        require_course_login($courseid);
        $context = \context_course::instance($courseid);
        self::validate_context($context);
        $PAGE->set_context($context);
        require_capability('local/dixeo:generate', $context);
        require_capability('moodle/course:manageactivities', $context);
        return $context;
    }

    /**
     * Require an installed, supported activity type the user may add.
     *
     * @param int $courseid Course that will own the activity.
     * @param string $type Dixeo module type from the request or queue row.
     * @return string Moodle activity plugin name.
     * @throws \moodle_exception When the type is not allowed.
     * @throws \required_capability_exception When mod/<type>:addinstance is missing.
     */
    private static function authorised_generation_module(int $courseid, string $type): string {
        $module = service_factory::get_module_types_service()->resolve_generation_module($type);
        if ($module === null) {
            throw new \moodle_exception('error_unsupported_module', 'block_dixeo_modulegen', '', $type);
        }
        module_addinstance_service::require_for_course($courseid, $module);
        return $module;
    }

    /**
     * Create a standardized error response for submit_generation.
     *
     * Matches the structure defined in submit_generation_returns().
     *
     * @param string $code Error code for programmatic handling.
     * @param string $message Human-readable error message.
     * @return array Standardized error response structure.
     */
    private static function create_error_response(string $code, string $message): array {
        return [
            'success' => false,
            'queueid' => 0,
            'jobid' => '',
            'status' => 'error',
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }

    /**
     * Create a standardized error response for update_task.
     *
     * Matches the structure defined in update_task_returns().
     *
     * @param string $message Human-readable error message.
     * @return array Standardized error response structure.
     */
    private static function create_update_error_response(string $message): array {
        return [
            'success' => false,
            'message' => $message,
        ];
    }

    // Submit generation: queue a new module generation request.

    /**
     * Parameters for submit_generation.
     *
     * @return external_function_parameters
     */
    public static function submit_generation_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'modulename' => new external_value(PARAM_ALPHANUMEXT, 'Module type to generate'),
            'instructions' => new external_value(PARAM_RAW, 'Instructions for the AI'),
            'sectionid' => new external_value(PARAM_INT, 'Target course section id (0 = last section)', VALUE_DEFAULT, 0),
            'beforemod' => new external_value(PARAM_INT, 'Insert before this module ID', VALUE_DEFAULT, 0),
            'lang' => new external_value(PARAM_LANG, 'Language code', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Submit a module generation request.
     *
     * Inserts a PENDING queue row and schedules background processing (file sync then API submit).
     * Returns immediately with status queued; jobid is empty until the processor runs.
     *
     * @param int $courseid The course ID.
     * @param string $modulename The module type to generate.
     * @param string $instructions Instructions for the AI.
     * @param int|null $sectionid Target course section id.
     * @param int|null $beforemod Course module ID to insert before.
     * @param string|null $lang Language code for content.
     * @return array Result with queue_id, empty job_id, and status queued.
     */
    public static function submit_generation(
        int $courseid,
        string $modulename,
        string $instructions,
        ?int $sectionid = 0,
        ?int $beforemod = 0,
        ?string $lang = null
    ): array {
        global $USER;

        // Validate parameters.
        $params = self::validate_parameters(self::submit_generation_parameters(), [
            'courseid' => $courseid,
            'modulename' => $modulename,
            'instructions' => $instructions,
            'sectionid' => $sectionid,
            'beforemod' => $beforemod,
            'lang' => $lang,
        ]);

        self::validate_course_capability($params['courseid'], true);

        $instructions = trim((string) $params['instructions']);
        if ($instructions === '') {
            throw new \invalid_parameter_exception('instructions');
        }
        input_limits::require_max_chars(
            $instructions,
            input_limits::MAX_INSTRUCTIONS_CHARS,
            'error:instructions_too_long',
            'local_dixeo'
        );

        try {
            self::authorised_generation_module((int) $params['courseid'], (string) $params['modulename']);

            $result = queue_service::submit(
                $params['courseid'],
                $params['modulename'],
                $instructions,
                $params['sectionid'] ?: null,
                $params['beforemod'] ?: null,
                $params['lang']
            );

            $task = queue_repository::get_by_id((int) $result['queueid']);
            if ($task) {
                queue_task_submitted::create_from_task($task, (int) $USER->id)->trigger();
            }

            return [
                'success' => true,
                'queueid' => $result['queueid'],
                'jobid' => $result['jobid'] ?? '',
                'status' => $result['status'],
            ];
        } catch (api_exception $e) {
            return self::create_error_response(
                $e->get_error_code(),
                exception_message::format_for_client($e, 'error_queue_failed')
            );
        } catch (\Throwable $e) {
            return self::create_error_response(
                'submission_failed',
                exception_message::format_for_client($e, 'error_queue_failed')
            );
        }
    }

    /**
     * Return values for submit_generation.
     *
     * @return external_single_structure
     */
    public static function submit_generation_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether submission succeeded'),
            'queueid' => new external_value(PARAM_INT, 'Queue record ID'),
            'jobid' => new external_value(PARAM_RAW, 'Dixeo job UUID (empty if queued)', VALUE_DEFAULT, ''),
            'status' => new external_value(PARAM_TEXT, 'Status: queued on success, or error'),
            'error' => new external_single_structure([
                'code' => new external_value(PARAM_TEXT, 'Error code'),
                'message' => new external_value(PARAM_TEXT, 'Error message'),
            ], 'Error details', VALUE_OPTIONAL),
        ]);
    }

    // Get queue status: tasks and statistics for a course.

    /**
     * Parameters for get_queue_status.
     *
     * @return external_function_parameters
     */
    public static function get_queue_status_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
        ]);
    }

    /**
     * Get queue status including tasks and statistics.
     *
     * @param int $courseid The course ID.
     * @return array Tasks list and statistics.
     */
    public static function get_queue_status(int $courseid): array {
        $params = self::validate_parameters(self::get_queue_status_parameters(), [
            'courseid' => $courseid,
        ]);

        self::validate_course_access($params['courseid']);

        // Fetch raw tasks and format them for display.
        $rawtasks = queue_repository::get_all_by_course($params['courseid']);
        $tasks = queue_presenter::format_tasks($rawtasks);

        // Aggregate status counts into statistics.
        $statuscounts = queue_repository::get_status_counts($params['courseid']);
        $stats = queue_presenter::calculate_statistics($statuscounts);

        return [
            'tasks' => $tasks,
            'stats' => $stats,
        ];
    }

    /**
     * Return values for get_queue_status.
     *
     * @return external_single_structure
     */
    public static function get_queue_status_returns(): external_single_structure {
        $task = new external_single_structure([
            'id' => new external_value(PARAM_INT, 'Task ID'),
            'courseid' => new external_value(PARAM_INT, 'Course ID', VALUE_OPTIONAL),
            'modulename' => new external_value(PARAM_TEXT, 'Module type'),
            'title' => new external_value(PARAM_TEXT, 'Module title', VALUE_OPTIONAL),
            'instructions' => new external_value(PARAM_RAW, 'AI instructions', VALUE_OPTIONAL),
            'status' => new external_value(PARAM_INT, 'Status code'),
            'statuslabel' => new external_value(PARAM_TEXT, 'Status label', VALUE_OPTIONAL),
            'jobid' => new external_value(PARAM_RAW, 'Dixeo job UUID', VALUE_OPTIONAL),
            'cmid' => new external_value(PARAM_INT, 'Created module ID', VALUE_OPTIONAL),
            'sectionid' => new external_value(PARAM_INT, 'Target course section id', VALUE_OPTIONAL),
            'beforemod' => new external_value(PARAM_INT, 'Insert before module', VALUE_OPTIONAL),
            'link' => new external_value(PARAM_URL, 'Link to created module', VALUE_OPTIONAL),
            'displaytitle' => new external_value(PARAM_TEXT, 'Display title (New MODULETYPE or activity title)', VALUE_OPTIONAL),
            'completedonshort' => new external_value(PARAM_TEXT, 'Short completion date for completed tasks', VALUE_OPTIONAL),
            'timestamp' => new external_value(PARAM_TEXT, 'Display timestamp', VALUE_OPTIONAL),
            'timecreated' => new external_value(PARAM_INT, 'Creation time', VALUE_OPTIONAL),
            'timestarted' => new external_value(PARAM_INT, 'Start time', VALUE_OPTIONAL),
            'timecompleted' => new external_value(PARAM_INT, 'Completion time', VALUE_OPTIONAL),
            'sortorder' => new external_value(PARAM_INT, 'Sort order (deprecated)', VALUE_OPTIONAL),
            'lang' => new external_value(PARAM_TEXT, 'Language', VALUE_OPTIONAL),
            'queuemode' => new external_value(PARAM_ALPHA, 'Task mode: generate, fill, or manual', VALUE_OPTIONAL),
        ], 'Task record');

        $stats = new external_single_structure([
            'active' => new external_value(PARAM_INT, 'Active/queued tasks count (pending + processing)'),
            'errors' => new external_value(PARAM_INT, 'Tasks needing attention (failed + cancelled)'),
        ]);

        return new external_single_structure([
            'tasks' => new external_multiple_structure($task),
            'stats' => $stats,
        ]);
    }

    // Update task: fail or cancel a task.

    /**
     * Parameters for update_task.
     *
     * @return external_function_parameters
     */
    public static function update_task_parameters(): external_function_parameters {
        return new external_function_parameters([
            'queueid' => new external_value(PARAM_INT, 'Queue record ID'),
            'action' => new external_value(PARAM_ALPHA, 'Action: fail or cancel'),
            'cmid' => new external_value(PARAM_INT, 'Ignored', VALUE_DEFAULT, 0),
            'error' => new external_value(PARAM_RAW, 'Ignored: the stored failure message is generic', VALUE_DEFAULT, ''),
            'jobid' => new external_value(
                PARAM_TEXT,
                'Job UUID required for fail',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Update a task status (fail or cancel).
     *
     * A fail is applied only when Dixeo reports the job failed or cancelled, or when the row is
     * stale; it then schedules the next pending task. Modules are created by create_module_for_task().
     *
     * @param int $queueid The queue record ID.
     * @param string $action The action: fail or cancel.
     * @param int $cmid Ignored.
     * @param string $error Ignored: the stored failure message is generic.
     * @param string $jobid Job UUID correlating to the processing task (required for fail).
     * @return array Result with success status.
     */
    public static function update_task(
        int $queueid,
        string $action,
        int $cmid = 0,
        string $error = '',
        string $jobid = ''
    ): array {
        global $USER;

        $params = self::validate_parameters(self::update_task_parameters(), [
            'queueid' => $queueid,
            'action' => $action,
            'cmid' => $cmid,
            'error' => $error,
            'jobid' => $jobid,
        ]);

        // Get task to verify course access.
        $task = queue_repository::get_by_id($params['queueid']);
        if (!$task) {
            return self::create_update_error_response('Task not found');
        }

        self::validate_course_access($task->courseid);

        switch ($params['action']) {
            case 'fail':
                $validationerror = self::validate_fail_transition($task, $params['jobid']);
                if ($validationerror !== null) {
                    return self::create_update_error_response($validationerror);
                }
                if (!self::job_may_be_failed($task)) {
                    return self::create_update_error_response('The job has not failed');
                }
                // Do not persist client-supplied remote/API error text on the queue row.
                if (
                    !queue_service::fail(
                        $params['queueid'],
                        get_string('generationfailed', 'block_dixeo_modulegen')
                    )
                ) {
                    return self::create_update_error_response('Cannot fail this task');
                }
                $failed = queue_repository::get_by_id($params['queueid']);
                if ($failed) {
                    queue_task_failed::create_from_task($failed, (int) $USER->id)->trigger();
                }
                break;

            case 'cancel':
                $success = queue_service::cancel($params['queueid']);
                if ($success) {
                    $cancelled = queue_repository::get_by_id($params['queueid']);
                    if ($cancelled) {
                        queue_task_cancelled::create_from_task($cancelled, (int) $USER->id)->trigger();
                    }
                }
                return [
                    'success' => $success,
                    'message' => $success ? 'Task cancelled' : 'Cannot cancel this task',
                ];

            default:
                return self::create_update_error_response('Invalid action: ' . $params['action']);
        }

        return [
            'success' => true,
            'message' => 'Task updated',
        ];
    }

    /**
     * Ensure fail only applies to processing tasks with a matching jobid.
     *
     * @param \stdClass $task Queue row.
     * @param string $jobid Caller-supplied job UUID.
     * @return string|null Error message, or null when valid.
     */
    private static function validate_fail_transition(\stdClass $task, string $jobid): ?string {
        if ((int) $task->status !== queue_status::STATUS_PROCESSING) {
            return 'Invalid task state for this action';
        }

        $taskjobid = trim((string) ($task->jobid ?? ''));
        if ($taskjobid === '') {
            return 'Task has no jobid';
        }

        if (trim($jobid) === '' || trim($jobid) !== $taskjobid) {
            return 'jobid mismatch';
        }

        return null;
    }

    /**
     * Whether a processing row may be failed on the client's report.
     *
     * Dixeo must report the job failed or cancelled, or the row must be older than
     * {@see queue_service::STALE_PROCESSING_SECS}. When the job status cannot be read, only a stale
     * row may be failed.
     *
     * @param \stdClass $task Processing queue row with a jobid.
     * @return bool
     */
    private static function job_may_be_failed(\stdClass $task): bool {
        global $USER;

        if ((int) $task->timestarted < time() - queue_service::STALE_PROCESSING_SECS) {
            return true;
        }

        try {
            $status = service_factory::get_job_service()->get_job_status(
                (string) $task->jobid,
                (int) $task->courseid,
                (int) $USER->id
            );
        } catch (\Throwable $e) {
            return false;
        }

        return $status->is_failed() || $status->status === 'cancelled';
    }

    /**
     * Return values for update_task.
     *
     * @return external_single_structure
     */
    public static function update_task_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether update succeeded'),
            'message' => new external_value(PARAM_TEXT, 'Result message', VALUE_OPTIONAL),
            'next_task' => new external_single_structure([
                'queueid' => new external_value(PARAM_INT, 'Next task queue ID'),
                'jobid' => new external_value(PARAM_RAW, 'Next task job UUID'),
                'modulename' => new external_value(PARAM_TEXT, 'Module type'),
                'courseid' => new external_value(PARAM_INT, 'Course ID'),
                'sectionid' => new external_value(PARAM_INT, 'Target course section id', VALUE_OPTIONAL),
                'beforemod' => new external_value(PARAM_INT, 'Insert before module', VALUE_OPTIONAL),
            ], 'Next task that was started', VALUE_OPTIONAL),
        ]);
    }

    // Create module for task: atomically create the module for a PROCESSING row.

    /**
     * Parameters for create_module_for_task.
     *
     * @return external_function_parameters
     */
    public static function create_module_for_task_parameters(): external_function_parameters {
        return new external_function_parameters([
            'queueid' => new external_value(PARAM_INT, 'Queue record ID'),
        ]);
    }

    /**
     * Create the Moodle module for a completed generate job, exactly once.
     *
     * Multiple clients (tabs, pages) may poll the same PROCESSING row and all
     * request creation when the remote job completes. This method serialises
     * creation with a lock and re-checks the row state under it, so only the
     * first caller creates the module; later callers get the existing cmid.
     *
     * @param int $queueid The queue record ID.
     * @return array success, cmid, sectionid, sectionnumber, alreadycreated, message, and retry when
     *     the job status could not be read and the row stays PROCESSING
     */
    public static function create_module_for_task(int $queueid): array {
        global $USER;

        $params = self::validate_parameters(self::create_module_for_task_parameters(), [
            'queueid' => $queueid,
        ]);

        $task = queue_repository::get_by_id($params['queueid']);
        if (!$task) {
            return ['success' => false, 'cmid' => 0, 'alreadycreated' => false, 'message' => 'Task not found'];
        }

        self::validate_course_capability((int) $task->courseid, true);

        $lockfactory = \core\lock\lock_config::get_lock_factory('block_dixeo_modulegen');
        $lock = $lockfactory->get_lock('createtask_' . $params['queueid'], 60);
        if (!$lock) {
            return [
                'success' => false,
                'cmid' => 0,
                'alreadycreated' => false,
                'message' => 'Module creation is already in progress',
            ];
        }

        try {
            // Re-read under the lock: another caller may have finished meanwhile.
            $task = queue_repository::get_by_id($params['queueid']);
            if (!$task) {
                return ['success' => false, 'cmid' => 0, 'alreadycreated' => false, 'message' => 'Task not found'];
            }

            $sectionid = (int) ($task->sectionid ?? 0);
            $sectionnumber = section_resolver::get_number((int) $task->courseid, $sectionid);

            if ((int) $task->status === queue_status::STATUS_COMPLETED && !empty($task->cmid)) {
                return [
                    'success' => true,
                    'cmid' => (int) $task->cmid,
                    'sectionid' => $sectionid,
                    'sectionnumber' => $sectionnumber,
                    'alreadycreated' => true,
                    'message' => '',
                ];
            }

            if ((int) $task->status !== queue_status::STATUS_PROCESSING || empty($task->jobid)) {
                return [
                    'success' => false,
                    'cmid' => 0,
                    'alreadycreated' => false,
                    'message' => 'Task is not awaiting module creation',
                ];
            }

            // A type that is no longer supported can never be created, so the row is closed. A caller
            // without addinstance gets an error and the row stays for a teacher who may add it.
            $moodlemodule = service_factory::get_module_types_service()->resolve_generation_module((string) $task->modulename);
            if ($moodlemodule === null) {
                $errmsg = get_string('error_unsupported_module', 'block_dixeo_modulegen', (string) $task->modulename);
                self::fail_and_log($params['queueid'], $errmsg, queue_task_failed::REASON_NOT_ALLOWED);
                return ['success' => false, 'cmid' => 0, 'alreadycreated' => false, 'message' => $errmsg];
            }
            module_addinstance_service::require_for_course((int) $task->courseid, $moodlemodule);

            $result = create_module_from_job::execute(
                (string) $task->jobid,
                (int) $task->courseid,
                $sectionnumber,
                !empty($task->beforemod) ? (int) $task->beforemod : null,
                null,
                null,
                (string) $task->modulename
            );

            if (empty($result['success']) || empty($result['cmid'])) {
                $errorcode = (string) ($result['errorcode'] ?? '');
                if (!in_array($errorcode, self::TERMINAL_CREATE_ERRORS, true)) {
                    // The job status could not be read or the job is not finished: the client keeps
                    // polling, and an abandoned row expires.
                    return [
                        'success' => false,
                        'cmid' => 0,
                        'alreadycreated' => false,
                        'message' => get_string('error_job_status_unavailable', 'block_dixeo_modulegen'),
                        'retry' => true,
                    ];
                }
                if (!empty($result['errormessage'])) {
                    debugging(
                        'create_module_for_task failed: ' . (string) $result['errormessage'],
                        DEBUG_DEVELOPER
                    );
                }
                $errmsg = get_string('generationfailed', 'block_dixeo_modulegen');
                $reason = $errorcode === 'module_type_mismatch'
                    ? queue_task_failed::REASON_TYPE_MISMATCH
                    : queue_task_failed::REASON_CREATE;
                self::fail_and_log($params['queueid'], $errmsg, $reason);
                return ['success' => false, 'cmid' => 0, 'alreadycreated' => false, 'message' => $errmsg];
            }

            if (queue_service::complete($params['queueid'], (int) $result['cmid'])) {
                $completed = queue_repository::get_by_id($params['queueid']);
                if ($completed) {
                    queue_task_completed::create_from_task($completed, (int) $USER->id, (int) $result['cmid'])->trigger();
                }
            }

            return [
                'success' => true,
                'cmid' => (int) $result['cmid'],
                'sectionid' => $sectionid,
                'sectionnumber' => $sectionnumber,
                'alreadycreated' => false,
                'message' => '',
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Fail a processing row and log the failure for the current user.
     *
     * @param int $queueid Queue row id.
     * @param string $error Message stored on the row.
     * @param string $reason One of the queue_task_failed::REASON_* codes.
     * @return void
     */
    private static function fail_and_log(int $queueid, string $error, string $reason): void {
        global $USER;

        if (!queue_service::fail($queueid, $error)) {
            return;
        }
        $failed = queue_repository::get_by_id($queueid);
        if ($failed) {
            queue_task_failed::create_from_task($failed, (int) $USER->id, $reason)->trigger();
        }
    }

    /**
     * Return values for create_module_for_task.
     *
     * @return external_single_structure
     */
    public static function create_module_for_task_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the module exists for this task'),
            'cmid' => new external_value(PARAM_INT, 'Created course module id (0 on failure)'),
            'sectionid' => new external_value(PARAM_INT, 'Target course section id', VALUE_OPTIONAL),
            'sectionnumber' => new external_value(PARAM_INT, 'Number of the section the module was placed in', VALUE_OPTIONAL),
            'alreadycreated' => new external_value(PARAM_BOOL, 'True if another caller already created the module'),
            'message' => new external_value(PARAM_RAW, 'Error message or empty', VALUE_DEFAULT, ''),
            'retry' => new external_value(
                PARAM_BOOL,
                'True when the row is unchanged and creation may be asked again',
                VALUE_OPTIONAL
            ),
        ]);
    }

    // Retry fill task: retry failed fill-mode row (Dixeo fill_module + create).

    /**
     * Parameters for retry_fill_task.
     *
     * @return external_function_parameters
     */
    public static function retry_fill_task_parameters(): external_function_parameters {
        return new external_function_parameters([
            'queueid' => new external_value(PARAM_INT, 'Queue record ID'),
            'courseid' => new external_value(PARAM_INT, 'Course ID (must match task)'),
        ]);
    }

    /**
     * Retry a failed fill task (params.mode = fill).
     *
     * @param int $queueid Queue row id.
     * @param int $courseid Course id.
     * @return array success, message, cmid
     */
    public static function retry_fill_task(int $queueid, int $courseid): array {
        global $USER;

        $params = self::validate_parameters(self::retry_fill_task_parameters(), [
            'queueid' => $queueid,
            'courseid' => $courseid,
        ]);

        $task = queue_repository::get_by_id($params['queueid']);
        if (!$task || (int) $task->courseid !== $params['courseid']) {
            return [
                'success' => false,
                'message' => get_string('retry_fill_notfound', 'block_dixeo_modulegen'),
                'cmid' => 0,
            ];
        }

        self::validate_course_capability($params['courseid'], true);

        if ((int) $task->status !== queue_status::STATUS_FAILED) {
            return [
                'success' => false,
                'message' => get_string('retry_fill_notfailed', 'block_dixeo_modulegen'),
                'cmid' => 0,
            ];
        }
        if (!queue_task_mode::is_fill($task->params ?? null)) {
            return [
                'success' => false,
                'message' => get_string('retry_fill_notfill', 'block_dixeo_modulegen'),
                'cmid' => 0,
            ];
        }

        // Claim the row before any remote call, so a concurrent retry cannot create a second module.
        if (!self::claim_failed_fill_task($params['queueid'])) {
            return [
                'success' => false,
                'message' => get_string('retry_fill_notfailed', 'block_dixeo_modulegen'),
                'cmid' => 0,
            ];
        }

        $p = $task->params ? json_decode($task->params, true) : [];
        $p = is_array($p) ? $p : [];
        $rawtitle = isset($p['title']) ? trim((string) $p['title']) : trim((string) ($task->title ?? ''));
        $summary = isset($p['summary']) ? trim((string) $p['summary']) : '';
        $filldisplay = $rawtitle !== '' ? $rawtitle : get_string('filltask_defaulttitle', 'block_dixeo_modulegen');
        $nameoverride = $rawtitle !== '' ? $rawtitle : null;
        $beforemod = !empty($task->beforemod) ? (int) $task->beforemod : null;

        $out = self::run_fill_retry_pipeline(
            (string) $task->modulename,
            (string) $task->instructions,
            (int) $task->courseid,
            section_resolver::get_number((int) $task->courseid, (int) ($task->sectionid ?? 0)),
            $beforemod,
            $filldisplay,
            $nameoverride,
            $summary
        );

        if (!empty($out['success']) && !empty($out['cmid'])) {
            queue_service::complete_failed_fill_retry(
                $params['queueid'],
                (int) $out['cmid'],
                (string) ($out['fill_jobid'] ?? '')
            );
            $updated = queue_repository::get_by_id($params['queueid']);
            if ($updated) {
                fill_task_retried::create_from_task($updated, (int) $USER->id, (int) $out['cmid'])->trigger();
            }
            return [
                'success' => true,
                'message' => '',
                'cmid' => (int) $out['cmid'],
            ];
        }

        // Always finalize: the claimed row must never stay processing after the pipeline returns.
        $errormessage = !empty($out['error'])
            ? (string) $out['error']
            : get_string('retry_fill_failed', 'block_dixeo_modulegen');
        if (queue_service::fail_fill_retry($params['queueid'], $errormessage)) {
            $failed = queue_repository::get_by_id($params['queueid']);
            if ($failed) {
                queue_task_failed::create_from_task(
                    $failed,
                    (int) $USER->id,
                    (string) ($out['reason'] ?? queue_task_failed::REASON_SUBMIT)
                )->trigger();
            }
        }

        return [
            'success' => false,
            'message' => $errormessage,
            'cmid' => 0,
        ];
    }

    /**
     * Return values for retry_fill_task.
     *
     * @return external_single_structure
     */
    public static function retry_fill_task_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether fill succeeded'),
            'message' => new external_value(PARAM_RAW, 'Error or empty', VALUE_DEFAULT, ''),
            'cmid' => new external_value(PARAM_INT, 'Created course module id on success'),
        ]);
    }

    /**
     * Mark a failed fill row as processing under a per-task lock.
     *
     * @param int $queueid Queue row id.
     * @return bool False when the lock is held elsewhere or the row is no longer a failed fill.
     */
    private static function claim_failed_fill_task(int $queueid): bool {
        $lockfactory = \core\lock\lock_config::get_lock_factory('block_dixeo_modulegen');
        $lock = $lockfactory->get_lock('task_' . $queueid, 0);
        if (!$lock) {
            return false;
        }

        try {
            return queue_service::start_fill_retry($queueid);
        } finally {
            $lock->release();
        }
    }

    /**
     * Run fill_module job, wait, create activity (used for fill retry only).
     *
     * @param string $modulename Dixeo module type identifier.
     * @param string $instructions Fill instructions.
     * @param int $courseid Course id.
     * @param int $sectionnumber Course section number.
     * @param int|null $beforemod Insert-before cm id or null.
     * @param string $filldisplaytitle Display title used for the fill job.
     * @param string|null $nameoverride Optional activity name override.
     * @param string $summaryraw Fill summary payload.
     * @return array{success: bool, cmid: int, error: string, fill_jobid: string, reason: string} The reason is a
     *     queue_task_failed::REASON_* code when the fill failed.
     */
    private static function run_fill_retry_pipeline(
        string $modulename,
        string $instructions,
        int $courseid,
        int $sectionnumber,
        ?int $beforemod,
        string $filldisplaytitle,
        ?string $nameoverride,
        string $summaryraw
    ): array {
        global $USER;

        $moduleservice = service_factory::get_module_generation_service()
            ->set_component('block_dixeo_modulegen');
        $jobservice = service_factory::get_job_service();
        $filljobid = '';
        $reason = queue_task_failed::REASON_NOT_ALLOWED;
        try {
            self::authorised_generation_module($courseid, $modulename);

            $reason = queue_task_failed::REASON_SYNC;
            service_factory::get_file_sync_service()->ensure_enabled_and_synchronized(
                $courseid,
                (int) $USER->id
            );

            $reason = queue_task_failed::REASON_SUBMIT;
            $operation = $moduleservice->submit_fill_job_for_course(
                $modulename,
                $instructions,
                $courseid,
                $sectionnumber,
                $filldisplaytitle,
                $summaryraw
            );
            $filljobid = (string) ($operation->jobid ?? '');

            $waitresult = $jobservice->wait_for_job($operation->jobid, 'fill_module', $courseid, (int) $USER->id);
            if (!$waitresult->is_completed()) {
                return [
                    'success' => false,
                    'cmid' => 0,
                    'error' => get_string('retry_fill_timeout', 'block_dixeo_modulegen'),
                    'fill_jobid' => $filljobid,
                    'reason' => $reason,
                ];
            }

            $reason = queue_task_failed::REASON_CREATE;
            $introoverride = generated_text::to_html($summaryraw);

            $result = create_module_from_job::execute(
                $operation->jobid,
                $courseid,
                $sectionnumber,
                $beforemod,
                $nameoverride,
                $introoverride,
                $modulename
            );

            if (empty($result['success'])) {
                if (($result['errorcode'] ?? '') === 'module_type_mismatch') {
                    $reason = queue_task_failed::REASON_TYPE_MISMATCH;
                }
                return [
                    'success' => false,
                    'cmid' => 0,
                    'error' => get_string('retry_fill_createfailed', 'block_dixeo_modulegen'),
                    'fill_jobid' => $filljobid,
                    'reason' => $reason,
                ];
            }

            return [
                'success' => true,
                'cmid' => (int) ($result['cmid'] ?? 0),
                'error' => '',
                'fill_jobid' => $filljobid,
                'reason' => '',
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'cmid' => 0,
                'error' => exception_message::format_for_client($e, 'retry_fill_failed'),
                'fill_jobid' => $filljobid,
                'reason' => $reason,
            ];
        }
    }

    // Delete task: remove a task from the queue (database).

    /**
     * Parameters for delete_task.
     *
     * @return external_function_parameters
     */
    public static function delete_task_parameters(): external_function_parameters {
        return new external_function_parameters([
            'queueid' => new external_value(PARAM_INT, 'Queue record ID'),
        ]);
    }

    /**
     * Delete a task. Allowed for queued, completed, failed, cancelled. Not for processing.
     *
     * @param int $queueid The queue record ID.
     * @return array Result with success and message.
     */
    public static function delete_task(int $queueid): array {
        global $USER;

        $params = self::validate_parameters(self::delete_task_parameters(), [
            'queueid' => $queueid,
        ]);

        $task = queue_repository::get_by_id($params['queueid']);
        if (!$task) {
            return ['success' => false, 'message' => 'Task not found'];
        }

        self::validate_course_access($task->courseid);

        $success = queue_service::delete($params['queueid']);

        if ($success) {
            queue_task_deleted::create_from_task($task, (int) $USER->id)->trigger();
        }

        return [
            'success' => $success,
            'message' => $success ? 'Task removed' : 'Cannot remove this task',
        ];
    }

    /**
     * Return values for delete_task.
     *
     * @return external_single_structure
     */
    public static function delete_task_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether delete succeeded'),
            'message' => new external_value(PARAM_TEXT, 'Result message'),
        ]);
    }
}
