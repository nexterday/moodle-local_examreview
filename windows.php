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
 * Own dates of people and groups.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\form\window_form;
use local_examreview\local\page;
use local_examreview\local\util;
use local_examreview\local\window_service;
use local_examreview\output\staff_header;

$id = required_param('id', PARAM_INT);
$delete = optional_param('delete', 0, PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$access = page::open('windows', $id, 'tab_windows');
$access->require('manage');
$review = $access->get_review();
$url = page::url($access, 'windows');

if ($delete && data_submitted() && confirm_sesskey()) {
    window_service::delete($access, $delete);
    redirect($url, get_string('windowdeleted', 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$defaults = [
    'timeopen' => $review->get_int('timeopen') ?: util::now() + DAYSECS,
    'timeclose' => $review->get_int('timeclose') ?: util::now() + 2 * DAYSECS,
    'timeobject' => $review->get_object_deadline() ?: util::now() + 2 * DAYSECS,
    'maxminutes' => $review->get_int('maxminutes'),
];
$form = new window_form($url, [
    'cmid' => $id, 'people' => window_service::get_people($access), 'groups' => window_service::get_groups($access),
    'defaults' => $defaults,
]);
if (!$review->is_final() && ($data = $form->get_data())) {
    $data->userid = $data->who === 'user' ? (int) $data->userid : 0;
    window_service::save($access, $data);
    redirect($url, get_string('windowsaved', 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$rows = [];
foreach (window_service::get_list($access) as $row) {
    $rows[] = [
        'id' => $row->id,
        'name' => $row->userid ? fullname($row) : util::name((string) $row->groupname, $access->context()),
        'group' => !$row->userid,
        'dates' => util::span((int) $row->timeopen, (int) $row->timeclose),
        'deadline' => util::date((int) $row->timeobject ?: (int) $row->timeclose),
        'reason' => (string) $row->reason,
        'cmid' => $id,
        'sesskey' => sesskey(),
        'open' => !$review->is_final(),
    ];
}
echo $OUTPUT->header();
$head = new staff_header($access, 'windows');
echo $OUTPUT->render_from_template('local_examreview/staff_header', $head->export_for_template($OUTPUT));
echo $OUTPUT->render_from_template('local_examreview/windows', [
    'rows' => $rows, 'empty' => !$rows, 'form' => $review->is_final() ? '' : $form->render(),
]);
echo $OUTPUT->footer();
