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
 * What happens to stored data when something around it goes away.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Deletes data of reviews.
 */
final class life {
    /** @var string[] Tables that belong to a case. */
    private const CASE_TABLES = ['entry', 'decision'];

    /** @var string[] Tables that belong to a review, children first. */
    private const REVIEW_TABLES = [
        'case', 'correction', 'booking', 'slot', 'window', 'visit', 'reply', 'practice', 'question', 'log',
    ];

    /** @var string[] Tables that hold nothing but what people have done. */
    private const PERSON_TABLES = ['correction', 'booking', 'visit', 'practice', 'question', 'log'];

    /**
     * Deletes a review with everything that belongs to it.
     *
     * @param int $reviewid the review
     */
    public static function delete_review(int $reviewid): void {
        global $DB;
        self::delete_usages('reviewid = ?', [$reviewid]);
        util::transaction(function () use ($DB, $reviewid) {
            self::delete_cases('reviewid = ?', [$reviewid]);
            $DB->delete_records_select(
                'local_examreview_correctionitem',
                'correctionid IN (SELECT id FROM {local_examreview_correction} WHERE reviewid = ?)',
                [$reviewid]
            );
            foreach (self::REVIEW_TABLES as $table) {
                $DB->delete_records('local_examreview_' . $table, ['reviewid' => $reviewid]);
            }
            $DB->delete_records('local_examreview', ['id' => $reviewid]);
        });
    }

    /**
     * Takes a review back to a draft without any data of a person. The settings stay, the dates move along.
     *
     * @param review $review the review
     * @param int $shift seconds the dates of the course have moved
     */
    public static function reset_review(review $review, int $shift = 0): void {
        global $DB;
        $id = $review->get_id();
        self::delete_usages('reviewid = ?', [$id]);
        util::transaction(function () use ($DB, $id, $review, $shift) {
            self::delete_cases('reviewid = ?', [$id]);
            $DB->delete_records_select(
                'local_examreview_correctionitem',
                'correctionid IN (SELECT id FROM {local_examreview_correction} WHERE reviewid = ?)',
                [$id]
            );
            foreach (self::PERSON_TABLES as $table) {
                $DB->delete_records('local_examreview_' . $table, ['reviewid' => $id]);
            }
            $DB->delete_records_select('local_examreview_window', 'reviewid = ? AND userid IS NOT NULL', [$id]);
            $values = [
                'state' => review::DRAFT, 'timepublished' => 0, 'timefinal' => 0, 'finalby' => null, 'publishedby' => null,
                'remindersent' => 0, 'timedelete' => 0, 'dooralert' => 0,
            ];
            foreach (['timeopen', 'timeclose', 'timeobject'] as $name) {
                $values[$name] = $review->get_int($name) ? $review->get_int($name) + $shift : 0;
            }
            review_repository::set($review, $values);
        });
        record::add($review, 'reset');
    }

    /**
     * Deletes cases with their texts and decisions.
     *
     * @param string $where condition on the table local_examreview_case
     * @param array $params its values
     */
    public static function delete_cases(string $where, array $params): void {
        global $DB;
        foreach (self::CASE_TABLES as $table) {
            $DB->delete_records_select(
                'local_examreview_' . $table,
                "caseid IN (SELECT id FROM {local_examreview_case} WHERE $where)",
                $params
            );
        }
        $DB->delete_records_select('local_examreview_case', $where, $params);
    }

    /**
     * Deletes what belongs to an attempt that no longer exists. The steps in the record stay.
     *
     * @param review $review the review
     * @param int $attemptid number of the attempt
     */
    public static function delete_attempt(review $review, int $attemptid): void {
        global $DB;
        $find = ['reviewid' => $review->get_id(), 'attemptid' => $attemptid];
        $where = 'reviewid = ? AND attemptid = ?';
        $tables = ['case', 'visit', 'practice', 'question'];
        if (!array_filter($tables, fn($table) => $DB->record_exists('local_examreview_' . $table, $find))) {
            return;
        }
        $cases = $DB->count_records('local_examreview_case', $find);
        self::delete_usages($where, array_values($find));
        util::transaction(function () use ($DB, $where, $find) {
            self::delete_cases($where, array_values($find));
            foreach (['visit', 'practice', 'question'] as $table) {
                $DB->delete_records('local_examreview_' . $table, $find);
            }
        });
        record::add($review, 'attemptdeleted', ['attemptid' => $attemptid, 'detail' => $cases ? "cases: $cases" : null]);
    }

    /**
     * Deletes the question usages of practice tries. They live outside of the tables of the plugin.
     *
     * @param string $where condition on the table local_examreview_practice
     * @param array $params its values
     */
    public static function delete_usages(string $where, array $params): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/questionlib.php');
        $ids = $DB->get_fieldset_select('local_examreview_practice', 'qubaid', "qubaid IS NOT NULL AND $where", $params);
        foreach ($ids as $id) {
            \question_engine::delete_questions_usage_by_activity((int) $id);
        }
    }
}
