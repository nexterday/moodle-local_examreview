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
 * The class in a learning review.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\class_service;
use local_examreview\local\page;
use local_examreview\output\class_page;
use local_examreview\output\staff_header;

$id = required_param('id', PARAM_INT);
$question = optional_param('q', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$access = page::open('classview', $id, 'tab_classview');
$access->require('viewcases');
if ($access->get_review()->is_formal()) {
    redirect(page::url($access, 'desk'));
}

$typed = $error = '';
if ($action === 'answer' && data_submitted() && confirm_sesskey()) {
    $typed = optional_param('text', '', PARAM_RAW);
    try {
        $count = class_service::answer($access, $question, $typed);
        $text = get_string('answer_sent', 'local_examreview', $count);
        redirect(page::url($access, 'classview'), $text, null, \core\output\notification::NOTIFY_SUCCESS);
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}

$data = (new class_page($access, $question, $typed, $error))->export_for_template($OUTPUT);
echo $OUTPUT->header();
$head = new staff_header($access, 'classview');
echo $OUTPUT->render_from_template('local_examreview/staff_header', $head->export_for_template($OUTPUT));
echo $OUTPUT->render_from_template('local_examreview/class', $data);
echo $OUTPUT->footer();
