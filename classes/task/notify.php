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
 * Sends messages of a review.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\task;

/**
 * Sends one portion of messages and queues the next.
 */
class notify extends \core\task\adhoc_task {
    /**
     * Name in the list of tasks.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_notify', 'local_examreview');
    }

    /**
     * Sends the messages.
     */
    public function execute() {
        \local_examreview\local\notifier::run($this->get_custom_data());
    }
}
