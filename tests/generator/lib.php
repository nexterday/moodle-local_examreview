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
 * Test data: exams with questions, answers and a review.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Builds exams that have been written, and reviews for them.
 */
class local_examreview_generator extends component_generator_base {
    /** @var string[] Display settings of the quiz that would let students in through its own review page. */
    public const DOORS = ['attemptimmediately', 'attemptopen', 'attemptclosed'];

    /**
     * An exam in a new course that nobody can look at through the quiz itself.
     *
     * @param array $types question types, each [type, kind] of the core question generator
     * @param array $quiz settings of the quiz that differ from the usual ones
     * @param stdClass|null $course course to use, a new one if left out
     * @return stdClass course, quiz, cm, context, questions (slot => question)
     */
    public function create_exam(array $types = [], array $quiz = [], ?stdClass $course = null): stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $types = $types ?: [['truefalse', 'true'], ['shortanswer', 'frogtoad']];
        $generator = $this->datagenerator;
        $course ??= $generator->create_course();
        $record = $quiz + [
            'course' => $course->id, 'name' => 'Physics 101, final exam', 'grade' => 10, 'sumgrades' => count($types),
            'preferredbehaviour' => 'deferredfeedback', 'timeclose' => \core\di::get(\core\clock::class)->time() - HOURSECS,
        ] + array_fill_keys(self::DOORS, 0);
        $instance = $generator->get_plugin_generator('mod_quiz')->create_instance($record);
        $context = context_module::instance($instance->cmid);
        $questions = $generator->get_plugin_generator('core_question');
        $category = $questions->create_question_category(['contextid' => $context->id]);
        $exam = (object) ['course' => $course, 'context' => $context, 'questions' => []];
        foreach ($types as $number => [$type, $kind]) {
            $question = $questions->create_question($type, $kind, ['category' => $category->id]);
            quiz_add_quiz_question($question->id, $instance);
            $exam->questions[$number + 1] = $question;
        }
        \mod_quiz\grade_calculator::create(\mod_quiz\quiz_settings::create($instance->id))->recompute_quiz_sumgrades();
        [$exam->quiz, $exam->cm] = $this->reload($instance->id);
        return $exam;
    }

    /**
     * Reads a quiz and its course module again.
     *
     * @param int $quizid the quiz
     * @return array row of the quiz, course module
     */
    public function reload(int $quizid): array {
        $settings = \mod_quiz\quiz_settings::create($quizid);
        return [$settings->get_quiz(), $settings->get_cm()];
    }

    /**
     * Somebody writes the exam and hands it in.
     *
     * @param stdClass $exam what create_exam() returned
     * @param int $userid who
     * @param array $answers slot => answer, by default half of them wrong
     * @return \mod_quiz\quiz_attempt
     */
    public function create_attempt(
        stdClass $exam,
        int $userid,
        array $answers = [1 => 'False', 2 => 'toad']
    ): \mod_quiz\quiz_attempt {
        global $USER;
        $before = $USER;
        \core\session\manager::set_user(core_user::get_user($userid, '*', MUST_EXIST));
        // The exam may be over already, and the quiz would refuse a new attempt after its end.
        $quizzes = $this->datagenerator->get_plugin_generator('mod_quiz');
        $attempt = $quizzes->create_attempt($exam->quiz->id, $userid);
        $quizzes->submit_responses($attempt->id, $answers, false, true);
        \core\session\manager::set_user($before);
        return \mod_quiz\quiz_attempt::create($attempt->id);
    }

    /**
     * An objection that was sent by the student who has written the attempt.
     *
     * @param array|stdClass $record quizid, userid, slot (0 for the whole exam), reason, text, draft (only saved)
     * @return stdClass the case
     */
    public function create_objection(array|stdClass $record): stdClass {
        global $DB, $USER;
        $record = (array) $record + [
            'slot' => 1, 'reason' => 'wrongmark', 'text' => 'My answer is the same as the one in the book.',
        ];
        $before = $USER;
        \core\session\manager::set_user(core_user::get_user($record['userid'], '*', MUST_EXIST));
        $cm = get_coursemodule_from_instance('quiz', $record['quizid'], 0, false, MUST_EXIST);
        $access = \local_examreview\local\access::from_cm((int) $cm->id);
        $attempts = $access->get_attempts((int) $record['userid']);
        $attemptid = (int) ($record['attemptid'] ?? reset($attempts)->id);
        $data = [$access, $attemptid, (int) $record['slot'], $record['reason'], $record['text']];
        if (!empty($record['draft'])) {
            \local_examreview\local\case_service::save_draft(...$data, revision: 0);
        } else {
            \local_examreview\local\case_service::submit(...$data);
        }
        \core\session\manager::set_user($before);
        $find = ['attemptid' => $attemptid, 'slot' => (int) $record['slot']];
        return $DB->get_record('local_examreview_case', $find, '*', MUST_EXIST);
    }

    /**
     * A review for an exam. Without dates it is published and open right now.
     *
     * @param array|stdClass $record quizid and every setting that differs from the preset "open"
     * @return \local_examreview\local\review
     */
    public function create_review(array|stdClass $record): \local_examreview\local\review {
        global $DB;
        $record = (array) $record;
        $now = \core\di::get(\core\clock::class)->time();
        $quiz = $DB->get_record('quiz', ['id' => $record['quizid']], '*', MUST_EXIST);
        $blank = \local_examreview\local\review_repository::blank($quiz, $record['mode'] ?? 'formal');
        $row = (object) ($record + [
            'state' => 'published', 'timeopen' => $now - HOURSECS, 'timeclose' => $now + DAYSECS, 'timepublished' => $now - DAYSECS,
            'timecreated' => $now, 'timemodified' => $now,
        ] + (array) $blank->record);
        $id = $DB->insert_record('local_examreview', $row);
        return \local_examreview\local\review_repository::from_id($id);
    }
}
