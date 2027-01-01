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
 * All exam reviews of a course.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\access;
use local_examreview\local\course_list;
use local_examreview\local\util;

$id = required_param('id', PARAM_INT);
$course = get_course($id);
require_login($course);
$context = context_course::instance($course->id);

$PAGE->set_url(new moodle_url('/local/examreview/index.php', ['id' => $course->id]));
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('reviews', 'local_examreview'));
$PAGE->set_heading($course->fullname);
if (!access::is_enabled()) {
    throw new moodle_exception('error_disabled', 'local_examreview');
}
$rights = ['review', 'manage', 'viewcases', 'supervise', 'viewlog'];
if (!has_any_capability(array_map(fn($right) => 'local/examreview:' . $right, $rights), $context)) {
    throw new required_capability_exception($context, 'local/examreview:review', 'nopermissions', '');
}

echo $OUTPUT->header();
$rows = [];
foreach (course_list::get_all($course) as $access) {
    $card = (new \local_examreview\output\quiz_card($access))->export_for_template($OUTPUT);
    $card['quiz'] = util::name($access->quiz->name, $access->context());
    $rows[] = $card;
}
echo $OUTPUT->render_from_template('local_examreview/course_list', ['rows' => $rows, 'empty' => !$rows]);
echo $OUTPUT->footer();
