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
 * The reviews of a course.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Finds the reviews of a course the present person has something to do with.
 */
final class course_list {
    /**
     * Whether the link in the navigation makes sense.
     *
     * @param \stdClass $course the course
     * @return bool
     */
    public static function is_visible(\stdClass $course): bool {
        global $DB;
        // Asked on every page of the course, so one query has to be enough.
        $context = \context_course::instance($course->id);
        $staff = has_capability('local/examreview:manage', $context);
        if (!$staff && !has_any_capability(['local/examreview:review', 'local/examreview:viewcases'], $context)) {
            return false;
        }
        return $DB->record_exists_select(
            'local_examreview',
            'courseid = ?' . ($staff ? '' : ' AND state <> ?'),
            $staff ? [$course->id] : [$course->id, review::DRAFT]
        );
    }

    /**
     * All reviews of the course for the present person.
     *
     * @param \stdClass $course the course
     * @return access[]
     */
    public static function get_all(\stdClass $course): array {
        global $DB, $USER;
        $quizzes = $DB->get_records_menu('local_examreview', ['courseid' => $course->id], 'timeopen, id', 'id, quizid');
        $cms = get_fast_modinfo($course)->get_instances_of('quiz');
        $result = [];
        foreach ($quizzes as $quizid) {
            if (empty($cms[$quizid]) || !$cms[$quizid]->uservisible) {
                continue;
            }
            $access = access::from_cm((int) $cms[$quizid]->id);
            $hidden = ['notpublished', 'notallowed', 'noattempt'];
            if ($access->is_staff() || !in_array($access->get_status((int) $USER->id)->code, $hidden)) {
                $result[] = $access;
            }
        }
        return $result;
    }
}
