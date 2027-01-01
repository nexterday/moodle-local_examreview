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
 * Open points of a student in all learning reviews of a course.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\access;
use local_examreview\local\course_list;
use local_examreview\local\page;
use local_examreview\local\practice_service;
use local_examreview\local\util;

$id = required_param('id', PARAM_INT);
$course = get_course($id);
require_login($course);
$context = context_course::instance($course->id);

$PAGE->set_url(new moodle_url('/local/examreview/points.php', ['id' => $course->id]));
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('points', 'local_examreview'));
$PAGE->set_heading($course->fullname);
if (!access::is_enabled()) {
    throw new moodle_exception('error_disabled', 'local_examreview');
}
if (!has_capability('local/examreview:review', $context, null, false)) {
    throw new required_capability_exception($context, 'local/examreview:review', 'nopermissions', '');
}

$groups = [];
foreach (course_list::get_all($course) as $access) {
    $attempts = $access->get_attempts((int) $USER->id);
    $attempt = reset($attempts);
    if (!$attempt || $access->get_review()->is_formal() || !$access->get_status((int) $USER->id, $attempt)->is_ok()) {
        continue;
    }
    $practice = new practice_service($access, $access->get_attempt((int) $attempt->id));
    $open = array_filter($practice->get_questions(), fn($question) => $question->open);
    if ($open) {
        $groups[] = [
            'quiz' => util::name($access->quiz->name, $access->context()),
            'rows' => array_values(array_map(fn($question) => [
                'title' => get_string('exam_question', 'local_examreview', $question->number),
                'cause' => $question->row && $question->row->cause
                    ? get_string('cause_' . $question->row->cause, 'local_examreview') : '',
                'note' => $question->row ? util::text_html((string) $question->row->note) : '',
                'url' => page::url($access, 'practice', ['attempt' => $attempt->id, 'q' => $question->slot])->out(false),
            ], $open)),
        ];
    }
}
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_examreview/points', ['groups' => $groups]);
echo $OUTPUT->footer();
