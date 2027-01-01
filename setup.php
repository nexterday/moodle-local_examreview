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
 * Set up, check and publish a review.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\form\setup_form;
use local_examreview\local\page;
use local_examreview\local\publisher;
use local_examreview\local\readiness;
use local_examreview\local\review_repository;
use local_examreview\output\setup_page;
use local_examreview\output\staff_header;

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$preset = optional_param('preset', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$access = page::open('setup', $id, 'tab_setup');
$access->require('manage');
$url = page::url($access, 'setup');

if ($action !== '' && confirm_sesskey() && $access->review && data_submitted()) {
    $confirmed = optional_param('confirm', false, PARAM_BOOL);
    if (in_array($action, ['publish', 'withdraw', 'delete']) && !$confirmed) {
        $question = setup_page::get_question($access, $action);
        $yes = new single_button(
            page::url($access, 'setup', ['action' => $action, 'confirm' => 1, 'sesskey' => sesskey()]),
            get_string('action_' . $action, 'local_examreview'),
            'post',
            $action === 'publish' ? single_button::BUTTON_PRIMARY : single_button::BUTTON_DANGER
        );
        echo $OUTPUT->header();
        echo $OUTPUT->confirm($question, $yes, $url);
        echo $OUTPUT->footer();
        die;
    }
    setup_page::run($access, $action);
    redirect($url, get_string('done_' . $action, 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$review = $access->review ?? review_repository::blank($access->quiz);
$values = (array) $review->record;
if (!$access->review) {
    // A suggestion to start from, so that nobody has to fill in ten lists of numbers: next workday, for one week.
    $start = usergetdate(strtotime('+1 weekday', \local_examreview\local\util::now()));
    $values['timeopen'] = make_timestamp($start['year'], $start['mon'], $start['mday'], 8);
    $values['timeclose'] = make_timestamp($start['year'], $start['mon'], $start['mday'] + 7, 18);
}
if ($preset !== '' && !$review->is_published()) {
    $values = review_repository::preset($preset) + $values;
}
$room = (bool) array_filter(array_intersect_key($values, array_flip(['usecode', 'usebooking', 'maxminutes', 'networks'])));
$decide = (bool) array_filter(array_intersect_key(
    $values,
    array_flip(['twoperson', 'holdrelease', 'blind', 'showmarkers', 'allowlower'])
));
$custom = [
    'cmid' => $id, 'published' => $review->is_published(), 'mode' => $review->record->mode,
    'room' => $room, 'decide' => $decide,
];
$form = new setup_form($url, $custom, 'post', '', ['class' => 'examreview-form']);
$form->set_data(['id' => $id] + $values);
if (!$review->is_final() && ($data = $form->get_data())) {
    $changes = array_diff_key((array) $data, array_flip(['id', 'revision', 'submitbutton']));
    if (isset($data->instructions)) {
        $changes['instructions'] = \local_examreview\local\util::clean_text((string) $data->instructions, false);
    }
    publisher::save($access, $changes, $access->review ? (int) $data->revision : null);
    $url->set_anchor('examreview-check');
    $text = get_string($review->is_published() ? 'changessaved' : 'saved', $review->is_published() ? 'core' : 'local_examreview');
    redirect($url, $text, null, \core\output\notification::NOTIFY_SUCCESS);
}

$checks = $access->review ? (new readiness($access))->get_checks() : null;
$PAGE->requires->js_call_amd('local_examreview/setup', 'init');
echo $OUTPUT->header();
$head = new staff_header($access, 'setup', $checks);
echo $OUTPUT->render_from_template('local_examreview/staff_header', $head->export_for_template($OUTPUT));
$content = new setup_page($access, $review, $checks, $review->is_final() ? '' : $form->render());
echo $OUTPUT->render_from_template('local_examreview/setup', $content->export_for_template($OUTPUT));
echo $OUTPUT->footer();
