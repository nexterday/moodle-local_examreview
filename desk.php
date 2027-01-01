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
 * All objections of a review.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\case_list;
use local_examreview\local\desk_service;
use local_examreview\local\page;
use local_examreview\local\reply_service;
use local_examreview\output\desk_page;
use local_examreview\output\staff_header;

$id = required_param('id', PARAM_INT);
$filter = optional_param('filter', 'open', PARAM_ALPHA);
$question = optional_param('q', null, PARAM_INT);
$number = optional_param('page', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$filter = isset(case_list::FILTERS[$filter]) ? $filter : 'open';
$params = array_filter(['filter' => $filter, 'q' => $question], fn($value) => $value !== null);
$access = page::open('desk', $id, 'tab_desk', $params);
$access->require('viewcases');
$access->get_review();
$url = page::url($access, 'desk', $params);

if ($action !== '' && data_submitted() && confirm_sesskey()) {
    if ($action === 'release') {
        desk_service::release_all($access);
        redirect($url, get_string('releasing', 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    if ($action === 'finish') {
        desk_service::finish($access);
        redirect($url, get_string('finished', 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    if ($action === 'deletereply') {
        reply_service::delete($access, required_param('reply', PARAM_INT));
        redirect($url);
    }
}

$content = new desk_page($access, $filter, $question, max(0, $number));
$data = $content->export_for_template($OUTPUT);
echo $OUTPUT->header();
$head = new staff_header($access, 'desk');
echo $OUTPUT->render_from_template('local_examreview/staff_header', $head->export_for_template($OUTPUT));
echo $OUTPUT->render_from_template('local_examreview/desk', $data);
if ($question !== null) {
    echo $OUTPUT->paging_bar($content->count(), max(0, $number), desk_page::PAGE, $url);
}
echo $OUTPUT->footer();
