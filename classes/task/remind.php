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
 * Reminds students before their time to look at the exam ends.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\task;

use local_examreview\local\access;
use local_examreview\local\notifier;
use local_examreview\local\review;
use local_examreview\local\review_repository;
use local_examreview\local\util;
use local_examreview\local\window;

/**
 * Looks each hour for windows that end within a day.
 */
class remind extends \core\task\scheduled_task {
    /**
     * Name in the list of tasks.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_remind', 'local_examreview');
    }

    /**
     * Queues a message for everybody who has not looked yet.
     *
     * Each run covers the time after the one before, up to a day ahead. So everybody is reminded once, also people with
     * own dates, and nothing has to be stored for each person.
     */
    public function execute() {
        global $DB;
        if (!access::is_enabled()) {
            return;
        }
        $until = util::now() + DAYSECS;
        $rows = $DB->get_records('local_examreview', ['state' => review::PUBLISHED, 'mode' => review::MODE_FORMAL]);
        foreach ($rows as $row) {
            $review = new review($row);
            $from = max(util::now(), $review->get_int('remindersent'));
            $waiting = $DB->get_fieldset_sql(
                'SELECT DISTINCT a.userid
                   FROM {quiz_attempts} a
              LEFT JOIN {local_examreview_visit} v ON v.userid = a.userid AND v.reviewid = ?
                  WHERE a.quiz = ? AND a.preview = 0 AND a.state = ? AND v.id IS NULL',
                [$review->get_id(), $review->get_quizid(), \mod_quiz\quiz_attempt::FINISHED]
            );
            foreach (window::for_users($review, array_map('intval', $waiting)) as $userid => $window) {
                if ($window->timeopen <= util::now() && $window->timeclose > $from && $window->timeclose <= $until) {
                    notifier::queue($review, 'ending', ['userid' => $userid]);
                }
            }
            $this->remind_bookings($review, $from, $until);
            review_repository::set($review, ['remindersent' => $until]);
        }
    }

    /**
     * Queues a message for those whose time in the room is near.
     *
     * @param review $review the review
     * @param int $from end of the time the run before has covered
     * @param int $until end of the time this run covers
     */
    private function remind_bookings(review $review, int $from, int $until): void {
        global $DB;
        if (!$review->is_on('usebooking')) {
            return;
        }
        $people = $DB->get_fieldset_sql(
            'SELECT b.userid
               FROM {local_examreview_booking} b
               JOIN {local_examreview_slot} s ON s.id = b.slotid
              WHERE b.reviewid = ? AND s.timestart > ? AND s.timestart <= ?',
            [$review->get_id(), $from, $until]
        );
        foreach ($people as $userid) {
            notifier::queue($review, 'slotsoon', ['userid' => (int) $userid]);
        }
    }
}
