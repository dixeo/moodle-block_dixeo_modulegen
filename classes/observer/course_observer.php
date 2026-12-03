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
 * Event observer removing the queue rows of a deleted course.
 *
 * @package    block_dixeo_modulegen
 * @copyright  2026 Edunao SAS (contact@edunao.com)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_dixeo_modulegen\observer;

use block_dixeo_modulegen\queue_repository;
use core\event\course_deleted;

/**
 * Removes the queue rows of a deleted course.
 *
 * The privacy provider reaches queue rows through the course context, so rows left behind by a deleted
 * course could no longer be exported or deleted. The rows are removed locally only: a job still running
 * at Dixeo may finish, but its result is never applied.
 */
class course_observer {
    /**
     * Delete every queue row of the deleted course.
     *
     * @param course_deleted $event The event.
     * @return void
     */
    public static function course_deleted(course_deleted $event): void {
        queue_repository::delete_for_course((int) $event->objectid);
    }
}
