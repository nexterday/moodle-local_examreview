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
 * Daily check of published reviews.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\task;

use local_examreview\local\access;
use local_examreview\local\notifier;
use local_examreview\local\readiness;
use local_examreview\local\review;
use local_examreview\local\review_repository;
use local_examreview\local\util;

/**
 * Finds quizzes that were opened again after their review was published.
 */
class daily extends \core\task\scheduled_task {
    /**
     * Name in the list of tasks.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_daily', 'local_examreview');
    }

    /**
     * Runs the checks.
     */
    public function execute() {
        if (!access::is_enabled()) {
            return;
        }
        $this->check_doors();
    }

    /**
     * Tells the person who has published a review when the quiz shows the exams itself.
     */
    private function check_doors(): void {
        global $DB;
        $rows = $DB->get_records_select(
            'local_examreview',
            'state = ? AND mode = ? AND timeclose > ? AND dooralert = 0',
            [review::PUBLISHED, review::MODE_FORMAL, util::now()]
        );
        foreach ($rows as $row) {
            $quiz = $DB->get_record('quiz', ['id' => $row->quizid]);
            if ($quiz && $row->publishedby && readiness::is_door_open($quiz)) {
                $review = review_repository::set(new review($row), ['dooralert' => util::now()]);
                notifier::queue($review, 'door', ['userid' => (int) $row->publishedby]);
            }
        }
    }
}
