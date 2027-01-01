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
 * Corrects one question for everybody: choose, look, start.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\case_list;
use local_examreview\local\correction_service;
use local_examreview\local\page;
use local_examreview\local\util;

/**
 * List of questions and corrections, or the form for one question with its preview.
 */
final class correct_page implements \core\output\renderable, \core\output\templatable {
    /**
     * Creates the page.
     *
     * @param access $access the quiz and its review
     * @param int $entryid question of the question bank, 0 for the list
     * @param \stdClass|null $typed what was entered: kind, answers, points, reason
     * @param \stdClass|null $plan what it would change
     * @param string $error why it was refused
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var int question of the question bank, 0 for the list */
        private readonly int $entryid,
        /** @var \stdClass|null what was entered */
        private readonly ?\stdClass $typed = null,
        /** @var \stdClass|null what it would change */
        private readonly ?\stdClass $plan = null,
        /** @var string why it was refused */
        private readonly string $error = ''
    ) {
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $data = [
            'cmid' => (int) $this->access->cm->id, 'sesskey' => sesskey(), 'error' => $this->error,
            'isfinal' => $this->access->get_review()->is_final(),
        ];
        if ($this->entryid) {
            return $data + ['form' => $this->get_form()];
        }
        return $data + ['list' => ['questions' => $this->get_questions()], 'corrections' => $this->get_corrections()];
    }

    /**
     * Name of a question for a heading.
     *
     * @param \stdClass[] $rows answers to this question
     * @param string[] $numbers numbers of the questions by slot
     * @return string
     */
    private function get_title(array $rows, array $numbers): string {
        $cases = array_map(fn($row) => (object) ['slot' => $row->slot, 'questionname' => $row->questionname], $rows);
        return desk_page::get_title($this->access, $cases, $numbers);
    }

    /**
     * Questions of the exam with what speaks for a correction: many objections, few marks.
     *
     * @return array[]
     */
    private function get_questions(): array {
        $groups = [];
        foreach (correction_service::get_answers($this->access) as $row) {
            $groups[$row->entryid][] = $row;
        }
        $first = reset($groups);
        $numbers = $first ? desk_page::get_numbers($this->access, $first) : [];
        $objections = array_count_values(array_column(case_list::get($this->access, case_list::FILTERS['all']), 'entryid'));
        $questions = [];
        foreach ($groups as $entryid => $rows) {
            $share = array_sum(array_map(fn($row) => (float) $row->mark / $row->maxmark, $rows)) / count($rows);
            $questions[] = [
                'title' => $this->get_title($rows, $numbers),
                'average' => round($share * 100), 'answers' => count($rows), 'objections' => $objections[$entryid] ?? 0,
                'url' => page::url($this->access, 'correct', ['q' => $entryid])->out(false),
            ];
        }
        return $questions;
    }

    /**
     * Form for one question.
     *
     * @return array
     */
    private function get_form(): array {
        $rows = correction_service::get_answers($this->access, $this->entryid);
        if (!$rows) {
            throw new \moodle_exception('error_noquestion', 'local_examreview');
        }
        $typed = $this->typed ?? (object) ['kind' => 'full', 'answers' => [], 'points' => '', 'reason' => ''];
        $answers = [];
        foreach (correction_service::group_answers($rows) as $hash => $group) {
            $answers[] = [
                'value' => $hash, 'checked' => in_array($hash, $typed->answers, true), 'count' => $group->count,
                'full' => $group->full === $group->count,
                'answer' => $group->answer === '' ? get_string('noanswer', 'local_examreview') : shorten_text($group->answer, 160),
            ];
        }
        return [
            'entryid' => $this->entryid,
            'title' => $this->get_title($rows, desk_page::get_numbers($this->access, $rows)),
            'backurl' => page::url($this->access, 'correct')->out(false),
            'isfull' => $typed->kind === 'full', 'isanswers' => $typed->kind === 'answers', 'ispoints' => $typed->kind === 'points',
            'answers' => $answers,
            'points' => is_float($typed->points) ? util::mark($typed->points, 5) : (string) $typed->points,
            'max' => get_string('correct_max', 'local_examreview', util::mark(max(array_column($rows, 'maxmark')), 5)),
            'reason' => $typed->reason, 'maxlength' => util::MAX_TEXT,
            'plan' => $this->plan ? [
                'changes' => get_string('plan_changes', 'local_examreview', (object) [
                    'count' => count($this->plan->items), 'all' => $this->plan->all,
                ]),
                'grades' => $this->plan->grades, 'pass' => $this->plan->pass, 'haspass' => $this->plan->haspass,
                'key' => $this->plan->key, 'possible' => (bool) $this->plan->items,
            ] : null,
        ];
    }

    /**
     * Corrections so far.
     *
     * @return array[]
     */
    private function get_corrections(): array {
        global $DB;
        $corrections = [];
        $newest = [];
        foreach (correction_service::get_all($this->access->get_review()) as $row) {
            $user = $row->usercreated ? \core_user::get_user((int) $row->usercreated) : null;
            $running = in_array($row->state, ['running', 'undoing']);
            $refused = (int) $row->refused ? $DB->get_records_select(
                'local_examreview_correctionitem',
                "correctionid = ? AND state IN ('refused', 'kept')",
                [$row->id],
                'id',
                'id, userid, reason',
                0,
                20
            ) : [];
            $corrections[] = [
                'id' => (int) $row->id,
                'title' => util::name($row->questionname, $this->access->context()),
                'kind' => get_string('correct_' . $row->kind, 'local_examreview'),
                'points' => $row->kind === 'points' ? util::mark((float) $row->points, 5) : '',
                'reason' => util::text_html($row->reason),
                'state' => get_string('correction_' . $row->state, 'local_examreview'), 'running' => $running,
                'progress' => get_string('correction_progress', 'local_examreview', $row),
                'percent' => $row->total ? round(100 * ($row->done + $row->refused) / $row->total) : 100,
                'info' => get_string('correction_info', 'local_examreview', (object) [
                    'name' => $user ? fullname($user) : get_string('unknownuser'), 'time' => util::date((int) $row->timecreated),
                ]),
                'canundo' => $row->state === 'done' && !isset($newest[$row->entryid]) && !$this->access->get_review()->is_final(),
                'refused' => array_values(array_map(fn($item) => $this->export_refused($item), $refused)),
            ];
            if ($row->state !== 'undone') {
                $newest[$row->entryid] = true;
            }
        }
        return $corrections;
    }

    /**
     * One mark that was not changed.
     *
     * @param \stdClass $item row of local_examreview_correctionitem
     * @return array
     */
    private function export_refused(\stdClass $item): array {
        $user = $item->userid ? \core_user::get_user((int) $item->userid) : null;
        return [
            'name' => $user ? fullname($user) : get_string('unknownuser'),
            'why' => get_string('refused_' . substr($item->reason, 6), 'local_examreview'),
        ];
    }
}
