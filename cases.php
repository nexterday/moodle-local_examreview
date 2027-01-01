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
 * The objections of a student.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\case_service;
use local_examreview\local\page;
use local_examreview\output\cases_page;

$id = required_param('id', PARAM_INT);
$attemptid = optional_param('attempt', 0, PARAM_INT);
$slot = optional_param('q', null, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$access = page::open('cases', $id, 'mycases', array_filter(['attempt' => $attemptid, 'q' => $slot], fn($value) => $value !== null));
$PAGE->set_cacheable(false);
require_capability('local/examreview:review', $access->context(), null, false);
$attempts = $access->get_attempts((int) $USER->id);
if (!$attempts || ($attemptid && !isset($attempts[$attemptid]))) {
    throw new moodle_exception('error_noattempt', 'local_examreview');
}
$attemptid = $attemptid ?: (int) reset($attempts)->id;
if (!$access->get_review()->is_published() || !$access->get_review()->is_formal()) {
    // The page of the exam gives the reason.
    redirect(page::url($access, 'view'));
}

$error = '';
$typed = null;
if ($action !== '' && $slot !== null && data_submitted() && confirm_sesskey()) {
    $url = page::url($access, 'cases', ['attempt' => $attemptid, 'q' => $slot]);
    try {
        if ($action === 'withdraw') {
            case_service::withdraw($access, $attemptid, $slot);
            redirect($url, get_string('object_takenback', 'local_examreview'));
        }
        $typed = ['reason' => optional_param('reason', '', PARAM_ALPHA), 'text' => optional_param('text', '', PARAM_RAW)];
        $case = case_service::submit($access, $attemptid, $slot, $typed['reason'], $typed['text']);
        if ($access->get_status((int) $USER->id, $attempts[$attemptid])->is_ok() && $slot) {
            // Back to the question, where the student was.
            $url = page::url($access, 'view', ['attempt' => $attemptid, 'q' => $slot]);
        }
        $note = get_string('object_sent', 'local_examreview', $case->receipt);
        redirect($url, $note, null, \core\output\notification::NOTIFY_SUCCESS);
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}

$attempt = $access->get_attempt($attemptid);
$cases = case_service::get_for_attempt($access->get_review(), $attemptid);
if ($slot && (!in_array($slot, $attempt->get_slots()) || !$attempt->is_real_question($slot))) {
    throw new moodle_exception('error_noquestion', 'local_examreview');
}
if ($slot === 0 && !isset($cases[0]) && !$access->get_review()->is_on('allowwhole')) {
    throw new moodle_exception('error_noquestion', 'local_examreview');
}
if ($typed && (!isset($cases[$slot]) || in_array($cases[$slot]->state, case_service::WRITABLE))) {
    // Nothing that was typed gets lost when it could not be sent.
    $cases[$slot] = (object) ($typed + (array) ($cases[$slot] ?? [
        'slot' => $slot, 'state' => case_service::DRAFT, 'revision' => 0, 'timemodified' => time(),
    ]));
}
$PAGE->requires->js_call_amd('local_examreview/objection', 'init');
$content = new cases_page($access, $attempt, $cases, $slot, $error);
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_examreview/cases', $content->export_for_template($OUTPUT));
echo $OUTPUT->footer();
