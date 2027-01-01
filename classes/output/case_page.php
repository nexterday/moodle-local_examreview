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
 * One objection, side by side with the answer and its mark.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\case_list;
use local_examreview\local\case_service;
use local_examreview\local\desk_service;
use local_examreview\local\exam_view;
use local_examreview\local\mark_writer;
use local_examreview\local\page;
use local_examreview\local\reply_service;
use local_examreview\local\util;

/**
 * Everything somebody needs to decide on one page.
 */
final class case_page implements \core\output\renderable, \core\output\templatable {
    /** @var int most decimals of a mark that is shown */
    private int $decimals;

    /**
     * Creates the page.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case
     * @param exam_view $view the attempt, as staff see it
     * @param \stdClass|null $typed what was entered and could not be saved
     * @param string $error why it could not be saved
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var \stdClass the case */
        private readonly \stdClass $case,
        /** @var exam_view the attempt, as staff see it */
        private readonly exam_view $view,
        /** @var \stdClass|null what was entered and could not be saved */
        private readonly ?\stdClass $typed = null,
        /** @var string why it could not be saved */
        private readonly string $error = ''
    ) {
        $this->decimals = $view->get_options()->markdp;
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $case = $this->case;
        $slot = (int) $case->slot;
        $numbers = desk_page::get_numbers($this->access, [$case]);
        $open = case_list::get($this->access, case_list::OPEN, (int) $case->entryid);
        $position = array_search((int) $case->id, array_map('intval', array_keys($open)));
        $holder = desk_service::get_holder($case);
        $step = desk_service::get_step($this->access, $case);
        $next = case_list::get_next($this->access, $case);
        return [
            'cmid' => (int) $this->access->cm->id,
            'case' => (int) $case->id,
            'sesskey' => sesskey(),
            'title' => desk_page::get_title($this->access, [$case], $numbers),
            'position' => $position === false ? '' : get_string('case_position', 'local_examreview', (object) [
                'number' => $position + 1, 'of' => count($open),
            ]),
            'deskurl' => page::url($this->access, 'desk')->out(false),
            'nexturl' => $next ? page::url($this->access, 'case', ['case' => $next])->out(false) : '',
            'html' => $slot ? $this->view->render($slot) : '',
            'attempturl' => $slot || case_list::is_blind($this->access, $case) ? '' : (new \moodle_url(
                '/mod/quiz/review.php',
                ['attempt' => $case->attemptid]
            ))->out(false),
            'name' => case_list::get_name($this->access, $case),
            'state' => get_string('staffcase_' . $case->state, 'local_examreview'),
            'stateclass' => $case->state,
            'receipt' => $case->receipt,
            'time' => util::date((int) $case->timesubmitted),
            'reason' => get_string('reason_' . $case->reason, 'local_examreview'),
            'text' => util::text_html($case->text),
            'error' => $this->error,
            'holder' => $holder ? fullname(\core_user::get_user($holder)) : '',
            'history' => $this->get_history(),
            'form' => $step && !$holder ? $this->get_form($step) : null,
            'canhold' => $step !== '',
            'canreopen' => in_array($case->state, case_list::DONE) && $this->access->can('decide')
                && !$this->access->get_review()->is_final(),
        ];
    }

    /**
     * Recommendation and decisions so far, the newest first.
     *
     * @return array[]
     */
    private function get_history(): array {
        global $DB;
        $rows = $DB->get_records('local_examreview_decision', ['caseid' => $this->case->id], 'id DESC');
        return array_values(array_map(function ($row) {
            $decided = (bool) $row->timedecided;
            $user = \core_user::get_user((int) ($decided ? $row->decidedby : $row->recommendedby));
            $raised = $row->markafter !== null && $row->outcome !== 'reject';
            return [
                'title' => get_string($decided ? 'history_decided' : 'history_recommended', 'local_examreview', (object) [
                    'name' => $user ? fullname($user) : get_string('unknownuser'),
                    'time' => util::date((int) ($decided ? $row->timedecided : $row->timerecommended)),
                ]),
                'outcome' => get_string('outcome_' . $row->outcome, 'local_examreview'),
                'marks' => $raised ? self::get_change($row, $this->decimals) : '',
                'reason' => util::text_html($row->reason),
                'note' => util::text_html($row->note),
            ];
        }, $rows));
    }

    /**
     * Old and new mark in one line.
     *
     * @param \stdClass $decision row of local_examreview_decision
     * @param int $decimals most decimals
     * @return string
     */
    public static function get_change(\stdClass $decision, int $decimals): string {
        return get_string('markchange', 'local_examreview', (object) [
            'before' => util::mark($decision->markbefore === null ? null : (float) $decision->markbefore, $decimals),
            'after' => util::mark((float) $decision->markafter, $decimals),
        ]);
    }

    /**
     * Values of the form: what was typed, or else what somebody has recommended.
     *
     * @param string $step decide or recommend
     * @return array
     */
    private function get_form(string $step): array {
        global $DB;
        $open = $DB->get_record('local_examreview_decision', ['caseid' => $this->case->id, 'timedecided' => 0]);
        $values = $this->typed ?? ($open ?: null);
        $mark = $values?->markafter ?? $values?->mark ?? null;
        $replies = array_values(array_map(
            fn($reply) => ['name' => $reply->name, 'text' => $reply->text],
            reply_service::get_all($this->access->get_review())
        ));
        return [
            'step' => $step,
            'button' => get_string($step === 'decide' ? 'decide_save' : 'recommend_save', 'local_examreview'),
            'hint' => $step === 'decide' ? '' : get_string('recommend_hint', 'local_examreview'),
            'held' => $step === 'decide' && $this->access->get_review()->is_on('holdrelease'),
            'outcomes' => array_map(fn($outcome) => [
                'value' => $outcome, 'name' => get_string('outcome_' . $outcome, 'local_examreview'),
                'checked' => $values && $values->outcome === $outcome,
            ], desk_service::OUTCOMES),
            'mark' => $this->case->slot ? $this->get_mark_values(is_numeric($mark) ? (float) $mark : null) : null,
            'reason' => $values ? (string) $values->reason : '',
            'note' => $values ? (string) $values->note : '',
            'revision' => (int) $this->case->revision,
            'replies' => $replies ? ['rows' => $replies] : null,
            'max' => util::MAX_TEXT,
        ];
    }

    /**
     * Marks, total and grade for the preview.
     *
     * @param float|null $mark the new mark so far
     * @return array
     */
    private function get_mark_values(?float $mark): array {
        $quiz = $this->access->quiz;
        $slot = (int) $this->case->slot;
        $present = $this->view->attempt->get_question_attempt($slot)->get_mark();
        [$lowest, $highest] = mark_writer::get_limits($this->view->attempt, $slot);
        $lowest = desk_service::can_lower($this->access) ? $lowest : max($lowest, (float) $present);
        $sum = (float) $this->view->attempt->get_sum_marks();
        $scale = (float) $quiz->sumgrades > 0 ? (float) $quiz->grade / (float) $quiz->sumgrades : 0.0;
        $decimals = (int) $quiz->decimalpoints;
        return [
            'value' => $mark === null ? '' : util::mark($mark, 5),
            'before' => $present === null ? '' : util::plain_mark($present),
            'beforetext' => util::mark($present === null ? null : (float) $present, $this->decimals),
            'lowest' => util::plain_mark($lowest), 'highest' => util::plain_mark($highest),
            // With certainty the highest mark is above the one that counts as full.
            'full' => util::plain_mark((float) $this->view->attempt->get_question_attempt($slot)->get_max_mark()),
            'range' => get_string('mark_range', 'local_examreview', (object) [
                'min' => util::mark($lowest, 5), 'max' => util::mark($highest, 5),
            ]),
            'sum' => util::plain_mark($sum), 'sumtext' => util::mark($sum, $decimals),
            'summax' => util::mark((float) $quiz->sumgrades, $decimals),
            'scale' => $scale, 'decimals' => $decimals, 'gradetext' => util::mark($sum * $scale, $decimals),
            'grademax' => util::mark((float) $quiz->grade, $decimals), 'hasgrade' => $scale > 0,
        ];
    }
}
