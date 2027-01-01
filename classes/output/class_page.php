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
 * The class in a learning review: what to repeat, and what students ask.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\class_service;
use local_examreview\local\util;

/**
 * Counts without names, and one answer for everybody who has asked.
 */
final class class_page implements \core\output\renderable, \core\output\templatable {
    /** @var int Share of wrong answers from which a question is worth a repetition. */
    private const REPEAT = 50;

    /**
     * Creates the page.
     *
     * @param access $access the quiz and its review
     * @param int $entryid question whose answer could not be saved
     * @param string $typed this answer
     * @param string $error why it could not be saved
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var int question whose answer could not be saved */
        private readonly int $entryid = 0,
        /** @var string this answer */
        private readonly string $typed = '',
        /** @var string why it could not be saved */
        private readonly string $error = ''
    ) {
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $view = class_service::get_view($this->access);
        $asked = class_service::get_asked($this->access);
        $first = reset($view->questions);
        $numbers = $first ? desk_page::get_numbers($this->access, [(object) ['attemptid' => $first->attemptid]]) : [];
        $rows = [];
        foreach ($view->questions as $entryid => $question) {
            $rows[] = $this->export_question($question, $asked[$entryid] ?? [], $numbers, $view->enough);
        }
        return [
            'cmid' => (int) $this->access->cm->id, 'sesskey' => sesskey(), 'error' => $this->error,
            'people' => $view->people,
            'hint' => $view->enough && $view->complete ? '' : get_string('class_few', 'local_examreview', $view),
            'rows' => $rows, 'canrepeat' => (bool) array_filter(array_column($rows, 'repeat')),
        ];
    }

    /**
     * One question.
     *
     * @param \stdClass $question figures
     * @param \stdClass[] $asked what students have asked about it
     * @param string[] $numbers numbers of the questions by slot
     * @param bool $enough whether the notes can be shown
     * @return array
     */
    private function export_question(\stdClass $question, array $asked, array $numbers, bool $enough): array {
        $cases = array_map(fn($slot) => (object) ['slot' => $slot, 'questionname' => $question->name], $question->slots);
        arsort($question->causes);
        $share = round(100 * $question->missed / $question->answers);
        $waiting = array_filter($asked, fn($row) => !$row->timeanswered);
        $done = array_filter($asked, fn($row) => $row->timeanswered);
        return [
            'entryid' => $question->entryid,
            'title' => desk_page::get_title($this->access, $cases, $numbers),
            'share' => $share, 'repeat' => $share >= self::REPEAT,
            'missed' => get_string('class_missed', 'local_examreview', $question),
            'solved' => $enough && $question->tried ? get_string('class_solved', 'local_examreview', $question) : '',
            'causes' => implode(', ', array_map(
                fn($cause, $count) => get_string('cause_' . $cause, 'local_examreview') . ": $count",
                array_keys($question->causes),
                $question->causes
            )),
            'waiting' => $waiting ? [
                'count' => count($waiting),
                'rows' => array_values(array_map(fn($row) => ['text' => util::text_html($row->text)], $waiting)),
                'typed' => $this->entryid === $question->entryid ? $this->typed : '',
                'canwrite' => $this->access->can('answer'), 'max' => util::MAX_TEXT,
            ] : null,
            'done' => $done ? ['count' => count($done), 'rows' => array_values(array_map(fn($row) => [
                'text' => util::text_html($row->text), 'answer' => util::text_html($row->answer),
            ], $done)), ] : null,
        ];
    }
}
