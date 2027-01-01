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
 * One line of the check before publishing.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Result of one check, with the way to the place where it can be solved.
 */
final class check {
    /** @var string The review cannot be published. */
    public const BLOCK = 'block';

    /** @var string Worth a look, but no obstacle. */
    public const WARN = 'warn';

    /** @var string Nothing to do. */
    public const OK = 'ok';

    /**
     * Creates a result.
     *
     * @param string $level one of the constants
     * @param string $name short name; there are the strings "check_<name>_<level>"
     * @param mixed $a placeholder of the text
     * @param \moodle_url|null $link where to solve it
     * @param string|null $action name of an action of the setup page that solves it with one click
     */
    public function __construct(
        /** @var string one of the constants */
        public readonly string $level,
        /** @var string short name */
        public readonly string $name,
        /** @var mixed placeholder of the text */
        public readonly mixed $a = null,
        /** @var \moodle_url|null where to solve it */
        public readonly ?\moodle_url $link = null,
        /** @var string|null action of the setup page that solves it */
        public readonly ?string $action = null
    ) {
    }

    /**
     * The result as a sentence.
     *
     * @return string
     */
    public function get_text(): string {
        return get_string('check_' . $this->name . '_' . $this->level, 'local_examreview', $this->a);
    }
}
