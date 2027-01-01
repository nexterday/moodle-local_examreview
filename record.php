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
 * Record of a review: who did what and when.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\page;
use local_examreview\local\record;
use local_examreview\local\record_export;
use local_examreview\local\util;
use local_examreview\output\staff_header;

$id = required_param('id', PARAM_INT);
$person = optional_param('person', 0, PARAM_INT);
$number = max(0, optional_param('page', 0, PARAM_INT));
$format = optional_param('format', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$access = page::open('record', $id, 'tab_record', array_filter(['person' => $person, 'page' => $number]));
$access->require('viewlog');
$export = new record_export($access, $person);

if (in_array($format, ['csv', 'pdf'])) {
    require_sesskey();
    \core\session\manager::write_close();
    core_php_time_limit::raise();
    raise_memory_limit(MEMORY_EXTRA);
    \local_examreview\event\record_exported::create([
        'objectid' => $access->get_review()->get_id(), 'context' => $access->context(),
        'relateduserid' => $person ?: null, 'other' => ['format' => $format],
    ])->trigger();
    $content = $format === 'csv' ? $export->to_csv() : $export->to_pdf();
    $quizname = util::name($access->quiz->name, $access->context());
    $name = clean_filename(get_string('record_file', 'local_examreview', $quizname) . ".$format");
    send_file($content, $name, 0, 0, true, true, $format === 'csv' ? 'text/csv' : 'application/pdf');
}

$size = 50;
$check = record::verify($access->get_review()->get_id());
$people = $export->get_people();
$url = page::url($access, 'record', array_filter(['person' => $person]));
$data = [
    'cmid' => $id, 'person' => $person, 'sesskey' => sesskey(), 'hidden' => $export->ishidden, 'broken' => !$check->ok,
    'check' => get_string($check->ok ? 'record_chain_ok' : 'record_chain_broken', 'local_examreview', $check),
    'people' => array_map(
        fn($key, $name) => ['id' => $key, 'name' => $name, 'selected' => $key === $person],
        array_keys($people),
        $people
    ),
    'rows' => array_map(
        fn($row) => array_combine(['time', 'who', 'action', 'student', 'question', 'detail'], $row),
        $export->get_log($number * $size, $size, true)
    ),
    'paging' => $OUTPUT->paging_bar($export->count_log(), $number, $size, $url),
];
echo $OUTPUT->header();
$head = new staff_header($access, 'record');
echo $OUTPUT->render_from_template('local_examreview/staff_header', $head->export_for_template($OUTPUT));
echo $OUTPUT->render_from_template('local_examreview/record', $data);
echo $OUTPUT->footer();
