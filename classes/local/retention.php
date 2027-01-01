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
 * Deletes data whose time is over.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Keeps the promise of the two settings for how long data is kept.
 */
final class retention {
    /** @var int Time between the message to staff and the deletion. */
    public const NOTICE = 14 * DAYSECS;

    /** @var int Attempts of learning reviews that are cleaned in one run. */
    private const PORTION = 500;

    /**
     * Runs both parts.
     */
    public static function run(): void {
        self::clean_formal();
        self::clean_learning();
    }

    /**
     * Time before which something is too old.
     *
     * @param string $setting name of the setting with the months
     * @return int 0 when nothing is ever too old
     */
    private static function get_limit(string $setting): int {
        $months = (int) get_config('local_examreview', $setting);
        return $months ? (new \DateTimeImmutable('@' . util::now()))->modify("-$months months")->getTimestamp() : 0;
    }

    /**
     * End of a formal review, with own dates of single people.
     *
     * @param review $review the review
     * @return int
     */
    private static function get_end(review $review): int {
        global $DB;
        $own = $DB->get_record_sql(
            'SELECT MAX(timeclose) AS timeclose, MAX(timeobject) AS timeobject FROM {local_examreview_window} WHERE reviewid = ?',
            [$review->get_id()]
        );
        return max($review->get_int('timeclose'), $review->get_object_deadline(), (int) $own->timeclose, (int) $own->timeobject);
    }

    /**
     * Tells staff first, and deletes only after the announced day. So a cron that was off, or a shorter time in the
     * settings, never deletes anything without a message.
     */
    private static function clean_formal(): void {
        global $DB;
        $limit = self::get_limit('retentionformal');
        $now = util::now();
        $rows = $DB->get_records_select(
            'local_examreview',
            'mode = ? AND state <> ? AND timeclose > 0 AND (timedelete > 0 OR timeclose < ?)',
            [review::MODE_FORMAL, review::DRAFT, $limit]
        );
        foreach ($rows as $row) {
            $review = new review($row);
            $due = $limit && self::get_end($review) < $limit;
            if (!$due) {
                // The dates or the settings were changed after the message.
                if ($review->get_int('timedelete')) {
                    review_repository::set($review, ['timedelete' => 0]);
                }
            } else if (!$review->get_int('timedelete')) {
                review_repository::set($review, ['timedelete' => $now + self::NOTICE]);
                $context = access::from_review($review)->context();
                $people = get_enrolled_users($context, 'local/examreview:manage', 0, 'u.id', null, 0, 0, true);
                foreach (array_keys($people) as $userid) {
                    notifier::queue($review, 'retention', ['userid' => (int) $userid]);
                }
            } else if ($review->get_int('timedelete') <= $now) {
                life::delete_review($review->get_id());
            }
        }
    }

    /**
     * Notes, second tries and questions of a student disappear together, some time after the last change.
     */
    private static function clean_learning(): void {
        global $DB;
        $limit = self::get_limit('retentionlearning');
        if (!$limit) {
            return;
        }
        $old = $DB->get_records_sql(
            "SELECT t.attemptid, MAX(t.changed) AS changed
               FROM (SELECT attemptid, timemodified AS changed FROM {local_examreview_practice}
                      UNION ALL
                     SELECT attemptid, CASE WHEN timeanswered > timecreated THEN timeanswered ELSE timecreated END AS changed
                       FROM {local_examreview_question}) t
           GROUP BY t.attemptid
             HAVING MAX(t.changed) < ?",
            [$limit],
            0,
            self::PORTION
        );
        foreach (array_keys($old) as $attemptid) {
            life::delete_usages('attemptid = ?', [$attemptid]);
            $DB->delete_records('local_examreview_practice', ['attemptid' => $attemptid]);
            $DB->delete_records('local_examreview_question', ['attemptid' => $attemptid]);
        }
    }
}
