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
 * A student looks at the own marked exam.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\case_service;
use local_examreview\local\exam_view;
use local_examreview\local\page;
use local_examreview\local\room;
use local_examreview\local\slot_service;
use local_examreview\local\util;
use local_examreview\local\visit;
use local_examreview\output\exam_page;

$id = required_param('id', PARAM_INT);
$attemptid = optional_param('attempt', 0, PARAM_INT);
$slot = optional_param('q', 0, PARAM_INT);
$lost = optional_param('lost', false, PARAM_BOOL);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$params = array_filter(['attempt' => $attemptid, 'q' => $slot, 'lost' => (int) $lost]);
$access = page::open('view', $id, 'pluginname', $params);
$PAGE->set_cacheable(false);
$userid = (int) $USER->id;

$attempts = $access->get_attempts($userid);
if (!$attempts && $access->can('manage')) {
    redirect(page::url($access, 'setup'));
}
if (!has_capability('local/examreview:review', $access->context(), null, false)) {
    throw new required_capability_exception($access->context(), 'local/examreview:review', 'nopermissions', '');
}
// Somebody else's number in the address is treated like a number that does not exist.
if ($attemptid && !isset($attempts[$attemptid])) {
    throw new moodle_exception('error_noattempt', 'local_examreview');
}
$attempt = $attemptid ? $attempts[$attemptid] : (reset($attempts) ?: null);
$status = $access->get_status($userid, $attempt);

$code = optional_param('code', '', PARAM_RAW_TRIMMED);
if ($status->code === 'code' && $code !== '' && data_submitted() && confirm_sesskey()) {
    $url = page::url($access, 'view', $params);
    try {
        room::enter($access, $code);
    } catch (moodle_exception $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect($url);
}

if (!$status->is_ok()) {
    $data = [
        'title' => $status->get_title(), 'text' => $status->get_next(),
    ];
    if ($access->review?->is_formal() && !in_array($status->code, ['notpublished', 'notallowed', 'noattempt'])) {
        $window = $access->get_window($userid);
        $data['facts'] = [
            ['name' => get_string('timeopen', 'local_examreview'), 'value' => util::date($window->timeopen)],
            ['name' => get_string('timeclose', 'local_examreview'), 'value' => util::date($window->timeclose)],
        ];
        if ((string) $access->review->record->place !== '') {
            $data['facts'][] = ['name' => get_string('place', 'local_examreview'), 'value' => $access->review->record->place];
        }
        if ($slot = $access->needs_booking($userid) ? slot_service::get_own($access->review, $userid) : null) {
            $data['facts'] = [
                ['name' => get_string('slot_mine', 'local_examreview'),
                    'value' => util::span((int) $slot->timestart, (int) $slot->timeend), ],
                ['name' => get_string('place', 'local_examreview'), 'value' => $slot->room ?: $access->review->record->place],
            ];
        }
        $data['hasfacts'] = true;
        $data['instructions'] = util::text_html($access->review->record->instructions);
    }
    if (in_array($status->code, ['notbooked', 'slotearly', 'slotlate']) && slot_service::can_book($access, $userid)) {
        $data['bookurl'] = page::url($access, 'book')->out(false);
        $data['booktext'] = get_string($status->code === 'notbooked' ? 'book' : 'book_other', 'local_examreview');
        $data['bookfirst'] = $status->code !== 'slotearly';
    }
    if ($status->code === 'code') {
        $data['code'] = ['action' => page::url($access, 'view', $params)->out(false), 'sesskey' => sesskey()];
    }
    if ($attempt) {
        $cases = $access->review?->is_formal() ? case_service::get_for_attempt($access->review, (int) $attempt->id) : [];
        $late = in_array($status->code, ['late', 'slotlate', 'timeup']) && !$access->get_object_block($userid, $attempt);
        if ($access->review?->is_published() && ($cases || $late)) {
            $data['casesurl'] = page::url($access, 'cases', ['attempt' => $attempt->id])->out(false);
            $data['casestext'] = get_string($cases ? 'mycases' : 'mycases_new', 'local_examreview');
        }
    }
    $data['backurl'] = (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false);
    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('local_examreview/status', $data);
    echo $OUTPUT->footer();
    die;
}

if (!$access->review->is_formal()) {
    redirect(page::url($access, 'practice', $params));
}

$view = new exam_view($access, $access->get_attempt((int) $attempt->id));
visit::note($access, (int) $attempt->id, $userid);
$exam = new exam_page($access, $view, $slot, $lost);
if ($exam->slot) {
    $view->prepare_page($exam->slot);
}
$PAGE->requires->js_call_amd('local_examreview/exam', 'init');
$PAGE->requires->js_call_amd('local_examreview/objection', 'init');
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_examreview/exam', $exam->export_for_template($OUTPUT));
// Scripts of questions are printed with the footer and hold addresses of pictures too.
echo $exam->slot ? $view->rewrite_addresses($OUTPUT->footer(), $exam->slot) : $OUTPUT->footer();
