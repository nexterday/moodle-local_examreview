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
 * The only place that changes a mark.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

use mod_quiz\quiz_attempt;

/**
 * Changes the mark of one question the way the quiz does it by hand: a new step of the answer, total, quiz grade and
 * gradebook. A later regrade of the quiz keeps it.
 *
 * Callers hold the lock for the attempt and run it inside of a transaction.
 */
final class mark_writer {
    /** @var float Marks closer than this are the same. */
    public const TINY = 0.000005;

    /** @var string[] Errors that say something about one mark. Any other error is a fault of the server. */
    public const REFUSALS = ['error_markchanged', 'error_markrange', 'error_gradelocked', 'error_noattempt'];

    /**
     * Lowest and highest mark of a question.
     *
     * @param quiz_attempt $attempt the attempt
     * @param int $slot the question
     * @return float[] lowest, highest
     */
    public static function get_limits(quiz_attempt $attempt, int $slot): array {
        $answer = $attempt->get_question_attempt($slot);
        $max = (float) $answer->get_max_mark();
        return [$answer->get_min_fraction() * $max, $answer->get_max_fraction() * $max];
    }

    /**
     * Marks somebody has given to an answer by hand, here or in the quiz.
     *
     * @param quiz_attempt $attempt the attempt
     * @param int $slot the question
     * @param int $userid the person
     * @return float[]
     */
    public static function get_marks_by(quiz_attempt $attempt, int $slot, int $userid): array {
        $answer = $attempt->get_question_attempt($slot);
        $marks = [];
        foreach ($answer->get_step_iterator() as $step) {
            if ($step->has_behaviour_var('mark') && (int) $step->get_user_id() === $userid) {
                $marks[] = (float) $step->get_fraction() * (float) $answer->get_max_mark();
            }
        }
        return $marks;
    }

    /**
     * Stops when the gradebook would not take a new grade.
     *
     * @param access $access the quiz
     * @param int $userid the student, 0 to check only the whole quiz
     */
    public static function require_unlocked(access $access, int $userid): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch([
            'itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $access->quiz->id, 'itemnumber' => 0,
            'courseid' => $access->course->id,
        ]);
        $grade = $item && $userid ? \grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]) : false;
        if ($item && ($item->is_locked() || ($grade && $grade->is_locked()))) {
            throw new \moodle_exception('error_gradelocked', 'local_examreview');
        }
    }

    /**
     * Changes a mark.
     *
     * @param access $access the quiz and its review
     * @param int $attemptid the attempt
     * @param int $slot the question
     * @param float|null $expected the mark the change is based on
     * @param float $mark the new mark
     * @return bool whether something had to be changed
     */
    public static function change(access $access, int $attemptid, int $slot, ?float $expected, float $mark): bool {
        global $DB;
        $attempt = $access->get_attempt($attemptid);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $answer = $usage->get_question_attempt($slot);
        $present = $answer->get_mark();
        // The decision was made about the mark on the screen. If there is another one by now, it has to be looked at again.
        if (($present === null) !== ($expected === null) || abs((float) $present - (float) $expected) > self::TINY) {
            throw new \moodle_exception('error_markchanged', 'local_examreview');
        }
        [$lowest, $highest] = self::get_limits($attempt, $slot);
        if ($mark < $lowest - self::TINY || $mark > $highest + self::TINY) {
            throw new \moodle_exception('error_markrange', 'local_examreview', '', (object) [
                'min' => util::mark($lowest, 5), 'max' => util::mark($highest, 5),
            ]);
        }
        if ($present !== null && abs((float) $present - $mark) <= self::TINY) {
            return false;
        }
        $userid = (int) $attempt->get_userid();
        self::require_unlocked($access, $userid);
        [$comment, $format] = self::get_comment($access, $answer);
        $usage->manual_grade($slot, $comment, $mark, $format);
        \question_engine::save_questions_usage_by_activity($usage);
        // The quiz takes the grade from the total in its own table, so the total has to be written first.
        $DB->update_record('quiz_attempts', (object) [
            'id' => $attemptid, 'sumgrades' => $usage->get_total_mark(), 'timemodified' => util::now(),
        ]);
        \mod_quiz\grade_calculator::create($attempt->get_quizobj())->recompute_final_grade($userid);
        \mod_quiz\event\question_manually_graded::create([
            'objectid' => $answer->get_question_id(),
            'courseid' => $access->course->id,
            'context' => $access->context(),
            'other' => ['quizid' => $access->quiz->id, 'attemptid' => $attemptid, 'slot' => $slot],
        ])->trigger();
        return true;
    }

    /**
     * The comment of the marker with its files. Every change of a mark writes the comment again, so without this it
     * would be gone.
     *
     * @param access $access the quiz
     * @param \question_attempt $answer the answer
     * @return array comment, format
     */
    private static function get_comment(access $access, \question_attempt $answer): array {
        [$text, $format, $step] = $answer->get_manual_comment();
        if ((string) $text === '' || !$step) {
            return ['', FORMAT_HTML];
        }
        // The engine adds a hash of the files at the end and would add another one.
        $text = preg_replace('/\s*<!-- File hash: [0-9a-zA-Z]{32} -->\s*$/', '', $text);
        [$draft, $text] = $step->prepare_response_files_draft_itemid_with_text('bf_comment', $access->context()->id, $text);
        return [new \question_file_saver($draft, 'question', 'response_bf_comment', $text), $format];
    }
}
