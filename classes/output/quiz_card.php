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
 * Card on the page of the quiz that leads to the review.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\page;
use local_examreview\local\util;

/**
 * Tells students and staff on the quiz page how the review stands.
 */
final class quiz_card implements \core\output\renderable, \core\output\templatable {
    /**
     * Creates the card.
     *
     * @param access $access the quiz and its review
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access
    ) {
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        global $USER;
        if ($this->access->is_staff()) {
            $head = (new staff_header($this->access, 'card'))->export_for_template($output);
            $url = $head['tabs'][0]['url'] ?? '';
            return [
                'title' => get_string('pluginname', 'local_examreview') . ': ' . $head['state'], 'text' => $head['next']['text'],
                'url' => $url, 'button' => $url ? get_string('card_manage', 'local_examreview') : '',
            ];
        }
        $status = $this->access->get_status((int) $USER->id);
        if (in_array($status->code, ['notpublished', 'notallowed', 'noattempt'])) {
            return [];
        }
        if ($status->is_ok() && !$this->access->get_review()->is_formal()) {
            return [
                'title' => get_string('practice', 'local_examreview'), 'text' => get_string('card_practice', 'local_examreview'),
                'url' => page::url($this->access, 'practice')->out(false),
                'button' => get_string('practice_start', 'local_examreview'), 'primary' => true,
            ];
        }
        return [
            'title' => $status->is_ok() ? get_string('card_open', 'local_examreview') : $status->get_title(),
            'text' => $status->is_ok()
                ? get_string('exam_until', 'local_examreview', util::date($this->access->get_end((int) $USER->id)))
                : $status->get_next(),
            'url' => page::url($this->access, $status->code === 'notbooked' ? 'book' : 'view')->out(false),
            'button' => get_string(match ($status->code) {
                'ok' => 'card_look', 'notbooked' => 'book', 'code' => 'card_code', default => 'card_details',
            }, 'local_examreview'),
            'primary' => in_array($status->code, ['ok', 'notbooked', 'code']),
        ];
    }
}
