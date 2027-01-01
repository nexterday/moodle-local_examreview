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
 * Task: releases decisions that were held back.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\task;

use local_examreview\local\access;
use local_examreview\local\case_list;
use local_examreview\local\case_service;
use local_examreview\local\desk_service;

/**
 * Writes the marks and tells the students, in portions.
 */
class release extends \core\task\adhoc_task {
    /** @var int Decisions of one run. */
    private const PORTION = 50;

    /**
     * Runs as the person who has pressed the button, with the rights this person has now.
     */
    public function execute() {
        $cmid = (int) $this->get_custom_data()->cmid;
        if (!access::is_enabled() || !get_coursemodule_from_id('quiz', $cmid)) {
            return;
        }
        $access = access::from_cm($cmid);
        if (!$access->review || !$access->can('decide') || $access->review->is_final()) {
            mtrace('The person who released the decisions has no right to do so any more, or the review is complete.');
            return;
        }
        $ids = array_keys(case_list::get($access, [case_service::DECIDED]));
        foreach (array_slice($ids, 0, self::PORTION) as $id) {
            desk_service::release($access, (int) $id);
        }
        if (count($ids) > self::PORTION) {
            $next = new self();
            $next->set_custom_data($this->get_custom_data());
            $next->set_userid($this->get_userid());
            \core\task\manager::queue_adhoc_task($next);
        }
    }
}
