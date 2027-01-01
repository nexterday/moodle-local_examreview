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
 * Functions Moodle calls by their name.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_examreview\local\access;
use local_examreview\local\exam_view;
use local_examreview\local\publisher;
use local_examreview\local\review;
use local_examreview\local\review_repository;

/**
 * Sends a file of a question, under the same rules as the page that shows it.
 *
 * @param stdClass $course the course
 * @param stdClass|null $cm course module of the quiz
 * @param context $context context of the quiz
 * @param string $filearea always "question"
 * @param array $args context, component, area, usage, slot, and the rest as the question engine writes it
 * @param bool $forcedownload whether the browser has to save the file
 * @param array $options more options
 * @return bool false when there is no such file
 */
function local_examreview_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    global $DB, $USER;
    if ($context->contextlevel !== CONTEXT_MODULE || !$cm || $filearea !== 'question' || count($args) < 7) {
        return false;
    }
    require_login($course, false, $cm);
    $access = access::from_cm((int) $cm->id);
    $contextid = (int) array_shift($args);
    $component = clean_param(array_shift($args), PARAM_COMPONENT);
    $area = clean_param(array_shift($args), PARAM_AREA);
    $usage = (int) array_shift($args);
    $slot = (int) array_shift($args);
    $row = $DB->get_record('quiz_attempts', ['uniqueid' => $usage, 'quiz' => $access->quiz->id]);
    if (!$row || !access::is_enabled() || !$access->review) {
        return false;
    }
    $own = (int) $row->userid === (int) $USER->id;
    $staff = !$own && $access->can('viewcases') && $access->can_see_person((int) $row->userid);
    if (!$staff && !($own && $access->get_status((int) $USER->id, $row)->is_ok())) {
        return false;
    }
    $view = new exam_view($access, $access->get_attempt((int) $row->id), $staff);
    $file = $view->get_file($contextid, $component, $area, $slot, $args);
    if (!$file) {
        return false;
    }
    $harmless = file_mimetype_in_typegroup($file->get_mimetype(), ['web_image', 'audio', 'video']);
    if (str_starts_with($area, 'response_') && !$harmless) {
        // A file somebody has handed in could be a web page with a script.
        $forcedownload = true;
    }
    // Never kept by the browser: once the window has closed, the same address has to show nothing.
    send_stored_file($file, 0, 0, $forcedownload, ['cacheability' => 'private'] + $options);
}

/**
 * Sends a file of a second try. The question engine calls this for usages of this plugin.
 *
 * @param stdClass $course the course
 * @param context $context context of the file
 * @param string $component component of the file
 * @param string $filearea area of the file
 * @param int $qubaid the usage
 * @param int $slot the question in the usage
 * @param array $args item number, folders and file name
 * @param bool $forcedownload whether the browser has to save the file
 * @param array $options more options
 */
function local_examreview_question_pluginfile(
    $course,
    $context,
    $component,
    $filearea,
    $qubaid,
    $slot,
    $args,
    $forcedownload,
    array $options = []
) {
    global $DB, $USER;
    $row = $DB->get_record('local_examreview_practice', ['qubaid' => $qubaid, 'userid' => $USER->id]);
    $review = $row ? review_repository::from_id((int) $row->reviewid) : null;
    if (!$review || !access::is_enabled()) {
        send_file_not_found();
    }
    $access = access::from_review($review);
    require_login($access->course, false, $access->cm);
    $attempt = $DB->get_record('quiz_attempts', ['id' => $row->attemptid, 'userid' => $USER->id]);
    if (!$attempt || $review->is_formal() || !$access->get_status((int) $USER->id, $attempt)->is_ok()) {
        send_file_not_found();
    }
    $practice = new \local_examreview\local\practice_service($access, $access->get_attempt((int) $attempt->id));
    if (!$practice->can_see_file($row, $component, $filearea, $args, $forcedownload)) {
        send_file_not_found();
    }
    $file = get_file_storage()->get_file_by_hash(sha1("/$context->id/$component/$filearea/" . implode('/', $args)));
    if (!$file || $file->is_directory()) {
        send_file_not_found();
    }
    send_stored_file($file, 0, 0, $forcedownload, ['cacheability' => 'private'] + $options);
}

/**
 * Adds the review to the navigation of a quiz, for staff.
 *
 * @param settings_navigation $settings the navigation
 * @param context|null $context context of the page
 */
function local_examreview_extend_settings_navigation(settings_navigation $settings, ?context $context) {
    global $PAGE;
    if (!$context || $context->contextlevel !== CONTEXT_MODULE || !$PAGE->cm || $PAGE->cm->modname !== 'quiz') {
        return;
    }
    $node = $settings->find('modulesettings', navigation_node::TYPE_SETTING);
    if (!$node || !access::is_enabled()) {
        return;
    }
    // Runs on every page of a quiz, also during an attempt: no query, and nothing for students.
    $url = null;
    if (has_capability('local/examreview:manage', $context)) {
        $url = new moodle_url('/local/examreview/setup.php', ['id' => $PAGE->cm->id]);
    } else if (has_any_capability(['local/examreview:supervise', 'local/examreview:viewcases'], $context)) {
        // Staff who do not set up the review get the first page that is theirs, if the review has one.
        $url = \local_examreview\output\staff_header::get_first_url(access::from_cm((int) $PAGE->cm->id));
    }
    if ($url) {
        $node->add(get_string('pluginname', 'local_examreview'), $url, navigation_node::TYPE_SETTING, null, 'local_examreview');
    }
}

/**
 * Adds the list of reviews to the navigation of a course, when there is something to see.
 *
 * @param navigation_node $navigation the navigation
 * @param stdClass $course the course
 * @param context $context context of the course
 */
function local_examreview_extend_navigation_course(navigation_node $navigation, stdClass $course, context $context) {
    if (!access::is_enabled() || !\local_examreview\local\course_list::is_visible($course)) {
        return;
    }
    $navigation->add(
        get_string('reviews', 'local_examreview'),
        new moodle_url('/local/examreview/index.php', ['id' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_examreview',
        new pix_icon('i/report', '')
    );
}

/**
 * Adds the overview for the exam office to the navigation of a course category.
 *
 * @param navigation_node $navigation the navigation
 * @param context_coursecat $context the category
 */
function local_examreview_extend_navigation_category_settings(navigation_node $navigation, context_coursecat $context) {
    if (!access::is_enabled() || !has_capability('local/examreview:overview', $context)) {
        return;
    }
    $navigation->add(
        get_string('office', 'local_examreview'),
        new moodle_url('/local/examreview/office.php', ['categoryid' => $context->instanceid]),
        navigation_node::TYPE_SETTING,
        null,
        'local_examreview',
        new pix_icon('i/report', '')
    );
}

/**
 * Whether the form of an activity gets the part of this plugin.
 *
 * @param string $modname name of the activity
 * @param context $context context of the activity or, for a new one, of the course
 * @return bool
 */
function local_examreview_is_in_form(string $modname, context $context): bool {
    return $modname === 'quiz' && access::is_enabled() && has_capability('local/examreview:manage', $context);
}

/**
 * Adds kind and dates of the review to the settings of a quiz. Everything else is on the page of the review.
 *
 * @param moodleform_mod $formwrapper the form
 * @param MoodleQuickForm $mform its fields
 */
function local_examreview_coursemodule_standard_elements($formwrapper, $mform) {
    $current = $formwrapper->get_current();
    if (!local_examreview_is_in_form((string) $current->modulename, $formwrapper->get_context())) {
        return;
    }
    $review = empty($current->instance) ? null : review_repository::from_quiz((int) $current->instance);
    $mform->addElement('header', 'examreviewhdr', get_string('pluginname', 'local_examreview'));
    $modes = ['' => get_string('mode_none', 'local_examreview')];
    foreach (review::MODES as $mode) {
        $modes[$mode] = get_string('mode_' . $mode, 'local_examreview');
    }
    $mform->addElement('select', 'examreview_mode', get_string('mode', 'local_examreview'), $modes);
    $mform->addHelpButton('examreview_mode', 'mode', 'local_examreview');
    $mform->setDefault('examreview_mode', $review ? $review->record->mode : '');
    foreach (['timeopen', 'timeclose'] as $name) {
        $field = 'examreview_' . $name;
        $mform->addElement('date_time_selector', $field, get_string($name, 'local_examreview'), ['optional' => true]);
        $mform->setDefault($field, $review ? $review->get_int($name) : 0);
        $mform->hideIf($field, 'examreview_mode', 'neq', review::MODE_FORMAL);
    }
    $text = get_string($review ? 'form_more' : 'form_later', 'local_examreview');
    if ($review) {
        $text = html_writer::link(new moodle_url('/local/examreview/setup.php', ['id' => $current->coursemodule]), $text);
    }
    $mform->addElement('static', 'examreview_more', '', $text);
    if ($review && $review->is_published()) {
        $mform->hardFreeze('examreview_mode');
    }
}

/**
 * Checks the dates of the review in the settings of a quiz.
 *
 * @param moodleform_mod $formwrapper the form
 * @param array $data what was entered
 * @return string[] field => text
 */
function local_examreview_coursemodule_validation($formwrapper, $data) {
    $errors = [];
    if (($data['examreview_mode'] ?? '') === review::MODE_FORMAL) {
        $dates = ['timeopen' => $data['examreview_timeopen'] ?? 0, 'timeclose' => $data['examreview_timeclose'] ?? 0];
        foreach (\local_examreview\form\setup_form::check_dates($dates) as $name => $text) {
            $errors['examreview_' . $name] = $text;
        }
    }
    return $errors;
}

/**
 * Saves kind and dates of the review after the settings of a quiz were saved.
 *
 * @param stdClass $data what was entered
 * @param stdClass $course the course
 * @return stdClass the same data
 */
function local_examreview_coursemodule_edit_post_actions($data, $course) {
    if (!isset($data->examreview_mode) || $data->modulename !== 'quiz') {
        return $data;
    }
    $context = context_module::instance($data->coursemodule);
    if (!local_examreview_is_in_form('quiz', $context)) {
        return $data;
    }
    $access = access::from_cm((int) $data->coursemodule);
    $review = $access->review;
    if ($data->examreview_mode === '') {
        if ($review && !$review->is_published() && !publisher::is_used($review)) {
            review_repository::delete([$review->get_id()]);
        }
        return $data;
    }
    $changes = ['mode' => $data->examreview_mode];
    if ($data->examreview_mode === review::MODE_FORMAL) {
        $changes['timeopen'] = (int) ($data->examreview_timeopen ?? 0);
        $changes['timeclose'] = (int) ($data->examreview_timeclose ?? 0);
    }
    $same = $review && !array_diff_assoc(array_map('strval', $changes), array_map('strval', (array) $review->record));
    if (!$same && !($review && $review->is_final())) {
        publisher::save($access, $changes, null);
    }
    return $data;
}
