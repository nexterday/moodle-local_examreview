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
 * Overview of all formal reviews in a course category.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\access;
use local_examreview\local\office_list;
use local_examreview\local\review;
use local_examreview\local\util;

$categoryid = optional_param('categoryid', 0, PARAM_INT);
$filter = optional_param('filter', 'running', PARAM_ALPHA);
$number = max(0, optional_param('page', 0, PARAM_INT));
$filter = in_array($filter, office_list::FILTERS) ? $filter : 'running';
require_login();
$context = $categoryid ? context_coursecat::instance($categoryid) : context_system::instance();
require_capability('local/examreview:overview', $context);

$url = new moodle_url('/local/examreview/office.php', array_filter(['categoryid' => $categoryid]) + ['filter' => $filter]);
$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('office', 'local_examreview'));
$PAGE->set_heading($categoryid ? core_course_category::get($categoryid)->get_formatted_name() : $SITE->fullname);
if (!access::is_enabled()) {
    throw new moodle_exception('error_disabled', 'local_examreview');
}

$size = 50;
$list = new office_list($context, $filter);
$limit = office_list::get_limit();
$age = function (int $since): string {
    $days = intdiv(util::now() - $since, DAYSECS);
    return $days ? get_string('numdays', 'core', $days) : get_string('office_today', 'local_examreview');
};
$rows = array_map(function ($row) use ($limit, $age) {
    $state = (new review($row))->get_state();
    $course = context_course::instance($row->courseid);
    return [
        'quiz' => util::name($row->quizname, $course), 'course' => util::name($row->coursename, $course),
        'url' => (new moodle_url('/local/examreview/index.php', ['id' => $row->courseid]))->out(false),
        'state' => get_string('state_' . $state, 'local_examreview'),
        'dates' => $row->timeopen ? util::span((int) $row->timeopen, (int) $row->timeclose) : '',
        'total' => (int) $row->total, 'waiting' => (int) $row->waiting,
        'age' => $row->oldest ? $age((int) $row->oldest) : '',
        'overdue' => $row->oldest && $row->oldest < $limit,
    ];
}, $list->get($number * $size, $size));
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_examreview/office', [
    'filters' => array_map(fn($name) => [
        'name' => get_string('office_' . $name, 'local_examreview'), 'active' => $name === $filter,
        'url' => (new moodle_url($url, ['filter' => $name]))->out(false),
    ], office_list::FILTERS),
    'rows' => array_values($rows), 'paging' => $OUTPUT->paging_bar($list->count(), $number, $size, $url),
]);
echo $OUTPUT->footer();
