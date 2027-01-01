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

    /**
     * Deletes a review with everything that belongs to it.
     *
     * @param int $reviewid the review
     */
    public static function delete_review(int $reviewid): void {
        global $DB;
        self::delete_usages('reviewid = ?', [$reviewid]);
        util::transaction(function () use ($DB, $reviewid) {
            foreach (self::CASE_TABLES as $table) {
                $DB->delete_records_select(
                    'local_examreview_' . $table,
                    'caseid IN (SELECT id FROM {local_examreview_case} WHERE reviewid = ?)',
                    [$reviewid]
                );
            }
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
