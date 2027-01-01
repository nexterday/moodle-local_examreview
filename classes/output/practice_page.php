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
 * Learning review of a student.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\exam_view;
use local_examreview\local\page;
use local_examreview\local\practice_service;
use local_examreview\local\util;

/**
 * One question at a time: try again, look at the solution, say what went wrong, ask.
 */
final class practice_page implements \core\output\renderable, \core\output\templatable {
    /** @var \stdClass[] questions by slot */
    private array $questions;

    /** @var int the question on the page, 0 for none */
    public readonly int $slot;

    /** @var bool whether the page shows a try, not the original question */
    public readonly bool $istry;

    /**
     * Creates the page.
     *
     * @param access $access the quiz and its review
     * @param practice_service $practice the attempt and what was done about it
     * @param exam_view $view the original answers
     * @param int $slot the question, 0 for the first open one
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var practice_service the attempt and what was done about it */
        private readonly practice_service $practice,
        /** @var exam_view the original answers */
        private readonly exam_view $view,
        int $slot
    ) {
        $this->questions = $practice->get_questions();
        $open = array_keys(array_filter($this->questions, fn($question) => $question->open));
        $wrong = array_keys(array_filter($this->questions, fn($question) => $question->wrong));
        $this->slot = isset($this->questions[$slot]) ? $slot : ($open[0] ?? $wrong[0] ?? 0);
        $question = $this->questions[$this->slot] ?? null;
        $this->istry = $question && $question->row && $question->row->qubaid && !practice_service::is_solution_visible($question);
    }

    /**
     * The question on the page.
     *
     * @return \stdClass|null
     */
    public function get_current(): ?\stdClass {
        return $this->questions[$this->slot] ?? null;
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $wrong = array_filter($this->questions, fn($question) => $question->wrong);
        $settled = array_filter($wrong, fn($question) => !$question->open);
        $attemptid = $this->practice->attempt->get_attemptid();
        $attempts = $this->access->get_attempts((int) $this->practice->attempt->get_userid());
        ksort($attempts);
        return [
            'cmid' => (int) $this->access->cm->id, 'attempt' => $attemptid, 'slot' => $this->slot, 'sesskey' => sesskey(),
            'progress' => get_string('practice_progress', 'local_examreview', (object) [
                'done' => count($settled), 'all' => count($wrong),
            ]),
            'percent' => $wrong ? round(100 * count($settled) / count($wrong)) : 100,
            'allright' => !$wrong,
            'retention' => (int) get_config('local_examreview', 'retentionlearning'),
            'finished' => $wrong && count($wrong) === count($settled),
            'pointsurl' => (new \moodle_url('/local/examreview/points.php', ['id' => $this->access->course->id]))->out(false),
            'attempts' => count($attempts) < 2 ? [] : array_values(array_map(fn($row) => [
                'number' => $row->attempt, 'active' => (int) $row->id === $attemptid,
                'url' => page::url($this->access, 'practice', ['attempt' => $row->id])->out(false),
            ], $attempts)),
            'questions' => array_values(array_map(fn($question) => $this->export_question($question), $this->questions)),
            'current' => $this->slot ? $this->export_current($this->questions[$this->slot]) : null,
        ];
    }

    /**
     * One entry of the list of questions.
     *
     * @param \stdClass $question the question
     * @return array
     */
    private function export_question(\stdClass $question): array {
        $state = match (true) {
            !$question->wrong => 'right', (bool) ($question->row->solved ?? false) => 'solved',
            !$question->open => 'aside', default => 'open',
        };
        return [
            'number' => $question->number, 'state' => $state, 'lost' => $state === 'open', 'good' => $state === 'solved',
            'active' => $question->slot === $this->slot,
            'label' => get_string('exam_question', 'local_examreview', $question->number) . ', '
                . get_string('point_' . $state, 'local_examreview'),
            'short' => get_string('pointshort_' . $state, 'local_examreview'),
            'url' => $this->url($question->slot),
        ];
    }

    /**
     * Address of a question.
     *
     * @param int $slot the question
     * @return string
     */
    private function url(int $slot): string {
        $params = ['attempt' => $this->practice->attempt->get_attemptid(), 'q' => $slot];
        return page::url($this->access, 'practice', $params)->out(false);
    }

    /**
     * The question on the page with everything one can do.
     *
     * @param \stdClass $question the question
     * @return array
     */
    private function export_current(\stdClass $question): array {
        $row = $question->row;
        $open = array_filter($this->questions, fn($other) => $other->open && $other->slot !== $question->slot);
        $later = array_filter($open, fn($other) => $other->slot > $question->slot);
        $next = reset($later) ?: reset($open);
        $solution = practice_service::is_solution_visible($question);
        $finished = $this->istry && $this->practice->is_finished($row);
        $left = $this->practice->get_limit() - (int) ($row->tries ?? 0);
        return [
            'title' => get_string('exam_question', 'local_examreview', $question->number),
            'state' => $row && $row->solved ? get_string('point_solved', 'local_examreview') : '',
            'html' => $solution ? $this->view->render($question->slot) : '',
            'try' => $this->istry ? ['html' => $this->practice->render_try($question), 'running' => !$finished] : null,
            'start' => !$solution && !$this->istry,
            'again' => $finished && $this->practice->can_try($question),
            'left' => get_string('practice_left', 'local_examreview', max(0, $left)),
            'canreveal' => !$solution,
            'wrong' => $question->wrong,
            'aside' => (bool) ($row->aside ?? false), 'canaside' => $question->wrong && !($row->solved ?? false),
            'note' => $question->wrong ? [
                'causes' => array_map(fn($cause) => [
                    'value' => $cause, 'name' => get_string('cause_' . $cause, 'local_examreview'),
                    'checked' => ($row->cause ?? '') === $cause,
                ], practice_service::CAUSES),
                'text' => (string) ($row->note ?? ''), 'max' => util::MAX_TEXT,
            ] : null,
            'ask' => $this->export_ask($question->slot),
            'nexturl' => $next ? $this->url($next->slot) : '',
        ];
    }

    /**
     * The question to the teacher.
     *
     * @param int $slot the question
     * @return array|null
     */
    private function export_ask(int $slot): ?array {
        $row = $this->practice->get_question($slot);
        if (!$row && !$this->access->get_review()->is_on('askquestions')) {
            return null;
        }
        $answered = $row && $row->timeanswered;
        return [
            'text' => $row ? (string) $row->text : '', 'sent' => $row ? util::date((int) $row->timecreated) : '',
            'answered' => (bool) $answered, 'texthtml' => $row ? util::text_html($row->text) : '',
            'answer' => $answered ? util::text_html($row->answer) : '', 'max' => util::MAX_TEXT,
        ];
    }
}
