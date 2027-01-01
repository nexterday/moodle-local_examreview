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
 * The marked exam as a student sees it.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\case_service;
use local_examreview\local\correction_service;
use local_examreview\local\exam_view;
use local_examreview\local\page;
use local_examreview\local\util;

/**
 * Head with time and total, list of questions, and one question.
 */
final class exam_page implements \core\output\renderable, \core\output\templatable {
    /** @var \stdClass[] questions of the exam by slot */
    private array $questions;

    /** @var \stdClass[] objections to this attempt by slot */
    private array $cases;

    /** @var int the question on the page, 0 when the filter leaves none */
    public readonly int $slot;

    /**
     * Chooses the question to show.
     *
     * @param access $access the quiz and its review
     * @param exam_view $view the attempt
     * @param int $slot the question asked for, 0 for the first one
     * @param bool $lostonly whether only questions with lost marks are listed
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var exam_view the attempt */
        private readonly exam_view $view,
        int $slot,
        /** @var bool whether only questions with lost marks are listed */
        private readonly bool $lostonly
    ) {
        $this->questions = $view->get_questions();
        $this->cases = case_service::get_for_attempt($access->get_review(), $view->attempt->get_attemptid());
        $listed = array_keys($this->get_listed());
        $this->slot = in_array($slot, $listed) ? $slot : (int) ($listed[0] ?? 0);
    }

    /**
     * Questions that pass the filter.
     *
     * @return \stdClass[]
     */
    private function get_listed(): array {
        return $this->lostonly ? array_filter($this->questions, fn($question) => $question->lost) : $this->questions;
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        global $USER;
        $listed = $this->get_listed();
        $slots = array_keys($listed);
        $position = array_search($this->slot, $slots);
        $end = $this->access->get_end((int) $USER->id);
        $data = [
            'student' => fullname($USER),
            'quizurl' => (new \moodle_url('/mod/quiz/view.php', ['id' => $this->access->cm->id]))->out(false),
            'secondsleft' => $end ? max(0, $end - util::now()) : 0,
            'haslimit' => (bool) $end,
            'endtext' => get_string('exam_until', 'local_examreview', util::date($end)),
            'instructions' => util::text_html($this->access->get_review()->record->instructions),
            'total' => $this->get_total(),
            'attempts' => $this->get_attempts(),
            'questions' => array_values(array_map(fn($question) => $this->export_question($question), $listed)),
            'nolost' => $this->lostonly && !$listed,
            'canfilter' => $this->view->shows_marks(),
            'lostonly' => $this->lostonly,
            'filterurl' => $this->url($this->slot, !$this->lostonly),
            'allurl' => $this->url(0, false),
            'casesurl' => $this->shows_cases()
                ? page::url($this->access, 'cases', ['attempt' => $this->view->attempt->get_attemptid()])->out(false) : '',
            'casescount' => count($this->cases),
            'watermark' => self::get_watermark(fullname($USER)),
        ];
        if ($this->slot) {
            $data['current'] = [
                'html' => $this->view->render($this->slot),
                'panel' => $this->get_panel($output),
                'correction' => $this->get_correction(),
                'position' => get_string('exam_position', 'local_examreview', (object) [
                    'number' => $position + 1, 'of' => count($slots),
                ]),
                'previous' => $position > 0 ? $this->url($slots[$position - 1], $this->lostonly) : '',
                'next' => $position < count($slots) - 1 ? $this->url($slots[$position + 1], $this->lostonly) : '',
            ];
        }
        return $data;
    }

    /**
     * Whether the review has objections, or had them.
     *
     * @return bool
     */
    private function shows_cases(): bool {
        return $this->access->get_review()->is_on('allowobject') || $this->cases;
    }

    /**
     * The objection to the question on the page.
     *
     * @param \core\output\renderer_base $output the renderer
     * @return array|null null when there can be none
     */
    private function get_panel(\core\output\renderer_base $output): ?array {
        $question = $this->questions[$this->slot];
        if (!$question->real || !$this->shows_cases()) {
            return null;
        }
        $row = $this->view->attempt->get_attempt();
        $case = $this->cases[$this->slot] ?? null;
        return (new case_panel($this->access, $row, $this->slot, (string) $question->number, $case))->export_for_template($output);
    }

    /**
     * Why the mark of this question was changed for everybody, for students who can see their marks.
     *
     * @return array|null
     */
    private function get_correction(): ?array {
        global $USER;
        if (!$this->view->shows_marks() || $this->access->is_grade_hidden((int) $USER->id)) {
            return null;
        }
        $attemptid = $this->view->attempt->get_attemptid();
        $row = correction_service::get_for_answer($this->access->get_review(), $attemptid, $this->slot);
        return $row ? ['reason' => util::text_html($row->reason), 'time' => util::date((int) $row->timecreated)] : null;
    }

    /**
     * Address of a question.
     *
     * @param int $slot the question
     * @param bool $lostonly whether the filter stays on
     * @return string
     */
    private function url(int $slot, bool $lostonly): string {
        $params = ['attempt' => $this->view->attempt->get_attemptid()];
        $params += $slot ? ['q' => $slot] : [];
        $params += $lostonly ? ['lost' => 1] : [];
        return page::url($this->access, 'view', $params)->out(false);
    }

    /**
     * One entry of the list of questions.
     *
     * @param \stdClass $question from exam_view::get_questions()
     * @return array
     */
    private function export_question(\stdClass $question): array {
        $decimals = $this->view->get_options()->markdp;
        $marks = $this->view->shows_marks() && $question->real && $question->max > 0;
        $a = (object) [
            'number' => $question->number, 'mark' => util::mark($question->mark ?? 0.0, $decimals),
            'max' => util::mark($question->max, $decimals),
        ];
        $label = $question->real ? get_string('exam_question', 'local_examreview', $question->number)
            : get_string('exam_information', 'local_examreview');
        if ($marks) {
            $label = get_string($question->lost ? 'exam_questionlost' : 'exam_questionfull', 'local_examreview', $a);
        }
        $case = $this->cases[$question->slot] ?? null;
        if ($case) {
            $state = get_string('case_' . case_panel::get_visible_state($case->state), 'local_examreview');
            $label = get_string('exam_questioncase', 'local_examreview', (object) ['question' => $label, 'state' => $state]);
        }
        return [
            'case' => (bool) $case,
            'number' => $question->real ? $question->number : 'i',
            'marks' => $marks ? $a->mark . '/' . $a->max : '',
            'label' => $label,
            'lost' => $question->lost,
            'active' => $question->slot === $this->slot,
            'url' => $this->url($question->slot, $this->lostonly),
        ];
    }

    /**
     * Total mark, and the grade when it uses another scale.
     *
     * @return array|null null when it may not be seen
     */
    private function get_total(): ?array {
        if (!$this->view->shows_total()) {
            return null;
        }
        $quiz = $this->access->quiz;
        $sum = (float) $this->view->attempt->get_sum_marks();
        $decimals = (int) $quiz->decimalpoints;
        $total = ['mark' => util::mark($sum, $decimals), 'max' => util::mark((float) $quiz->sumgrades, $decimals), 'grade' => ''];
        if ((float) $quiz->grade > 0 && abs((float) $quiz->grade - (float) $quiz->sumgrades) > 0.00001) {
            $grade = quiz_rescale_grade($sum, $quiz, false);
            $total['grade'] = get_string('exam_grade', 'local_examreview', (object) [
                'grade' => util::mark((float) $grade, $decimals), 'max' => util::mark((float) $quiz->grade, $decimals),
            ]);
        }
        return $total;
    }

    /**
     * Links to all attempts, when there are several.
     *
     * @return array[]
     */
    private function get_attempts(): array {
        global $USER;
        $attempts = $this->access->get_attempts((int) $USER->id);
        if (count($attempts) < 2) {
            return [];
        }
        \core_collator::asort_objects_by_property($attempts, 'attempt', \core_collator::SORT_NUMERIC);
        return array_values(array_map(fn($attempt) => [
            'number' => $attempt->attempt,
            'active' => (int) $attempt->id === (int) $this->view->attempt->get_attemptid(),
            'url' => page::url($this->access, 'view', ['attempt' => $attempt->id])->out(false),
        ], $attempts));
    }

    /**
     * Name and time as a pale pattern behind the question. It does not stop a photo, it says whose screen it was.
     *
     * @param string $name the student
     * @return string address of a picture, made of the picture itself
     */
    private static function get_watermark(string $name): string {
        $text = htmlspecialchars($name . '  ' . userdate(util::now(), '%Y-%m-%d %H:%M', 99, false), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="420" height="190"><text x="10" y="150" font-family="sans-serif" '
            . 'font-size="17" fill="#808080" fill-opacity="0.16" transform="rotate(-18 10 150)">' . $text . '</text></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
