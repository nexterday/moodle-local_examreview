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
 * The desk: all objections, grouped by question.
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
use local_examreview\local\correction_service;
use local_examreview\local\desk_service;
use local_examreview\local\page;
use local_examreview\local\reply_service;
use local_examreview\local\review;
use local_examreview\local\util;

/**
 * Shows where the work is, and leads to the next case.
 */
final class desk_page implements \core\output\renderable, \core\output\templatable {
    /** @var int Cases on one page of the list of a question. */
    public const PAGE = 50;

    /** @var array Cases of the filter. */
    private array $cases;

    /** @var string[] numbers of the questions by slot */
    private array $numbers;

    /**
     * Creates the page.
     *
     * @param access $access the quiz and its review
     * @param string $filter one of case_list::FILTERS
     * @param int|null $entryid the question whose cases are listed, 0 for the whole exam, null for the overview
     * @param int $page page of this list
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var string one of case_list::FILTERS */
        private readonly string $filter,
        /** @var int|null the question whose cases are listed, 0 for the whole exam, null for the overview */
        private readonly ?int $entryid,
        /** @var int page of this list */
        private readonly int $page = 0
    ) {
        $this->cases = case_list::get($access, case_list::FILTERS[$filter], $entryid);
        $this->numbers = self::get_numbers($access, $this->cases);
    }

    /**
     * Numbers of the questions, read from one attempt.
     *
     * @param access $access the quiz and its review
     * @param \stdClass[] $cases cases
     * @return string[] by slot
     */
    public static function get_numbers(access $access, array $cases): array {
        if (!$cases) {
            return [];
        }
        $attempt = $access->get_attempt((int) reset($cases)->attemptid);
        $numbers = [];
        foreach ($attempt->get_slots() as $slot) {
            $numbers[$slot] = (string) $attempt->get_question_number($slot);
        }
        return $numbers;
    }

    /**
     * Name of the question of some cases.
     *
     * @param access $access the quiz and its review
     * @param \stdClass[] $cases cases of one question
     * @param string[] $numbers numbers by slot
     * @return string
     */
    public static function get_title(access $access, array $cases, array $numbers): string {
        $case = reset($cases);
        if (!$case->slot) {
            return get_string('wholeexam', 'local_examreview');
        }
        $name = util::name((string) $case->questionname, $access->context());
        $slots = array_unique(array_column($cases, 'slot'));
        // Random questions stand at another place for each student.
        return count($slots) > 1 ? $name : get_string('desk_question', 'local_examreview', (object) [
            'number' => $numbers[$case->slot] ?? $case->slot, 'name' => $name,
        ]);
    }

    /**
     * Number of cases on all pages of the list.
     *
     * @return int
     */
    public function count(): int {
        return count($this->cases);
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $review = $this->access->get_review();
        $next = case_list::get_next($this->access);
        $held = case_list::count($this->access, [case_service::DECIDED]);
        $total = case_list::count($this->access, case_list::FILTERS['all']);
        $deciding = $review->get_state() === review::DECIDING;
        $data = [
            'cmid' => (int) $this->access->cm->id,
            'sesskey' => sesskey(),
            'filters' => $this->get_filters(),
            'nextcase' => $next ? page::url($this->access, 'case', ['case' => $next])->out(false) : '',
            'canrelease' => $held && $this->access->can('decide') ? $held : false,
            'canfinish' => $deciding && $this->access->can('manage') && !desk_service::count_unsettled($review),
            'empty' => $this->cases ? '' : get_string($total ? 'desk_nothing' : 'desk_none', 'local_examreview'),
            'replies' => $this->get_replies(),
            'isfinal' => $review->is_final(),
        ];
        if ($this->entryid === null) {
            return $data + ['groups' => $this->get_cards()];
        }
        $shown = array_slice($this->cases, $this->page * self::PAGE, self::PAGE, true);
        return $data + ['list' => [
            'title' => $this->cases ? self::get_title($this->access, $this->cases, $this->numbers) : '',
            'backurl' => page::url($this->access, 'desk', ['filter' => $this->filter])->out(false),
            'rows' => array_values(array_map(fn($case) => $this->export_case($case), $shown)),
        ]];
    }

    /**
     * Filters with their numbers.
     *
     * @return array[]
     */
    private function get_filters(): array {
        $filters = [];
        foreach (case_list::FILTERS as $name => $states) {
            $count = case_list::count($this->access, $states);
            if ($name === 'decided' && !$count && !$this->access->get_review()->is_on('holdrelease')) {
                continue;
            }
            $filters[] = [
                'name' => get_string('filter_' . $name, 'local_examreview'), 'count' => $count,
                'active' => $name === $this->filter,
                'url' => page::url($this->access, 'desk', ['filter' => $name])->out(false),
            ];
        }
        return $filters;
    }

    /**
     * One card for each question.
     *
     * @return array[]
     */
    private function get_cards(): array {
        $answers = case_list::get_answers($this->cases);
        $groups = [];
        foreach ($this->cases as $case) {
            $groups[(int) $case->entryid][$case->id] = $case;
        }
        $cards = [];
        $correct = correction_service::can($this->access) && !$this->access->get_review()->is_final();
        foreach ($groups as $entryid => $cases) {
            $open = array_filter($cases, fn($case) => in_array($case->state, case_list::OPEN));
            $first = $open ? reset($open) : null;
            $cards[] = [
                'title' => self::get_title($this->access, $cases, $this->numbers),
                'count' => get_string('desk_count', 'local_examreview', count($cases)),
                'facts' => $this->get_facts($cases, $answers),
                'url' => page::url($this->access, 'desk', ['filter' => $this->filter, 'q' => $entryid])->out(false),
                'firsturl' => $first ? page::url($this->access, 'case', ['case' => $first->id])->out(false) : '',
                'correcturl' => $entryid && $correct ? page::url($this->access, 'correct', ['q' => $entryid])->out(false) : '',
                'size' => count($cases),
            ];
        }
        // Most objections first: a faulty question shows itself.
        usort($cards, fn($a, $b) => $b['size'] <=> $a['size']);
        return $cards;
    }

    /**
     * What the cases of a question have in common.
     *
     * @param \stdClass[] $cases cases
     * @param string[] $answers short answers by case
     * @return string[]
     */
    private function get_facts(array $cases, array $answers): array {
        $facts = [];
        $reasons = array_count_values(array_column($cases, 'reason'));
        arsort($reasons);
        $facts[] = implode(', ', array_map(
            fn($reason, $count) => get_string('reason_' . $reason, 'local_examreview') . ": $count",
            array_keys($reasons),
            $reasons
        ));
        $same = array_count_values(array_filter(array_intersect_key($answers, $cases), fn($answer) => $answer !== ''));
        arsort($same);
        if ($same && reset($same) > 1) {
            $facts[] = get_string('desk_sameanswer', 'local_examreview', (object) [
                'count' => reset($same), 'answer' => shorten_text((string) key($same), 80),
            ]);
        }
        $waiting = count(array_filter($cases, fn($case) => $case->state === case_service::RECOMMENDED));
        if ($waiting) {
            $facts[] = get_string('desk_waiting', 'local_examreview', $waiting);
        }
        return $facts;
    }

    /**
     * One line of the list.
     *
     * @param \stdClass $case the case
     * @return array
     */
    private function export_case(\stdClass $case): array {
        $holder = desk_service::get_holder($case);
        $days = (int) get_config('local_examreview', 'overduedays');
        $open = in_array($case->state, case_list::OPEN);
        return [
            'name' => case_list::get_name($this->access, $case),
            'receipt' => $case->receipt,
            'state' => get_string('staffcase_' . $case->state, 'local_examreview'),
            'stateclass' => $case->state,
            'time' => util::date((int) $case->timesubmitted),
            'reason' => get_string('reason_' . $case->reason, 'local_examreview'),
            'text' => shorten_text((string) $case->text, 160),
            'holder' => $holder ? fullname(\core_user::get_user($holder)) : '',
            'overdue' => $open && $days && (int) $case->timesubmitted < util::now() - $days * DAYSECS,
            'url' => page::url($this->access, 'case', ['case' => $case->id])->out(false),
        ];
    }

    /**
     * Saved texts, for those who can use them.
     *
     * @return array|null
     */
    private function get_replies(): ?array {
        if (!$this->access->can('answer')) {
            return null;
        }
        $rows = array_map(
            fn($reply) => ['reply' => (int) $reply->id, 'text' => $reply->text],
            array_values(reply_service::get_all($this->access->get_review()))
        );
        return $rows ? ['rows' => $rows] : null;
    }
}
