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
 * Objections as staff see them.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Finds cases for the desk. Drafts and objections that were taken back never appear, and people of other groups neither.
 */
final class case_list {
    /** @var string[] States that need work. */
    public const OPEN = [case_service::SUBMITTED, case_service::INWORK, case_service::RECOMMENDED];

    /** @var string[] States that are settled. */
    public const DONE = [case_service::DECIDED, case_service::RELEASED];

    /** @var string[][] Filters of the desk. */
    public const FILTERS = [
        'open' => self::OPEN, 'decided' => [case_service::DECIDED], 'released' => [case_service::RELEASED],
        'all' => [...self::OPEN, ...self::DONE],
    ];

    /** @var string Columns and tables of every query. */
    private const SELECT = "SELECT c.*, e.text, v.questionbankentryid AS entryid, q.name AS questionname,
                                   d.recommendedby, d.outcome
                              FROM {local_examreview_case} c
                         LEFT JOIN {local_examreview_entry} e ON e.caseid = c.id AND e.kind = 'objection'
                         LEFT JOIN {question} q ON q.id = c.questionid
                         LEFT JOIN {question_versions} v ON v.questionid = c.questionid
                         LEFT JOIN {local_examreview_decision} d ON d.caseid = c.id AND d.timedecided = 0";

    /**
     * Cases the present person may see.
     *
     * @param access $access the quiz and its review
     * @param string[] $states states of the cases
     * @param int|null $entryid only for this question of the question bank, 0 for the whole exam, null for all
     * @return \stdClass[] rows with text, entryid, questionname, recommendedby, by id, oldest first
     */
    public static function get(access $access, array $states, ?int $entryid = null): array {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal($states, SQL_PARAMS_NAMED, 'state');
        [$people, $more] = $access->get_people_sql('c.userid');
        $params += $more + ['reviewid' => $access->get_review()->get_id()];
        $where = '';
        if ($entryid) {
            $where = ' AND v.questionbankentryid = :entryid';
            $params['entryid'] = $entryid;
        } else if ($entryid === 0) {
            $where = ' AND c.slot = 0';
        }
        return $DB->get_records_sql(
            self::SELECT . " WHERE c.reviewid = :reviewid AND c.state $in AND $people$where ORDER BY c.slot, c.timesubmitted, c.id",
            $params
        );
    }

    /**
     * One case, if the present person may see it.
     *
     * @param access $access the quiz and its review
     * @param int $caseid the case
     * @return \stdClass
     */
    public static function get_one(access $access, int $caseid): \stdClass {
        global $DB;
        $case = $DB->get_record_sql(
            self::SELECT . ' WHERE c.id = ? AND c.reviewid = ?',
            [$caseid, $access->get_review()->get_id()]
        );
        if (!$case || in_array($case->state, case_service::WRITABLE)) {
            throw new \moodle_exception('error_nocase', 'local_examreview');
        }
        $access->require_person((int) $case->userid);
        return $case;
    }

    /**
     * How many cases there are in some states, for the present person.
     *
     * @param access $access the quiz and its review
     * @param string[] $states states of the cases
     * @param int $after only those sent after this time
     * @return int
     */
    public static function count(access $access, array $states, int $after = 0): int {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal($states, SQL_PARAMS_NAMED, 'state');
        [$people, $more] = $access->get_people_sql('c.userid');
        $params += $more + ['reviewid' => $access->get_review()->get_id(), 'after' => $after];
        return $DB->count_records_sql(
            "SELECT COUNT(c.id)
               FROM {local_examreview_case} c
              WHERE c.reviewid = :reviewid AND c.timesubmitted > :after AND c.state $in AND $people",
            $params
        );
    }

    /**
     * Short answers of the cases, as the question reports them.
     *
     * @param \stdClass[] $cases cases of questions
     * @return string[] by id of the case
     */
    public static function get_answers(array $cases): array {
        global $DB;
        $answers = [];
        foreach (array_chunk(array_keys($cases), 500) as $ids) {
            [$in, $params] = $DB->get_in_or_equal($ids);
            $answers += $DB->get_records_sql_menu(
                "SELECT c.id, qa.responsesummary
                   FROM {local_examreview_case} c
                   JOIN {quiz_attempts} a ON a.id = c.attemptid
                   JOIN {question_attempts} qa ON qa.questionusageid = a.uniqueid AND qa.slot = c.slot
                  WHERE c.id $in",
                $params
            );
        }
        return array_map('strval', $answers);
    }

    /**
     * The next case for the present person: first more of the same question, then the other questions.
     *
     * @param access $access the quiz and its review
     * @param \stdClass|null $case the present case
     * @return int number of the case, 0 when nothing is left
     */
    public static function get_next(access $access, ?\stdClass $case = null): int {
        $rows = array_filter(self::get($access, self::OPEN), function ($row) use ($access, $case) {
            return (!$case || $row->id !== $case->id) && !desk_service::get_holder($row)
                && desk_service::get_step($access, $row) !== '';
        });
        if ($case) {
            $rank = fn($row) => [(int) $row->entryid !== (int) $case->entryid, (int) $row->id < (int) $case->id];
            uasort($rows, fn($a, $b) => $rank($a) <=> $rank($b));
        }
        return $rows ? (int) reset($rows)->id : 0;
    }

    /**
     * Name of the student for staff. In a blind review it is the receipt until the student knows the decision.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case
     * @return string
     */
    public static function get_name(access $access, \stdClass $case): string {
        if (self::is_blind($access, $case)) {
            return get_string('blindname', 'local_examreview', $case->receipt);
        }
        $user = \core_user::get_user((int) $case->userid);
        return $user ? fullname($user) : get_string('unknownuser');
    }

    /**
     * Whether the name has to be hidden from staff.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case
     * @return bool
     */
    public static function is_blind(access $access, \stdClass $case): bool {
        return $access->get_review()->is_on('blind') && $case->state !== case_service::RELEASED;
    }
}
