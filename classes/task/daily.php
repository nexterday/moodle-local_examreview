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
use local_examreview\local\case_list;
use local_examreview\local\case_service;
use local_examreview\local\notifier;
use local_examreview\local\readiness;
use local_examreview\local\retention;
use local_examreview\local\review;
use local_examreview\local\review_repository;
use local_examreview\local\util;

/**
 * Daily work: quizzes that were opened again, messages to staff, and data whose time is over.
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
        $this->tell_staff();
        retention::run();
    }

    /**
     * One message a day about new objections, and one about those that have waited too long.
     */
    private function tell_staff(): void {
        global $DB;
        $now = util::now();
        $last = (int) get_config('local_examreview', 'digestuntil') ?: $now - DAYSECS;
        $days = (int) get_config('local_examreview', 'overduedays');
        set_config('digestuntil', $now, 'local_examreview');
        foreach ($DB->get_records('local_examreview', ['state' => review::PUBLISHED, 'mode' => review::MODE_FORMAL]) as $row) {
            $find = ['reviewid' => $row->id, 'state' => case_service::SUBMITTED, 'last' => $last];
            $where = 'reviewid = :reviewid AND state = :state AND timesubmitted > :last';
            $kinds = $DB->record_exists_select('local_examreview_case', $where, $find) ? ['newcases' => $last] : [];
            if ($days) {
                [$in, $params] = $DB->get_in_or_equal(case_list::OPEN);
                $where = "state $in AND reviewid = ? AND overduesent = 0 AND timesubmitted < ?";
                $params = array_merge($params, [$row->id, $now - $days * DAYSECS]);
                if ($DB->record_exists_select('local_examreview_case', $where, $params)) {
                    $DB->set_field_select('local_examreview_case', 'overduesent', $now, $where, $params);
                    $kinds['overdue'] = 0;
                }
            }
            $this->queue_staff(new review($row), $kinds);
        }
        foreach ($DB->get_records('local_examreview', ['state' => review::PUBLISHED, 'mode' => review::MODE_LEARNING]) as $row) {
            $where = 'reviewid = ? AND timeanswered = 0 AND timecreated > ?';
            if ($DB->record_exists_select('local_examreview_question', $where, [$row->id, $last])) {
                $this->queue_staff(new review($row), ['questions' => $last]);
            }
        }
    }

    /**
     * Queues messages for everybody who sees objections.
     *
     * @param review $review the review
     * @param int[] $kinds kind of message => time from which objections count
     */
    private function queue_staff(review $review, array $kinds): void {
        if (!$kinds) {
            return;
        }
        $context = access::from_review($review)->context();
        foreach (array_keys(get_enrolled_users($context, 'local/examreview:viewcases', 0, 'u.id', null, 0, 0, true)) as $userid) {
            foreach ($kinds as $kind => $after) {
                notifier::queue($review, $kind, ['userid' => (int) $userid, 'after' => $after]);
            }
        }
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
