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
 * Corrects a faulty question for everybody.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\correction_service;
use local_examreview\local\page;
use local_examreview\output\correct_page;
use local_examreview\output\staff_header;

$id = required_param('id', PARAM_INT);
$question = optional_param('q', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$access = page::open('correct', $id, 'tab_correct', $question ? ['q' => $question] : []);
correction_service::require_right($access);
$review = $access->get_review();
$url = page::url($access, 'correct');

$typed = $plan = null;
$error = '';
if ($action === 'undo' && data_submitted() && confirm_sesskey()) {
    correction_service::undo($access, required_param('correction', PARAM_INT));
    redirect($url, get_string('undostarted', 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
}
if ($question && in_array($action, ['preview', 'start']) && data_submitted() && confirm_sesskey()) {
    $points = unformat_float(optional_param('points', '', PARAM_RAW_TRIMMED), true);
    $typed = (object) [
        'kind' => optional_param('kind', '', PARAM_ALPHA), 'answers' => optional_param_array('answers', [], PARAM_ALPHANUM),
        'points' => is_float($points) ? $points : '', 'reason' => optional_param('reason', '', PARAM_RAW),
    ];
    try {
        $key = optional_param('key', '', PARAM_ALPHANUM);
        if ($action === 'start' && correction_service::start($access, $question, $typed, $key)) {
            redirect($url, get_string('correctstarted', 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
        $plan = correction_service::plan($access, $question, correction_service::check($typed));
        // Marks or the form have changed since the preview, so the person has to see the new numbers first.
        $error = $action === 'start' ? get_string('error_correctplan', 'local_examreview') : '';
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}

$content = new correct_page($access, $question, $typed, $plan, $error);
$data = $content->export_for_template($OUTPUT);
if (!$question && array_filter(array_column($data['corrections'], 'running'))) {
    $PAGE->set_periodic_refresh_delay(15);
}
echo $OUTPUT->header();
$head = new staff_header($access, 'correct');
echo $OUTPUT->render_from_template('local_examreview/staff_header', $head->export_for_template($OUTPUT));
echo $OUTPUT->render_from_template('local_examreview/correct', $data);
echo $OUTPUT->footer();
