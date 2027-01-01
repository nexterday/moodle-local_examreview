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
 * Whether a student can look at the exam now, and if not, why.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * The answer to "can I see my exam?". Each code has a title and a hint what to do next.
 */
final class status {
    /** @var string The exam can be shown. */
    public const OK = 'ok';

    /**
     * Creates an answer.
     *
     * @param string $code ok, or the reason against it; there are the strings "status_<code>" and "status_<code>_next"
     * @param int $time a date that belongs to the reason, 0 for none
     * @param string $detail a text that belongs to the reason
     */
    public function __construct(
        /** @var string ok, or the reason against it */
        public readonly string $code,
        /** @var int a date that belongs to the reason */
        public readonly int $time = 0,
        /** @var string a text that belongs to the reason */
        public readonly string $detail = ''
    ) {
    }

    /**
     * Whether the exam can be shown.
     *
     * @return bool
     */
    public function is_ok(): bool {
        return $this->code === self::OK;
    }

    /**
     * What is the case, in one short sentence.
     *
     * @return string
     */
    public function get_title(): string {
        return get_string('status_' . $this->code, 'local_examreview', $this->get_placeholder());
    }

    /**
     * What to do now.
     *
     * @return string
     */
    public function get_next(): string {
        return get_string('status_' . $this->code . '_next', 'local_examreview', $this->get_placeholder());
    }

    /**
     * Value for the placeholder of the texts.
     *
     * @return string
     */
    private function get_placeholder(): string {
        return $this->time ? util::date($this->time) : $this->detail;
    }
}
