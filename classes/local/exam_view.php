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
 * Shows questions of a marked attempt.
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
 * Renders questions with the display options of the review and sends their files.
 *
 * The quiz keeps its own review closed, so it would refuse every picture of the exam. The addresses of question files
 * are therefore replaced by an address of this plugin, where the same rules are checked as for the page.
 */
final class exam_view {
    /** @var question_display_options|null what is shown, worked out once */
    private ?question_display_options $options = null;

    /**
     * Prepares an attempt.
     *
     * @param access $access rights and dates
     * @param quiz_attempt $attempt the attempt
     * @param bool $asstaff true for staff, who see everything; false for the student
     * @param bool $blind whether staff must not see whose attempt it is
     */
    public function __construct(
        /** @var access rights and dates */
        private readonly access $access,
        /** @var quiz_attempt the attempt */
        public readonly quiz_attempt $attempt,
        /** @var bool whether staff look at it */
        private readonly bool $asstaff = false,
        /** @var bool whether staff must not see whose attempt it is */
        private readonly bool $blind = false
    ) {
    }

    /**
     * What may be seen of a question.
     *
     * @return question_display_options
     */
    public function get_options(): question_display_options {
        if (!$this->options) {
            $quiz = $this->access->quiz;
            $options = $this->asstaff ? self::staff_options() : $this->student_options();
            $options->readonly = true;
            if ($this->blind) {
                $options->history = question_display_options::HIDDEN;
            }
            $options->flags = question_display_options::HIDDEN;
            $options->context = $this->access->context();
            $options->markdp = (int) $quiz->questiondecimalpoints === -1
                ? (int) $quiz->decimalpoints : (int) $quiz->questiondecimalpoints;
            $this->options = $options;
        }
        return clone $this->options;
    }

    /**
     * Staff see everything.
     *
     * @return question_display_options
     */
    private static function staff_options(): question_display_options {
        return new question_display_options();
    }

    /**
     * A student sees what the review allows, and nothing about the result while the grade is hidden.
     *
     * @return question_display_options
     */
    private function student_options(): question_display_options {
        $review = $this->access->get_review();
        if (!$review->is_formal()) {
            return practice_service::get_quiz_options($this->access, $this->attempt->get_attempt());
        }
        $show = fn(string $name): int => $review->is_on($name)
            ? question_display_options::VISIBLE : question_display_options::HIDDEN;
        $options = new question_display_options();
        $options->versioninfo = question_display_options::HIDDEN;
        if ($this->access->is_grade_hidden((int) $this->attempt->get_userid())) {
            $options->hide_all_feedback();
            $options->marks = question_display_options::HIDDEN;
            $options->history = question_display_options::HIDDEN;
            return $options;
        }
        $options->marks = $review->get_int('showmarks');
        $options->correctness = $show('showcorrectness');
        $options->rightanswer = $show('showrightanswer');
        $options->feedback = $show('showfeedback');
        $options->numpartscorrect = $show('showfeedback');
        $options->generalfeedback = $show('showgeneral');
        $options->manualcomment = $show('showcomment');
        // The list of steps repeats marks, comments and states, so it needs all of them to be visible.
        $complete = $options->marks >= question_display_options::MARK_AND_MAX && $options->manualcomment
            && $options->correctness;
        $options->history = $complete ? $show('showhistory') : question_display_options::HIDDEN;
        return $options;
    }

    /**
     * Whether marks may be shown.
     *
     * @return bool
     */
    public function shows_marks(): bool {
        return $this->get_options()->marks >= question_display_options::MARK_AND_MAX;
    }

    /**
     * Whether the total may be shown.
     *
     * @return bool
     */
    public function shows_total(): bool {
        if ($this->asstaff) {
            return true;
        }
        return $this->access->get_review()->is_on('showtotal')
            && !$this->access->is_grade_hidden((int) $this->attempt->get_userid());
    }

    /**
     * The questions of the exam. Texts between them, such as a description, have no number.
     *
     * @return \stdClass[] by slot: slot, number, mark, max, lost
     */
    public function get_questions(): array {
        $marks = $this->shows_marks();
        $result = [];
        foreach ($this->attempt->get_slots() as $slot) {
            $real = $this->attempt->is_real_question($slot);
            $answer = $this->attempt->get_question_attempt($slot);
            $max = (float) $answer->get_max_mark();
            $mark = $marks && $real ? $answer->get_mark() : null;
            $result[$slot] = (object) [
                'slot' => (int) $slot,
                'number' => $this->attempt->get_question_number($slot),
                'real' => (bool) $real,
                'mark' => $mark === null ? null : (float) $mark,
                'max' => $max,
                'lost' => $marks && $real && $max > 0 && (float) $mark < $max - 0.000001,
            ];
        }
        return $result;
    }

    /**
     * Loads styles and scripts of a question. Call it before the header of the page.
     *
     * @param int $slot the question
     */
    public function prepare_page(int $slot): void {
        $this->attempt->get_question_attempt($slot)->render_head_html();
        \question_engine::initialise_js();
    }

    /**
     * The question as HTML.
     *
     * @param int $slot the question
     * @return string
     */
    public function render(int $slot): string {
        $number = $this->attempt->is_real_question($slot) ? $this->attempt->get_question_number($slot) : 'i';
        $html = $this->attempt->get_question_attempt($slot)->render($this->get_options(), (string) $number);
        return $this->rewrite_addresses($html, $slot);
    }

    /**
     * Replaces addresses of question files by those of this plugin.
     *
     * Only the beginning of an address is compared. Context, component, area, usage and slot cannot hold special
     * characters, and the file name behind them may hold anything and stays as it is.
     *
     * @param string $html HTML or JavaScript of the page
     * @param int $slot the question
     * @return string
     */
    public function rewrite_addresses(string $html, int $slot): string {
        $own = $this->access->context()->id;
        $usage = (int) $this->attempt->get_uniqueid();
        // The separator is a plain slash, an escaped one inside of JSON, or an encoded one without slash arguments.
        $pattern = '~(pluginfile\.php(?:\?file=)?)(\\\\?/|%2F)(\d+)\2([a-z0-9_]+)\2([a-z0-9_]+)\g{2}' . $usage
            . '\g{2}' . $slot . '\g{2}~i';
        return preg_replace_callback($pattern, function ($match) use ($own, $usage, $slot) {
            $parts = [$own, 'local_examreview', 'question', $match[3], $match[4], $match[5], $usage, $slot];
            return $match[1] . $match[2] . implode($match[2], $parts) . $match[2];
        }, $html);
    }

    /**
     * Finds a file of a question, if it may be seen.
     *
     * @param int $contextid context the file is stored in
     * @param string $component component of the file
     * @param string $area area of the file
     * @param int $slot the question
     * @param string[] $args item number, folders and file name
     * @return \stored_file|null null when there is none or it may not be seen
     */
    public function get_file(int $contextid, string $component, string $area, int $slot, array $args): ?\stored_file {
        if (!in_array($slot, $this->attempt->get_slots()) || !$this->is_allowed_file($contextid, $area, $slot, $args)) {
            return null;
        }
        $answer = $this->attempt->get_question_attempt($slot);
        if (!$answer->check_file_access($this->get_options(), $component, $area, $args, false)) {
            return null;
        }
        $file = get_file_storage()->get_file_by_hash(sha1("/$contextid/$component/$area/" . implode('/', $args)));
        return $file && !$file->is_directory() ? $file : null;
    }

    /**
     * Closes what the question engine leaves open.
     *
     * @param int $contextid context the file is stored in
     * @param string $area area of the file
     * @param int $slot the question
     * @param string[] $args item number, folders and file name
     * @return bool
     */
    private function is_allowed_file(int $contextid, string $area, int $slot, array $args): bool {
        $answer = $this->attempt->get_question_attempt($slot);
        $contexts = [(int) $answer->get_question(false)->contextid, (int) $this->access->context()->id];
        if (!in_array($contextid, $contexts, true)) {
            return false;
        }
        $options = $this->get_options();
        if ($area === 'graderinfo') {
            return $this->asstaff;
        }
        if ($area === 'response_bf_comment' && !$options->manualcomment) {
            return false;
        }
        if (str_starts_with($area, 'response_')) {
            // The item number is a step. The engine does not check that it is a step of this answer.
            foreach ($answer->get_step_iterator() as $step) {
                if ((int) $step->get_id() === (int) ($args[0] ?? 0)) {
                    return true;
                }
            }
            return false;
        }
        return true;
    }
}
