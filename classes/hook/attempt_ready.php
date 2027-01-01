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
 * Hook: is anything of an attempt still missing?
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\hook;

/**
 * Asked before an attempt is shown to its student.
 *
 * Another plugin that still expects answers of this attempt, for example from a computer that was offline, adds a
 * reason. Without a listener the attempt is ready.
 */
#[\core\attribute\label('Asks whether answers of a finished quiz attempt are still missing before it is shown in an exam review.')]
#[\core\attribute\tags('quiz', 'local_examreview')]
final class attempt_ready {
    /** @var string[] what is missing, as plain text for the student */
    private array $reasons = [];

    /**
     * Creates the question to the other plugins.
     *
     * @param int $attemptid row of quiz_attempts
     * @param int $quizid the quiz
     */
    public function __construct(
        /** @var int row of quiz_attempts */
        public readonly int $attemptid,
        /** @var int the quiz */
        public readonly int $quizid
    ) {
    }

    /**
     * Says that something is missing.
     *
     * @param string $reason one sentence for the student
     */
    public function add_reason(string $reason): void {
        $this->reasons[] = $reason;
    }

    /**
     * What is missing.
     *
     * @return string[]
     */
    public function get_reasons(): array {
        return $this->reasons;
    }
}
