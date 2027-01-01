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
 * Test data of the plugin for Behat.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Creates reviews by the name of the quiz.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_examreview_generator extends behat_generator_base {
    #[\Override]
    protected function get_creatable_entities(): array {
        return [
            'reviews' => [
                'singular' => 'review',
                'datagenerator' => 'review',
                'required' => ['quiz'],
                'switchids' => ['quiz' => 'quizid'],
            ],
            'objections' => [
                'singular' => 'objection',
                'datagenerator' => 'objection',
                'required' => ['quiz', 'user'],
                'switchids' => ['quiz' => 'quizid', 'user' => 'userid'],
            ],
        ];
    }

    /**
     * The quiz with a name.
     *
     * @param string $name name of the quiz
     * @return int
     */
    protected function get_quiz_id(string $name): int {
        global $DB;
        return (int) $DB->get_field('quiz', 'id', ['name' => $name], MUST_EXIST);
    }
}
