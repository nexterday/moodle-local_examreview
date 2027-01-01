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
 * Second tries, notes and questions of a student in a learning review.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

use mod_quiz\quiz_attempt;
use question_display_options;

/**
 * Lets a student try wrong questions again before the solution appears.
 *
 * A try has its own question usage. The attempt in the quiz is only read, so no mark ever changes here.
 */
final class practice_service {
    /** @var string[] What a student can say about a mistake. */
    public const CAUSES = ['unknown', 'misread', 'careless', 'time', 'guessed'];

    /** @var int The question of a practice usage. There is only one. */
    public const SLOT = 1;

    /** @var question_display_options what the quiz allows, worked out once */
    private question_display_options $options;

    /** @var \stdClass[]|null rows of local_examreview_practice by slot */
    private ?array $rows = null;

    /**
     * Prepares the review of one attempt.
     *
     * @param access $access the quiz and its review
     * @param quiz_attempt $attempt an attempt of the present person
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var quiz_attempt an attempt of the present person */
        public readonly quiz_attempt $attempt
    ) {
        $this->options = self::get_quiz_options($access, $attempt->get_attempt());
    }

    /**
     * What the quiz shows this student after the attempt.
     *
     * @param access $access the quiz
     * @param \stdClass $attempt row of quiz_attempts
     * @return question_display_options
     */
    public static function get_quiz_options(access $access, \stdClass $attempt): question_display_options {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $quiz = clone $access->quiz;
        quiz_update_effective_access($quiz, (int) $attempt->userid);
        $options = clone quiz_get_review_options($quiz, $attempt, $access->context());
        $options->flags = question_display_options::HIDDEN;
        $options->history = question_display_options::HIDDEN;
        $options->versioninfo = question_display_options::HIDDEN;
        $options->manualcommentlink = null;
        $options->editquestionparams = [];
        return $options;
    }

    /**
     * Questions of the attempt with what the student has done about them.
     *
     * @return \stdClass[] by slot: slot, number, wrong, cantry, row
     */
    public function get_questions(): array {
        $questions = [];
        $rows = $this->get_rows();
        foreach ($this->attempt->get_slots() as $slot) {
            $answer = $this->attempt->get_question_attempt($slot);
            if (!$this->attempt->is_real_question($slot) || (float) $answer->get_max_mark() <= 0) {
                continue;
            }
            $row = $rows[$slot] ?? null;
            $questions[$slot] = (object) [
                'slot' => (int) $slot, 'number' => (string) $this->attempt->get_question_number($slot),
                'wrong' => self::is_wrong($answer), 'row' => $row,
                'cantry' => $answer->get_question(false) instanceof \question_automatically_gradable,
                'open' => self::is_wrong($answer) && !($row && ($row->solved || $row->aside)),
            ];
        }
        return $questions;
    }

    /**
     * Whether an answer has less than full marks. An answer nobody has marked yet is not wrong.
     *
     * @param \question_attempt $answer the answer
     * @return bool
     */
    private static function is_wrong(\question_attempt $answer): bool {
        if ($answer->get_state()->is_graded() || $answer->get_state() === \question_state::$gaveup) {
            return (float) $answer->get_fraction() < 1 - mark_writer::TINY;
        }
        return false;
    }

    /**
     * Rows of this attempt.
     *
     * @return \stdClass[] by slot
     */
    private function get_rows(): array {
        global $DB;
        if ($this->rows === null) {
            $rows = $DB->get_records('local_examreview_practice', ['attemptid' => $this->attempt->get_attemptid()]);
            $this->rows = array_column($rows, null, 'slot');
        }
        return $this->rows;
    }

    /**
     * Changes the row of a question, and creates it the first time.
     *
     * @param int $slot the question
     * @param callable $change gets the row and returns the values to save, or null for none
     */
    private function change(int $slot, callable $change): void {
        $questions = $this->get_questions();
        if (!isset($questions[$slot]) || !$questions[$slot]->wrong) {
            throw new \moodle_exception('error_noquestion', 'local_examreview');
        }
        util::locked('practice' . $this->attempt->get_attemptid(), function () use ($slot, $change) {
            global $DB, $USER;
            $find = ['attemptid' => $this->attempt->get_attemptid(), 'slot' => $slot];
            $row = $DB->get_record('local_examreview_practice', $find);
            $now = util::now();
            if (!$row) {
                $row = (object) ($find + [
                    'reviewid' => $this->access->get_review()->get_id(), 'userid' => (int) $USER->id, 'qubaid' => null,
                    'questionid' => $this->attempt->get_question_attempt($slot)->get_question_id(), 'tries' => 0,
                    'solved' => 0, 'revealed' => 0, 'aside' => 0, 'timecreated' => $now, 'timemodified' => $now,
                ]);
                $row->id = $DB->insert_record('local_examreview_practice', $row);
            }
            $values = $change($row);
            if ($values !== null) {
                $DB->update_record('local_examreview_practice', (object) (['id' => $row->id, 'timemodified' => $now] + $values));
            }
        });
        $this->rows = null;
    }

    /**
     * Number of tries a question has.
     *
     * @return int
     */
    public function get_limit(): int {
        return max(1, $this->access->get_review()->get_int('tries'));
    }

    /**
     * Whether another try is possible.
     *
     * @param \stdClass $question one of get_questions()
     * @return bool
     */
    public function can_try(\stdClass $question): bool {
        $row = $question->row;
        return $question->wrong && $question->cantry && !($row && $row->solved) && (int) ($row->tries ?? 0) < $this->get_limit();
    }

    /**
     * Starts a try with the same version and the same variant of the question.
     *
     * @param int $slot the question
     */
    public function start(int $slot): void {
        $question = $this->get_questions()[$slot] ?? null;
        if (!$question || !$this->can_try($question)) {
            throw new \moodle_exception('error_notry', 'local_examreview');
        }
        $this->change($slot, function ($row) use ($slot) {
            if ($row->qubaid && !$this->is_finished($row)) {
                // Two clicks, or a second tab: the try that has begun goes on.
                return null;
            }
            $old = $row->qubaid;
            $answer = $this->attempt->get_question_attempt($slot);
            $usage = \question_engine::make_questions_usage_by_activity('local_examreview', $this->access->context());
            $usage->set_preferred_behaviour('immediatefeedback');
            $usage->add_question(\question_bank::load_question($answer->get_question_id()), $answer->get_max_mark());
            $usage->start_question(self::SLOT, $answer->get_variant(), util::now());
            \question_engine::save_questions_usage_by_activity($usage);
            // Only the last try is kept. Older ones would fill the question tables of the site.
            if ($old) {
                \question_engine::delete_questions_usage_by_activity((int) $old);
            }
            return ['qubaid' => $usage->get_id()];
        });
    }

    /**
     * Whether the last try of a question is over.
     *
     * @param \stdClass $row row of local_examreview_practice
     * @return bool
     */
    public function is_finished(\stdClass $row): bool {
        return self::load((int) $row->qubaid)->get_question_state(self::SLOT)->is_finished();
    }

    /**
     * Loads the usage of a try.
     *
     * @param int $qubaid its number
     * @return \question_usage_by_activity
     */
    private static function load(int $qubaid): \question_usage_by_activity {
        return \question_engine::load_questions_usage_by_activity($qubaid);
    }

    /**
     * Takes the answer of a try from the form and checks it.
     *
     * @param int $slot the question
     * @param array|null $data what was sent, the present request when left out
     */
    public function answer(int $slot, ?array $data = null): void {
        $this->change($slot, function ($row) use ($data) {
            if (!$row->qubaid) {
                return null;
            }
            $usage = self::load((int) $row->qubaid);
            if ($usage->get_question_state(self::SLOT)->is_finished()) {
                return null;
            }
            try {
                $usage->process_all_actions(util::now(), $data);
            } catch (\question_out_of_sequence_exception) {
                // Sent twice, or from an old tab. The first one counts.
                return null;
            }
            \question_engine::save_questions_usage_by_activity($usage);
            if (!$usage->get_question_state(self::SLOT)->is_finished()) {
                // Not complete yet, and the question says so itself.
                return [];
            }
            $right = (float) $usage->get_question_fraction(self::SLOT) >= 1 - mark_writer::TINY;
            return ['tries' => $row->tries + 1, 'solved' => $right ? 1 : 0];
        });
    }

    /**
     * Shows the solution as far as the quiz allows it.
     *
     * @param int $slot the question
     */
    public function reveal(int $slot): void {
        $this->change($slot, fn() => ['revealed' => 1]);
    }

    /**
     * Keeps what the student says about a mistake. Nobody else can read it.
     *
     * @param int $slot the question
     * @param string $cause one of CAUSES, or empty
     * @param string $note private note
     */
    public function describe(int $slot, string $cause, string $note): void {
        $cause = in_array($cause, self::CAUSES) ? $cause : null;
        $note = util::clean_text($note, false);
        $this->change($slot, fn() => ['cause' => $cause, 'note' => $note === '' ? null : $note]);
    }

    /**
     * Puts a question aside, or takes it back to the open points.
     *
     * @param int $slot the question
     * @param bool $aside whether it is settled for the student
     */
    public function put_aside(int $slot, bool $aside): void {
        $this->change($slot, fn() => ['aside' => $aside ? 1 : 0]);
    }

    /**
     * Whether the original question can be shown with everything the quiz allows.
     *
     * @param \stdClass $question one of get_questions()
     * @return bool
     */
    public static function is_solution_visible(\stdClass $question): bool {
        $row = $question->row;
        return !$question->wrong || !$question->cantry || ($row && ($row->solved || $row->revealed));
    }

    /**
     * The try of a question as HTML.
     *
     * @param \stdClass $question one of get_questions() with a try
     * @return string
     */
    public function render_try(\stdClass $question): string {
        return self::load((int) $question->row->qubaid)
            ->render_question(self::SLOT, $this->get_try_options(), $question->number);
    }

    /**
     * Loads styles and scripts for a try. Call it before the header of the page.
     *
     * @param \stdClass $question one of get_questions() with a try
     */
    public function prepare_try(\stdClass $question): void {
        self::load((int) $question->row->qubaid)->render_question_head_html(self::SLOT);
        \question_engine::initialise_js();
    }

    /**
     * What a try shows: right or wrong, and the feedback to the answer if the quiz has it. Never the solution.
     *
     * @return question_display_options
     */
    private function get_try_options(): question_display_options {
        $options = new question_display_options();
        $options->hide_all_feedback();
        $options->marks = question_display_options::HIDDEN;
        $options->flags = question_display_options::HIDDEN;
        $options->history = question_display_options::HIDDEN;
        $options->versioninfo = question_display_options::HIDDEN;
        $options->correctness = question_display_options::VISIBLE;
        $options->feedback = $this->options->feedback;
        $options->context = $this->access->context();
        return $options;
    }

    /**
     * Whether a file of a try may be seen.
     *
     * @param \stdClass $row row of local_examreview_practice
     * @param string $component component of the file
     * @param string $area area of the file
     * @param array $args item number, folders and file name
     * @param bool $forcedownload whether the browser has to save it
     * @return bool
     */
    public function can_see_file(\stdClass $row, string $component, string $area, array $args, bool $forcedownload): bool {
        return self::load((int) $row->qubaid)
            ->check_file_access(self::SLOT, $this->get_try_options(), $component, $area, $args, $forcedownload);
    }

    /**
     * Sends or changes the question of a student about a quiz question.
     *
     * @param int $slot the question
     * @param string $text the text
     */
    public function ask(int $slot, string $text): void {
        $text = util::clean_text($text);
        if (!$this->access->get_review()->is_on('askquestions') || !isset($this->get_questions()[$slot])) {
            throw new \moodle_exception('error_noquestion', 'local_examreview');
        }
        util::locked('practice' . $this->attempt->get_attemptid(), function () use ($slot, $text) {
            global $DB, $USER;
            $old = $this->get_question($slot);
            if ($old && $old->timeanswered) {
                throw new \moodle_exception('error_answered', 'local_examreview');
            }
            $row = (object) ['text' => $text, 'timecreated' => util::now()];
            if ($old) {
                $row->id = $old->id;
                $DB->update_record('local_examreview_question', $row);
                return;
            }
            $row->reviewid = $this->access->get_review()->get_id();
            $row->attemptid = $this->attempt->get_attemptid();
            $row->slot = $slot;
            $row->questionid = $this->attempt->get_question_attempt($slot)->get_question_id();
            $row->userid = (int) $USER->id;
            $DB->insert_record('local_examreview_question', $row);
        });
    }

    /**
     * What the student has asked about a question.
     *
     * @param int $slot the question
     * @return \stdClass|null row of local_examreview_question
     */
    public function get_question(int $slot): ?\stdClass {
        global $DB;
        $find = ['attemptid' => $this->attempt->get_attemptid(), 'slot' => $slot];
        return $DB->get_record('local_examreview_question', $find) ?: null;
    }
}
