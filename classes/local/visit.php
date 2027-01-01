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
 * Notes that a student has looked at an exam.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Keeps one row for each student and attempt: first and last look, and the time between.
 */
final class visit {
    /** @var int Longest pause in seconds that still counts as looking at the exam. */
    private const PAUSE = 300;

    /**
     * Notes a look at an exam. The first one goes into the record.
     *
     * @param access $access the quiz and its review
     * @param int $attemptid row of quiz_attempts
     * @param int $userid the student
     */
    public static function note(access $access, int $attemptid, int $userid): void {
        global $DB;
        $review = $access->get_review();
        // The entry of the list that fits, never the address of the person.
        $network = \core_text::substr((string) room::get_network($review), 0, 60);
        $codetime = room::get_code_time($review);
        $now = util::now();
        $find = ['attemptid' => $attemptid, 'userid' => $userid];
        $row = $DB->get_record('local_examreview_visit', $find);
        if (!$row) {
            $first = util::locked('visit' . $attemptid, function () use ($DB, $review, $find, $now, $network, $codetime) {
                if ($DB->record_exists('local_examreview_visit', $find)) {
                    return false;
                }
                $DB->insert_record('local_examreview_visit', (object) ($find + [
                    'reviewid' => $review->get_id(), 'timefirst' => $now, 'timelast' => $now, 'seconds' => 0, 'views' => 1,
                    'network' => $network, 'codetime' => $codetime,
                ]));
                return true;
            });
            if ($first) {
                record::add($review, 'viewed', ['relateduserid' => $userid, 'attemptid' => $attemptid]);
                publisher::trigger($access, $review, \local_examreview\event\exam_viewed::class, ['relateduserid' => $userid]);
            }
            return;
        }
        $pause = $now - (int) $row->timelast;
        $DB->update_record('local_examreview_visit', (object) [
            'id' => $row->id, 'timelast' => $now, 'views' => $row->views + 1, 'network' => $network, 'codetime' => $codetime,
            'seconds' => $row->seconds + ($pause <= self::PAUSE ? $pause : 0),
        ]);
    }
}
