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
 * The record of a review: who did what, and when.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Writes and checks the record.
 *
 * Each row carries a hash over its content and over the hash of the row before. A row that is changed or removed later
 * breaks the chain. This does not prove anything against somebody who can write to the database and calculates all
 * hashes again, and the exported file says so.
 */
final class record {
    /**
     * Adds a row. Call it after the commit of the change it describes.
     *
     * @param review $review the review
     * @param string $action short name of the action, there is a string "log_<action>" for each
     * @param array $data relateduserid, caseid, attemptid, slot, detail; never a text somebody has written
     */
    public static function add(review $review, string $action, array $data = []): void {
        util::locked('log' . $review->get_id(), function () use ($review, $action, $data) {
            global $DB, $USER;
            // Two rows with the same row before them would look like a manipulation. The lock keeps writers in a queue.
            $last = $DB->get_records('local_examreview_log', ['reviewid' => $review->get_id()], 'id DESC', 'id, hash', 0, 1);
            $row = (object) [
                'reviewid' => $review->get_id(),
                'action' => $action,
                'userid' => (int) $USER->id,
                'relateduserid' => $data['relateduserid'] ?? null,
                'caseid' => $data['caseid'] ?? null,
                'attemptid' => $data['attemptid'] ?? null,
                'slot' => $data['slot'] ?? null,
                'detail' => isset($data['detail']) ? \core_text::substr((string) $data['detail'], 0, 255) : null,
                'timecreated' => util::now(),
                'previoushash' => $last ? reset($last)->hash : null,
            ];
            $row->hash = self::hash($row);
            $DB->insert_record('local_examreview_log', $row);
        });
    }

    /**
     * Writes the steps of another site. They get a new chain, because the numbers in them are new.
     *
     * @param review $review the review
     * @param \stdClass[] $rows steps in their order, without reviewid and hashes
     */
    public static function import(review $review, array $rows): void {
        util::locked('log' . $review->get_id(), function () use ($review, $rows) {
            global $DB;
            $previous = null;
            foreach ($rows as $row) {
                $row->reviewid = $review->get_id();
                $row->previoushash = $previous;
                $row->hash = $previous = self::hash($row);
            }
            $DB->insert_records('local_examreview_log', $rows);
        });
    }

    /**
     * Hash of one row.
     *
     * @param \stdClass $row the row
     * @return string
     */
    private static function hash(\stdClass $row): string {
        $parts = [];
        $columns = [
            'reviewid', 'action', 'userid', 'relateduserid', 'caseid', 'attemptid', 'slot', 'detail', 'timecreated',
            'previoushash',
        ];
        foreach ($columns as $column) {
            $parts[] = $row->$column === null ? null : (string) $row->$column;
        }
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Checks the chain of a review.
     *
     * Rows of a person whose data was erased keep their hash but can no longer be calculated again. They are counted.
     *
     * @param int $reviewid the review
     * @return \stdClass with ok, rows, erased, broken (id of the first bad row) and hash of the last row
     */
    public static function verify(int $reviewid): \stdClass {
        global $DB;
        $result = (object) ['ok' => true, 'rows' => 0, 'erased' => 0, 'broken' => 0, 'hash' => ''];
        $previous = null;
        $rows = $DB->get_recordset('local_examreview_log', ['reviewid' => $reviewid], 'id');
        foreach ($rows as $row) {
            $result->rows++;
            $erased = (string) $row->userid === '0' || (string) $row->relateduserid === '0';
            $result->erased += $erased ? 1 : 0;
            // The hash of an erased person no longer fits its row. The link to the row before is still checked.
            $good = $row->previoushash === $previous && ($erased || $row->hash === self::hash($row));
            if (!$good && $result->ok) {
                $result->ok = false;
                $result->broken = (int) $row->id;
            }
            $previous = $row->hash;
        }
        $rows->close();
        $result->hash = (string) $previous;
        return $result;
    }
}
