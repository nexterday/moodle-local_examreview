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
 * Learning review: try wrong questions again.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\exam_view;
use local_examreview\local\page;
use local_examreview\local\practice_service;
use local_examreview\output\practice_page;

$id = required_param('id', PARAM_INT);
$attemptid = optional_param('attempt', 0, PARAM_INT);
$slot = optional_param('q', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$params = array_filter(['attempt' => $attemptid, 'q' => $slot]);
$access = page::open('practice', $id, 'practice', $params);
$PAGE->set_cacheable(false);
if (!has_capability('local/examreview:review', $access->context(), null, false)) {
    throw new required_capability_exception($access->context(), 'local/examreview:review', 'nopermissions', '');
}
$attempts = $access->get_attempts((int) $USER->id);
if ($attemptid && !isset($attempts[$attemptid])) {
    throw new moodle_exception('error_noattempt', 'local_examreview');
}
$attempt = $attemptid ? $attempts[$attemptid] : (reset($attempts) ?: null);
if (!$access->review || $access->review->is_formal() || !$access->get_status((int) $USER->id, $attempt)->is_ok()) {
    // The other page explains what is missing, and when to come back.
    redirect(page::url($access, 'view', $attemptid ? ['attempt' => $attemptid] : []));
}

$object = $access->get_attempt((int) $attempt->id);
$practice = new practice_service($access, $object);
if ($action !== '' && $slot && data_submitted() && confirm_sesskey()) {
    $url = page::url($access, 'practice', ['attempt' => $attempt->id, 'q' => $slot]);
    $text = '';
    try {
        switch ($action) {
            case 'start':
                $practice->start($slot);
                break;
            case 'check':
                $practice->answer($slot);
                break;
            case 'reveal':
                $practice->reveal($slot);
                break;
            case 'describe':
                $note = optional_param('note', '', PARAM_RAW);
                $practice->describe($slot, optional_param('cause', '', PARAM_ALPHA), $note);
                $text = get_string('practice_saved', 'local_examreview');
                break;
            case 'aside':
                $practice->put_aside($slot, optional_param('aside', false, PARAM_BOOL));
                break;
            case 'ask':
                $practice->ask($slot, optional_param('text', '', PARAM_RAW));
                $text = get_string('ask_sent', 'local_examreview');
                break;
        }
    } catch (moodle_exception $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect($url, $text, null, \core\output\notification::NOTIFY_SUCCESS);
}

$view = new exam_view($access, $object);
$content = new practice_page($access, $practice, $view, $slot);
if ($content->istry) {
    $practice->prepare_try($content->get_current());
} else if ($content->slot) {
    $view->prepare_page($content->slot);
}
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_examreview/practice', $content->export_for_template($OUTPUT));
echo $content->slot ? $view->rewrite_addresses($OUTPUT->footer(), $content->slot) : $OUTPUT->footer();
