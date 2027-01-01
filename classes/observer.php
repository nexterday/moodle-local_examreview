<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Follows what is deleted elsewhere.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview;

use local_examreview\local\life;
use local_examreview\local\review;
use local_examreview\local\review_repository;

/**
 * Keeps the tables of the plugin in step with quizzes, attempts, groups and people.
 */
final class observer {
    /**
     * A quiz was deleted.
     *
     * @param \core\event\course_module_deleted $event the event
     */
    public static function module_deleted(\core\event\course_module_deleted $event): void {
        if ($event->other['modulename'] === 'quiz') {
            $review = review_repository::from_quiz((int) $event->other['instanceid']);
            if ($review) {
                life::delete_review($review->get_id());
            }
        }
    }

    /**
     * A course was deleted. Moodle sends no events for its activities.
     *
     * @param \core\event\course_deleted $event the event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        foreach ($DB->get_fieldset_select('local_examreview', 'id', 'courseid = ?', [$event->objectid]) as $id) {
            life::delete_review((int) $id);
        }
    }

    /**
     * An attempt was deleted.
     *
     * @param \mod_quiz\event\attempt_deleted $event the event
     */
    public static function attempt_deleted(\mod_quiz\event\attempt_deleted $event): void {
        $review = review_repository::from_quiz((int) $event->other['quizid']);
        if ($review) {
            life::delete_attempt($review, (int) $event->objectid);
        }
    }

    /**
     * A course was reset. The quiz deletes all attempts at once and sends no event for them.
     *
     * @param \core\event\course_reset_ended $event the event
     */
    public static function course_reset(\core\event\course_reset_ended $event): void {
        global $DB;
        $options = $event->other['reset_options'];
        if (empty($options['reset_quiz_attempts'])) {
            return;
        }
        // Moodle fills in the difference only after it has noted the options of the event.
        $start = (int) ($options['reset_start_date'] ?? 0);
        $shift = $start ? $start - (int) ($options['reset_start_date_old'] ?? $start) : 0;
        foreach ($DB->get_records('local_examreview', ['courseid' => $event->courseid]) as $row) {
            life::reset_review(new review($row), $shift);
        }
    }

    /**
     * A group was deleted, and its own dates with it.
     *
     * @param \core\event\group_deleted $event the event
     */
    public static function group_deleted(\core\event\group_deleted $event): void {
        global $DB;
        $DB->delete_records('local_examreview_window', ['groupid' => $event->objectid]);
    }

    /**
     * A person was deleted: seats become free. Objections stay until their time is over, as the attempts do.
     *
     * @param \core\event\user_deleted $event the event
     */
    public static function user_deleted(\core\event\user_deleted $event): void {
        global $DB;
        $DB->delete_records('local_examreview_booking', ['userid' => $event->objectid]);
        $DB->delete_records('local_examreview_window', ['userid' => $event->objectid]);
    }
}
