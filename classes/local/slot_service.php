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
 * Times in the room, and who comes when.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Creates times with a number of places, and books them.
 */
final class slot_service {
    /** @var int How often one person can book or give back in ten minutes. */
    private const BOOKED = 30;

    /** @var int Most times that can be created at once. */
    public const MAX_SERIES = 50;

    /**
     * All times of a review with the number of places taken.
     *
     * @param review $review the review
     * @return \stdClass[] rows of local_examreview_slot with "booked"
     */
    public static function get_slots(review $review): array {
        global $DB;
        return $DB->get_records_sql(
            'SELECT s.id, s.timestart, s.timeend, s.places, s.room, COUNT(b.id) AS booked
               FROM {local_examreview_slot} s
          LEFT JOIN {local_examreview_booking} b ON b.slotid = s.id
              WHERE s.reviewid = ?
           GROUP BY s.id, s.timestart, s.timeend, s.places, s.room
           ORDER BY s.timestart, s.room, s.id',
            [$review->get_id()]
        );
    }

    /**
     * The time a student has booked.
     *
     * @param review $review the review
     * @param int $userid the student
     * @return \stdClass|null row of local_examreview_slot
     */
    public static function get_own(review $review, int $userid): ?\stdClass {
        global $DB;
        return $DB->get_record_sql(
            'SELECT s.*
               FROM {local_examreview_slot} s
               JOIN {local_examreview_booking} b ON b.slotid = s.id
              WHERE b.reviewid = ? AND b.userid = ?',
            [$review->get_id(), $userid]
        ) ?: null;
    }

    /**
     * Creates one or several times in a row, or changes one.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $data slotid (0 for new ones), timestart, minutes, places, room, count
     */
    public static function save(access $access, \stdClass $data): void {
        global $DB;
        $access->require('manage');
        $review = self::require_open($access);
        $now = util::now();
        $row = [
            'reviewid' => $review->get_id(), 'places' => max(1, min(10000, (int) $data->places)),
            'room' => \core_text::substr(util::clean_text((string) $data->room, false), 0, 255), 'timemodified' => $now,
        ];
        $length = max(1, min(DAYMINS, (int) $data->minutes)) * MINSECS;
        if (!empty($data->slotid)) {
            self::change($access, (int) $data->slotid, $row + [
                'timestart' => (int) $data->timestart, 'timeend' => (int) $data->timestart + $length,
            ]);
            return;
        }
        $rows = [];
        for ($i = 0; $i < max(1, min(self::MAX_SERIES, (int) $data->count)); $i++) {
            $start = (int) $data->timestart + $i * $length;
            $rows[] = (object) ($row + ['timestart' => $start, 'timeend' => $start + $length, 'timecreated' => $now]);
        }
        $DB->insert_records('local_examreview_slot', $rows);
        record::add($review, 'slotsadded', ['detail' => gmdate('Y-m-d\TH:i\Z', (int) $data->timestart) . ' x' . count($rows)]);
    }

    /**
     * Changes a time and tells those who have booked it.
     *
     * @param access $access the quiz and its review
     * @param int $slotid the time
     * @param array $row new values
     */
    private static function change(access $access, int $slotid, array $row): void {
        $review = $access->get_review();
        $moved = util::locked('slots' . $review->get_id(), function () use ($review, $slotid, $row) {
            global $DB;
            $old = self::get_slots($review)[$slotid] ?? throw new \moodle_exception('error_slot', 'local_examreview');
            if ($row['places'] < (int) $old->booked) {
                throw new \moodle_exception('error_slotplaces', 'local_examreview', '', (int) $old->booked);
            }
            $DB->update_record('local_examreview_slot', (object) (['id' => $slotid] + $row));
            return [(int) $old->timestart, (int) $old->timeend, (string) $old->room]
                !== [$row['timestart'], $row['timeend'], $row['room']];
        });
        record::add($review, 'slotchanged', ['detail' => gmdate('Y-m-d\TH:i\Z', $row['timestart'])]);
        if ($moved) {
            foreach (self::get_booked($slotid) as $userid) {
                notifier::queue($review, 'slotchanged', ['userid' => $userid]);
            }
        }
    }

    /**
     * Deletes a time. Those who have booked it are asked to choose another one.
     *
     * @param access $access the quiz and its review
     * @param int $slotid the time
     */
    public static function delete(access $access, int $slotid): void {
        $access->require('manage');
        $review = self::require_open($access);
        $people = util::locked('slots' . $review->get_id(), function () use ($review, $slotid) {
            global $DB;
            $slot = $DB->get_record('local_examreview_slot', ['id' => $slotid, 'reviewid' => $review->get_id()]);
            if (!$slot) {
                throw new \moodle_exception('error_slot', 'local_examreview');
            }
            $people = (int) $slot->timeend > util::now() ? self::get_booked($slotid) : [];
            util::transaction(function () use ($DB, $slotid) {
                $DB->delete_records('local_examreview_booking', ['slotid' => $slotid]);
                $DB->delete_records('local_examreview_slot', ['id' => $slotid]);
            });
            return $people;
        });
        record::add($review, 'slotdeleted');
        foreach ($people as $userid) {
            notifier::queue($review, 'slotdeleted', ['userid' => $userid]);
        }
    }

    /**
     * People who have booked a time.
     *
     * @param int $slotid the time
     * @return int[]
     */
    private static function get_booked(int $slotid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset('local_examreview_booking', 'userid', ['slotid' => $slotid]));
    }

    /**
     * Whether a student can choose a time, or another one.
     *
     * @param access $access the quiz and its review
     * @param int $userid the student
     * @return bool
     */
    public static function can_book(access $access, int $userid): bool {
        global $DB;
        $code = $access->get_status($userid)->code;
        // Somebody who has missed the time can choose again, somebody who has used it cannot.
        $used = $DB->record_exists('local_examreview_visit', [
            'reviewid' => $access->get_review()->get_id(), 'userid' => $userid,
        ]);
        return !$used && in_array($code, ['notbooked', 'slotearly', 'slotlate']);
    }

    /**
     * Books a time for the present student. A time booked before is given back.
     *
     * @param access $access the quiz and its review
     * @param int $slotid the time
     */
    public static function book(access $access, int $slotid): void {
        global $USER;
        $userid = (int) $USER->id;
        $review = self::require_open($access);
        util::limit('book', self::BOOKED);
        util::locked('slots' . $review->get_id(), function () use ($access, $review, $slotid, $userid) {
            global $DB;
            if (!self::can_book($access, $userid)) {
                throw new \moodle_exception('error_nobooking', 'local_examreview');
            }
            $slot = self::get_slots($review)[$slotid] ?? throw new \moodle_exception('error_slot', 'local_examreview');
            $find = ['reviewid' => $review->get_id(), 'userid' => $userid];
            $own = $DB->get_record('local_examreview_booking', $find);
            if ($own && (int) $own->slotid === $slotid) {
                return;
            }
            if ((int) $slot->timeend <= util::now() || (int) $slot->booked >= (int) $slot->places) {
                throw new \moodle_exception('error_slotfull', 'local_examreview');
            }
            util::transaction(function () use ($DB, $find, $slotid) {
                $DB->delete_records('local_examreview_booking', $find);
                $DB->insert_record('local_examreview_booking', (object) ($find + [
                    'slotid' => $slotid, 'timecreated' => util::now(),
                ]));
            });
        });
        record::add($review, 'booked', ['relateduserid' => $userid]);
        notifier::queue($review, 'booked', ['userid' => $userid]);
    }

    /**
     * Gives back the time of the present student.
     *
     * @param access $access the quiz and its review
     */
    public static function cancel(access $access): void {
        global $DB, $USER;
        $review = self::require_open($access);
        if (!self::can_book($access, (int) $USER->id)) {
            throw new \moodle_exception('error_nobooking', 'local_examreview');
        }
        util::limit('book', self::BOOKED);
        $DB->delete_records('local_examreview_booking', ['reviewid' => $review->get_id(), 'userid' => $USER->id]);
        record::add($review, 'bookingcancelled', ['relateduserid' => (int) $USER->id]);
    }

    /**
     * Who comes, and who has come. Only people the present person may see.
     *
     * @param access $access the quiz and its review
     * @return \stdClass[] rows with name, slotid, timefirst, timelast
     */
    public static function get_people(access $access): array {
        global $DB;
        [$people, $params] = $access->get_people_sql('u.id');
        $names = \core_user\fields::for_name()->with_identity($access->context())->get_sql('u', false, '', '', false);
        $id = $access->get_review()->get_id();
        $rows = $DB->get_records_sql(
            "SELECT u.id, $names->selects, b.slotid, v.timefirst, v.timelast
               FROM {user} u
               $names->joins
          LEFT JOIN {local_examreview_booking} b ON b.userid = u.id AND b.reviewid = :review1
          LEFT JOIN (SELECT userid, MIN(timefirst) AS timefirst, MAX(timelast) AS timelast
                       FROM {local_examreview_visit}
                      WHERE reviewid = :review2
                   GROUP BY userid) v ON v.userid = u.id
              WHERE (b.id IS NOT NULL OR v.timefirst IS NOT NULL) AND u.deleted = 0 AND $people
           ORDER BY u.lastname, u.firstname, u.id",
            $names->params + $params + ['review1' => $id, 'review2' => $id]
        );
        $identity = \core_user\fields::get_identity_fields($access->context());
        foreach ($rows as $row) {
            $row->name = fullname($row);
            $row->identity = implode(', ', array_filter(array_map(fn($field) => (string) ($row->$field ?? ''), $identity)));
        }
        return $rows;
    }

    /**
     * The review, unless it is sealed.
     *
     * @param access $access the quiz and its review
     * @return review
     */
    private static function require_open(access $access): review {
        $review = $access->get_review();
        if ($review->is_final()) {
            throw new \moodle_exception('error_final', 'local_examreview');
        }
        return $review;
    }
}
