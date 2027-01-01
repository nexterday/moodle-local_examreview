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
 * Creates a large exam with attempts, a review and objections on a test site.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// The plugin is three folders below the Moodle root, whatever the web root is.
require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/question/format.php');
require_once($CFG->dirroot . '/question/format/gift/format.php');

[$options] = cli_get_params(
    ['students' => 500, 'questions' => 120, 'objections' => 400, 'cmid' => 0, 'part' => 0, 'parts' => 1, 'help' => false],
    ['h' => 'help']
);
if ($options['help']) {
    cli_writeln('Only for test sites. First run: creates course, quiz, students and questions, and prints the course module id.
Then with --cmid=ID --part=0 --parts=4 (and 1, 2, 3 at the same time): attempts of a quarter of the students.
At last with --cmid=ID --objections=400: publishes the review and sends objections.
--students=500 and --questions=120 have to be the same in all runs.');
    exit(0);
}
\core\session\manager::set_user(get_admin());
set_config('enabled', 1, 'local_examreview');
set_config('noemailever', 1);
$generator = new testing_data_generator();

/**
 * Whether a student answers a question correctly. Everything else follows from this rule, also the expected grade.
 *
 * @param int $student number of the student from 0
 * @param int $question number of the question from 1
 * @return bool
 */
function local_examreview_seed_is_right(int $student, int $question): bool {
    return ($student * 7 + $question * 13 + intdiv($student, 3) * $question) % 100 < 50 + $student % 45;
}

if (!$options['cmid']) {
    $stamp = date('dHis');
    $course = $generator->create_course([
        'fullname' => "Mechanics & Electricity $stamp", 'shortname' => "MECH-$stamp", 'numsections' => 1,
    ]);
    foreach (['teacher' => 'editingteacher', 'tutor' => 'teacher', 'office' => 'manager'] as $name => $role) {
        $user = $DB->get_record('user', ['username' => "load$name"]) ?: $generator->create_user([
            'username' => "load$name", 'password' => 'Exam-Site-1x', 'firstname' => ucfirst($name), 'lastname' => 'Load',
        ]);
        $generator->enrol_user($user->id, $course->id, $role);
    }
    for ($number = 0; $number < $options['students']; $number++) {
        $user = $DB->get_record('user', ['username' => "load$number"]) ?: $generator->create_user([
            'username' => "load$number", 'password' => 'Exam-Site-1x',
            'firstname' => "Student $number", 'lastname' => 'O\'Neil & Co',
        ]);
        $generator->enrol_user($user->id, $course->id, 'student');
    }
    $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
        'course' => $course->id, 'name' => 'Final exam: mechanics & electricity', 'grade' => 100, 'questionsperpage' => 10,
        'preferredbehaviour' => 'deferredfeedback', 'attempts' => 1,
    ]);
    $context = \context_module::instance($quiz->cmid);
    $category = $generator->get_plugin_generator('core_question')->create_question_category(['contextid' => $context->id]);
    $gift = '';
    for ($number = 1; $number <= $options['questions']; $number++) {
        $mass = $number + 1;
        $force = $mass * 3;
        $gift .= [
            "::Q$number:: A cart of $mass kg is pushed with $force N. What is its acceleration in m/s²? {#3:0.01}",
            "::Q$number:: A force of $force N on a mass of $mass kg gives an acceleration of 3 m/s². {TRUE}",
            "::Q$number:: A resistor of $mass ohm carries 3 A. Which voltage drops across it? {=$force V ~$mass V ~3 V ~0 V}",
            "::Q$number:: Which quantity is mass times velocity (body $number)? {=momentum}",
        ][$number % 4] . "\n\n";
    }
    $file = make_request_directory() . '/questions.txt';
    file_put_contents($file, $gift);
    $format = new qformat_gift();
    $format->setCategory($category);
    $format->setCourse($course);
    $format->setFilename($file);
    $format->setRealfilename('questions.txt');
    $format->setMatchgrades('nearest');
    $format->setCatfromfile(false);
    $format->setContextfromfile(false);
    $format->setStoponerror(true);
    ob_start();
    $done = $format->importpreprocess() && $format->importprocess() && $format->importpostprocess();
    $output = ob_get_clean();
    if (!$done) {
        cli_error($output);
    }
    $ids = $DB->get_fieldset_sql(
        'SELECT v.questionid
           FROM {question_versions} v
           JOIN {question_bank_entries} e ON e.id = v.questionbankentryid
          WHERE e.questioncategoryid = ?
       ORDER BY v.questionid',
        [$category->id]
    );
    foreach ($ids as $position => $id) {
        quiz_add_quiz_question($id, $quiz, 1 + intdiv($position, 10), 1);
    }
    \mod_quiz\grade_calculator::create(\mod_quiz\quiz_settings::create($quiz->id))->recompute_quiz_sumgrades();
    cli_writeln($quiz->cmid);
    exit(0);
}

[$course, $cm] = get_course_and_cm_from_cmid($options['cmid'], 'quiz');
$context = \context_module::instance($cm->id);
if ($options['part'] < $options['parts'] && $options['parts'] > 1) {
    for ($number = $options['part']; $number < $options['students']; $number += $options['parts']) {
        $user = $DB->get_record('user', ['username' => "load$number"], '*', MUST_EXIST);
        if ($DB->record_exists('quiz_attempts', ['quiz' => $cm->instance, 'userid' => $user->id])) {
            continue;
        }
        \core\session\manager::set_user($user);
        $settings = \mod_quiz\quiz_settings::create($cm->instance, $user->id);
        $usage = question_engine::make_questions_usage_by_activity('mod_quiz', $context);
        $usage->set_preferred_behaviour('deferredfeedback');
        $time = time() - 7200;
        $attempt = quiz_create_attempt($settings, 1, false, $time, false, $user->id);
        quiz_start_new_attempt($settings, $usage, $attempt, 1, $time);
        quiz_attempt_save_started($settings, $usage, $attempt);
        $usage = question_engine::load_questions_usage_by_activity($attempt->uniqueid);
        foreach ($usage->get_slots() as $slot) {
            $right = local_examreview_seed_is_right($number, $slot);
            $response = $usage->get_question($slot)->get_correct_response();
            if (!$right) {
                $response['answer'] = match ($usage->get_question($slot)->get_type_name()) {
                    'numerical' => '4', 'shortanswer' => 'power', 'truefalse' => 0, default => ($response['answer'] + 1) % 4,
                };
            }
            $usage->process_action($slot, $response, $time + 60 * $slot % 7000);
        }
        $usage->finish_all_questions($time + 7100);
        question_engine::save_questions_usage_by_activity($usage);
        $DB->update_record('quiz_attempts', (object) [
            'id' => $attempt->id, 'state' => \mod_quiz\quiz_attempt::FINISHED, 'timefinish' => $time + 7100,
            'timemodified' => $time + 7100, 'sumgrades' => $usage->get_total_mark(), 'gradednotificationsenttime' => $time,
        ]);
        \mod_quiz\grade_calculator::create($settings)->recompute_final_grade($user->id);
    }
    exit(0);
}

$tests = $generator->get_plugin_generator('local_examreview');
$DB->set_field('quiz', 'timeclose', time() - 60, ['id' => $cm->instance]);
rebuild_course_cache($course->id, true);
if (!$DB->record_exists('local_examreview', ['quizid' => $cm->instance])) {
    $tests->create_review(['quizid' => $cm->instance, 'allowwhole' => 1]);
}
for ($number = 0; $number < $options['objections']; $number++) {
    $user = $DB->get_record('user', ['username' => 'load' . $number % $options['students']], '*', MUST_EXIST);
    // A few questions get most of the objections, as in a real exam.
    $slot = 1 + [3, 3, 3, 17, 17, 42, $number % $options['questions'], 88][$number % 8];
    $tests->create_objection([
        'quizid' => $cm->instance, 'userid' => $user->id, 'slot' => $slot,
        'text' => "My result is right, see page $number: p<0.05 & F=m*a.",
    ]);
}
cli_writeln('ok');
