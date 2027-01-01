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
 * The objection to one question, as the student sees it.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\case_service;
use local_examreview\local\desk_service;
use local_examreview\local\util;

/**
 * Form for an objection, or how it stands.
 */
final class case_panel implements \core\output\renderable, \core\output\templatable {
    /**
     * Creates the panel.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $attempt row of the attempt
     * @param int $slot the question, 0 for the whole exam
     * @param string $number number of the question
     * @param \stdClass|null $case the case, with its text
     * @param string $error what is wrong with the text just sent
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var \stdClass row of the attempt */
        private readonly \stdClass $attempt,
        /** @var int the question, 0 for the whole exam */
        private readonly int $slot,
        /** @var string number of the question */
        private readonly string $number,
        /** @var \stdClass|null the case, with its text */
        private readonly ?\stdClass $case,
        /** @var string what is wrong with the text just sent */
        private readonly string $error = ''
    ) {
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $userid = (int) $this->attempt->userid;
        $deadline = $this->access->get_window($userid)->timeobject;
        $block = $this->access->get_object_block($userid, $this->attempt);
        $case = $this->case;
        $sent = $case && !in_array($case->state, case_service::WRITABLE);
        $data = [
            'title' => $this->slot ? get_string('object_question', 'local_examreview', $this->number)
                : get_string('object_whole', 'local_examreview'),
            'cmid' => (int) $this->access->cm->id,
            'attempt' => (int) $this->attempt->id,
            'slot' => $this->slot,
            'sesskey' => sesskey(),
            'deadline' => $deadline ? get_string('object_until', 'local_examreview', util::date($deadline)) : '',
            'error' => $this->error,
        ];
        if ($sent) {
            return $data + ['sent' => $this->export_sent($case, $deadline)];
        }
        if ($block) {
            return $data + ['closed' => ['text' => $block->get_title(), 'next' => $block->get_next()]];
        }
        return $data + ['form' => [
            'reasons' => array_map(fn($reason) => [
                'value' => $reason, 'name' => get_string('reason_' . $reason, 'local_examreview'),
                'checked' => $case && $case->reason === $reason,
            ], case_service::get_reasons($this->slot)),
            'text' => $case ? (string) $case->text : '',
            'revision' => $case ? (int) $case->revision : 0,
            'max' => util::MAX_TEXT,
            'kept' => $case ? get_string('object_kept', 'local_examreview', util::date((int) $case->timemodified)) : '',
            'takenback' => $case && $case->state === case_service::WITHDRAWN,
        ]];
    }

    /**
     * An objection that was sent.
     *
     * @param \stdClass $case the case
     * @param int $deadline last moment for an objection
     * @return array
     */
    private function export_sent(\stdClass $case, int $deadline): array {
        $state = self::get_visible_state($case->state);
        $again = !$deadline || util::now() <= $deadline;
        return [
            'state' => get_string('case_' . $state, 'local_examreview'),
            'stateclass' => $state,
            'receipt' => $case->receipt,
            'time' => util::date((int) $case->timesubmitted),
            'reason' => get_string('reason_' . $case->reason, 'local_examreview'),
            'text' => util::text_html($case->text),
            'canwithdraw' => $case->state === case_service::SUBMITTED,
            'decision' => $this->export_decision($case),
            'ask' => $again ? 'withdraw_ask' : 'withdraw_asklate',
        ];
    }

    /**
     * The decision, if the student may know it. While the grade is hidden, also the outcome would tell too much.
     *
     * @param \stdClass $case the case
     * @return array|null
     */
    private function export_decision(\stdClass $case): ?array {
        $row = desk_service::get_last($case, true);
        if (!$row) {
            return null;
        }
        if ($this->access->is_grade_hidden((int) $case->userid)) {
            return ['hidden' => true];
        }
        $review = $this->access->get_review();
        $quiz = $this->access->quiz;
        $decimals = (int) $quiz->questiondecimalpoints === -1 ? (int) $quiz->decimalpoints : (int) $quiz->questiondecimalpoints;
        $marks = $row->markafter !== null && $row->outcome !== 'reject'
            && $review->get_int('showmarks') >= \question_display_options::MARK_AND_MAX;
        $user = $review->is_on('showmarkers') ? \core_user::get_user((int) $row->decidedby) : null;
        return [
            'outcome' => get_string('outcome_student_' . $row->outcome, 'local_examreview'),
            'good' => $row->outcome !== 'reject',
            'marks' => $marks ? case_page::get_change($row, $decimals) : '',
            'reason' => util::text_html($row->reason),
            'time' => util::date((int) $row->timedecided),
            'name' => $user ? fullname($user) : '',
            'again' => $case->state !== case_service::RELEASED,
        ];
    }

    /**
     * What a student learns about the state. Inner steps of the staff are none of them.
     *
     * @param string $state the state of a case
     * @return string
     */
    public static function get_visible_state(string $state): string {
        return in_array($state, [case_service::RECOMMENDED, case_service::DECIDED]) ? case_service::INWORK : $state;
    }
}
