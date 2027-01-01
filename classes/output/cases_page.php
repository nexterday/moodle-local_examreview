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
 * All objections of a student to one attempt.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\case_service;
use local_examreview\local\page;
use local_examreview\local\util;
use mod_quiz\quiz_attempt;

/**
 * The objections of a student, and the way to a new one when the exam itself cannot be seen any more.
 */
final class cases_page implements \core\output\renderable, \core\output\templatable {
    /**
     * Creates the page.
     *
     * @param access $access the quiz and its review
     * @param quiz_attempt $attempt the attempt
     * @param \stdClass[] $cases cases of the attempt by slot
     * @param int|null $slot the question that is open, 0 for the whole exam, null for none
     * @param string $error what is wrong with the text just sent
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var quiz_attempt the attempt */
        private readonly quiz_attempt $attempt,
        /** @var \stdClass[] cases of the attempt by slot */
        private readonly array $cases,
        /** @var int|null the question that is open, 0 for the whole exam, null for none */
        private readonly ?int $slot,
        /** @var string what is wrong with the text just sent */
        private readonly string $error = ''
    ) {
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $userid = (int) $this->attempt->get_userid();
        $row = $this->attempt->get_attempt();
        $visible = $this->access->get_status($userid, $row)->is_ok();
        $block = $this->access->get_object_block($userid, $row);
        $panel = null;
        if ($this->slot !== null) {
            $case = $this->cases[$this->slot] ?? null;
            $object = new case_panel($this->access, $row, $this->slot, $this->get_number($this->slot), $case, $this->error);
            $panel = $object->export_for_template($output);
        }
        $deadline = $this->access->get_window($userid)->timeobject;
        return [
            'panel' => $panel,
            'cases' => array_values(array_map(fn($case) => $this->export_case($case), $this->cases)),
            'nocases' => !$this->cases,
            'canobject' => !$block,
            'deadline' => !$block && $deadline ? get_string('object_until', 'local_examreview', util::date($deadline)) : '',
            'closed' => $block ? $block->get_title() : '',
            'questions' => $block ? [] : $this->get_questions(),
            'wholeurl' => !$block && $this->access->get_review()->is_on('allowwhole') ? $this->url(0) : '',
            'examurl' => $visible ? page::url($this->access, 'view', ['attempt' => $row->id])->out(false) : '',
            'quizurl' => (new \moodle_url('/mod/quiz/view.php', ['id' => $this->access->cm->id]))->out(false),
        ];
    }

    /**
     * Number of a question, as the student knows it.
     *
     * @param int $slot the question
     * @return string
     */
    private function get_number(int $slot): string {
        return $slot ? (string) $this->attempt->get_question_number($slot) : '';
    }

    /**
     * Address of this page with one question open.
     *
     * @param int $slot the question, 0 for the whole exam
     * @return string
     */
    private function url(int $slot): string {
        return page::url($this->access, 'cases', ['attempt' => $this->attempt->get_attemptid(), 'q' => $slot])->out(false);
    }

    /**
     * Numbers of all questions. Nothing else of them: the exam may not be visible now.
     *
     * @return array[]
     */
    private function get_questions(): array {
        $questions = [];
        foreach ($this->attempt->get_slots() as $slot) {
            if ($this->attempt->is_real_question($slot)) {
                $questions[] = [
                    'number' => $this->get_number((int) $slot), 'url' => $this->url((int) $slot),
                    'active' => (int) $slot === $this->slot, 'has' => isset($this->cases[$slot]),
                ];
            }
        }
        return $questions;
    }

    /**
     * One line of the list.
     *
     * @param \stdClass $case the case
     * @return array
     */
    private function export_case(\stdClass $case): array {
        $state = case_panel::get_visible_state($case->state);
        $writable = in_array($case->state, case_service::WRITABLE);
        return [
            'title' => $case->slot ? get_string('exam_question', 'local_examreview', $this->get_number((int) $case->slot))
                : get_string('wholeexam', 'local_examreview'),
            'state' => get_string('case_' . $state, 'local_examreview'),
            'stateclass' => $state,
            'info' => $writable ? get_string('object_kept', 'local_examreview', util::date((int) $case->timemodified))
                : get_string('case_info', 'local_examreview', (object) [
                    'receipt' => $case->receipt, 'time' => util::date((int) $case->timesubmitted),
                ]),
            'url' => $this->url((int) $case->slot),
            'active' => (int) $case->slot === $this->slot,
        ];
    }
}
