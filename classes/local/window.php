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
 * The dates that count for one person.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Start, end and deadline for one person, and where they come from.
 */
final class window {
    /**
     * Creates the dates.
     *
     * @param int $timeopen first moment to look at the exam
     * @param int $timeclose last moment to look at it
     * @param int $timeobject last moment for an objection
     * @param int $maxminutes longest time to look at it, 0 for no limit
     * @param string $source general, group or user
     */
    public function __construct(
        /** @var int first moment to look at the exam */
        public readonly int $timeopen,
        /** @var int last moment to look at it */
        public readonly int $timeclose,
        /** @var int last moment for an objection */
        public readonly int $timeobject,
        /** @var int longest time to look at it, 0 for no limit */
        public readonly int $maxminutes,
        /** @var string general, group or user */
        public readonly string $source
    ) {
    }

    /**
     * The dates of a person. Own dates win over those of a group, and these over the general ones.
     *
     * @param review $review the review
     * @param int $userid the person
     * @return self
     */
    public static function for_user(review $review, int $userid): self {
        global $DB;
        $find = ['reviewid' => $review->get_id(), 'userid' => $userid];
        $own = $DB->get_records('local_examreview_window', $find, 'id DESC', '*', 0, 1);
        if ($own) {
            return self::from_row(reset($own), $review, 'user');
        }
        $groups = $DB->get_records_sql(
            'SELECT w.*
               FROM {local_examreview_window} w
               JOIN {groups_members} m ON m.groupid = w.groupid
              WHERE w.reviewid = ? AND m.userid = ?',
            [$review->get_id(), $userid]
        );
        return self::most_generous($groups, $review) ?? self::general($review);
    }

    /**
     * The dates of many people with one query for each kind.
     *
     * @param review $review the review
     * @param int[] $userids the people
     * @return self[] by person
     */
    public static function for_users(review $review, array $userids): array {
        global $DB;
        $result = array_fill_keys($userids, self::general($review));
        $rows = $DB->get_records('local_examreview_window', ['reviewid' => $review->get_id()], 'id');
        $bygroup = [];
        foreach ($rows as $row) {
            if ($row->groupid) {
                $bygroup[$row->groupid][] = $row;
            }
        }
        if ($bygroup) {
            [$in, $params] = $DB->get_in_or_equal(array_keys($bygroup));
            $ofuser = [];
            $members = $DB->get_recordset_select('groups_members', "groupid $in", $params, '', 'id, groupid, userid');
            foreach ($members as $member) {
                if (isset($result[$member->userid])) {
                    $ofuser[$member->userid] = array_merge($ofuser[$member->userid] ?? [], $bygroup[$member->groupid]);
                }
            }
            $members->close();
            foreach ($ofuser as $userid => $windows) {
                $result[$userid] = self::most_generous($windows, $review);
            }
        }
        foreach ($rows as $row) {
            if ($row->userid && isset($result[$row->userid])) {
                $result[$row->userid] = self::from_row($row, $review, 'user');
            }
        }
        return $result;
    }

    /**
     * The dates that count for everybody without own ones.
     *
     * @param review $review the review
     * @return self
     */
    public static function general(review $review): self {
        return new self(
            $review->get_int('timeopen'),
            $review->get_int('timeclose'),
            $review->get_object_deadline(),
            $review->get_int('maxminutes'),
            'general'
        );
    }

    /**
     * Dates from a row of the table.
     *
     * @param \stdClass $row row of local_examreview_window
     * @param review $review the review
     * @param string $source group or user
     * @return self
     */
    private static function from_row(\stdClass $row, review $review, string $source): self {
        return new self(
            (int) $row->timeopen,
            (int) $row->timeclose,
            (int) $row->timeobject ?: (int) $row->timeclose,
            (int) $row->maxminutes ?: $review->get_int('maxminutes'),
            $source
        );
    }

    /**
     * Somebody in several groups gets the earliest start and the latest end.
     *
     * @param \stdClass[] $rows rows of local_examreview_window
     * @param review $review the review
     * @return self|null null without rows
     */
    private static function most_generous(array $rows, review $review): ?self {
        if (!$rows) {
            return null;
        }
        $windows = array_map(fn($row) => self::from_row($row, $review, 'group'), array_values($rows));
        $minutes = array_column($windows, 'maxminutes');
        return new self(
            min(array_column($windows, 'timeopen')),
            max(array_column($windows, 'timeclose')),
            max(array_column($windows, 'timeobject')),
            in_array(0, $minutes) ? 0 : max($minutes),
            'group'
        );
    }
}
