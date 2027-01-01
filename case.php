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
 * One objection: look, decide, next.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\case_list;
use local_examreview\local\desk_service;
use local_examreview\local\exam_view;
use local_examreview\local\page;
use local_examreview\local\reply_service;
use local_examreview\output\case_page;

$id = required_param('id', PARAM_INT);
$caseid = required_param('case', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$access = page::open('case', $id, 'tab_desk', ['case' => $caseid]);
$PAGE->set_cacheable(false);
$access->require('viewcases');
$case = case_list::get_one($access, $caseid);
$url = page::url($access, 'case', ['case' => $caseid]);

$typed = null;
$error = '';
if ($action === 'reopen' && data_submitted() && confirm_sesskey()) {
    desk_service::reopen($access, $caseid);
    redirect($url);
}
if ($action === 'save' && data_submitted() && confirm_sesskey()) {
    $mark = unformat_float(optional_param('mark', '', PARAM_RAW_TRIMMED), true);
    $before = optional_param('markbefore', '', PARAM_RAW_TRIMMED);
    $typed = (object) [
        'outcome' => optional_param('outcome', '', PARAM_ALPHA), 'mark' => is_float($mark) ? $mark : null,
        'markbefore' => is_numeric($before) ? (float) $before : null, 'reason' => optional_param('reason', '', PARAM_RAW),
        'note' => optional_param('note', '', PARAM_RAW), 'revision' => required_param('revision', PARAM_INT),
    ];
    try {
        // The next case is looked for before this one is settled, while its question is still known.
        $next = optional_param('next', false, PARAM_BOOL) ? case_list::get_next($access, $case) : 0;
        $result = desk_service::save($access, $caseid, $typed);
        if (optional_param('keep', false, PARAM_BOOL)) {
            reply_service::add($access, $typed->reason);
        }
        $url = $next ? page::url($access, 'case', ['case' => $next]) : page::url($access, 'desk');
        redirect($url, get_string('saved_' . $result, 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
        $case = case_list::get_one($access, $caseid);
    }
}

$view = new exam_view($access, $access->get_attempt((int) $case->attemptid), true, case_list::is_blind($access, $case));
if ($case->slot) {
    $view->prepare_page((int) $case->slot);
}
$content = new case_page($access, $case, $view, $typed, $error);
$PAGE->requires->js_call_amd('local_examreview/case', 'init');
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_examreview/case', $content->export_for_template($OUTPUT));
echo $case->slot ? $view->rewrite_addresses($OUTPUT->footer(), (int) $case->slot) : $OUTPUT->footer();
