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
 * Task: writes a correction for everybody.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\task;

use local_examreview\local\access;
use local_examreview\local\correction_service;

/**
 * Changes the marks of one portion and queues the next.
 */
class correct extends \core\task\adhoc_task {
    /**
     * Name in the list of tasks.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_correct', 'local_examreview');
    }

    /**
     * Runs as the person who has started the correction, with the rights this person has now.
     */
    public function execute() {
        $data = $this->get_custom_data();
        if (!access::is_enabled() || !get_coursemodule_from_id('quiz', $data->cmid)) {
            return;
        }
        $access = access::from_cm((int) $data->cmid);
        if (!$access->review || $access->review->is_final() || !correction_service::can($access)) {
            mtrace('The person who started the correction has no right to do so any more, or the review is complete.');
            return;
        }
        correction_service::run($access, (int) $data->correctionid);
    }
}
