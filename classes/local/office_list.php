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
 * All formal reviews of a course category.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Figures for the exam office. No student is named here.
 */
final class office_list {
    /** @var string[] Which reviews are shown. */
    public const FILTERS = ['running', 'waiting', 'overdue', 'all'];

    /**
     * Prepares the list.
     *
     * @param \context $context a course category, or the whole site
     * @param string $filter one of FILTERS
     */
    public function __construct(
        /** @var \context a course category, or the whole site */
        private readonly \context $context,
        /** @var string one of FILTERS */
        private readonly string $filter
    ) {
        require_capability('local/examreview:overview', $context);
    }

    /**
     * Time before which an open objection is overdue.
     *
     * @return int 0 when nothing is ever overdue
     */
    public static function get_limit(): int {
        $days = (int) get_config('local_examreview', 'overduedays');
        return $days ? util::now() - $days * DAYSECS : 0;
    }

    /**
     * The part of the query after SELECT.
     *
     * @return array SQL, values (named)
     */
    private function get_sql(): array {
        global $DB;
        [$open, $params] = $DB->get_in_or_equal(case_list::OPEN, SQL_PARAMS_NAMED, 'open');
        [$open2, $more] = $DB->get_in_or_equal(case_list::OPEN, SQL_PARAMS_NAMED, 'since');
        $where = match ($this->filter) {
            'running' => 'AND r.state = :state',
            'waiting' => 'AND n.waiting > 0',
            'overdue' => 'AND n.oldest < :limit',
            default => '',
        };
        $sql = "FROM {local_examreview} r
                JOIN {quiz} q ON q.id = r.quizid
                JOIN {course} c ON c.id = r.courseid
                JOIN {context} x ON x.instanceid = c.id AND x.contextlevel = :level AND " . $DB->sql_like('x.path', ':path') . "
           LEFT JOIN (SELECT reviewid, SUM(CASE WHEN timesubmitted > 0 THEN 1 ELSE 0 END) AS total,
                             SUM(CASE WHEN state $open THEN 1 ELSE 0 END) AS waiting,
                             MIN(CASE WHEN state $open2 THEN timesubmitted END) AS oldest
                        FROM {local_examreview_case}
                    GROUP BY reviewid) n ON n.reviewid = r.id
               WHERE r.mode = :mode $where";
        return [$sql, $params + $more + [
            'level' => CONTEXT_COURSE, 'path' => $DB->sql_like_escape($this->context->path) . '/%',
            'mode' => review::MODE_FORMAL, 'state' => review::PUBLISHED, 'limit' => self::get_limit(),
        ]];
    }

    /**
     * Number of reviews.
     *
     * @return int
     */
    public function count(): int {
        global $DB;
        [$sql, $params] = $this->get_sql();
        return $DB->count_records_sql("SELECT COUNT(r.id) $sql", $params);
    }

    /**
     * Reviews, those with the oldest open objection first.
     *
     * @param int $from first row
     * @param int $limit number of rows
     * @return \stdClass[] rows of local_examreview with quizname, coursename, total, waiting, oldest
     */
    public function get(int $from, int $limit): array {
        global $DB;
        [$sql, $params] = $this->get_sql();
        return $DB->get_records_sql(
            "SELECT r.*, q.name AS quizname, c.fullname AS coursename, n.total, n.waiting, n.oldest $sql
           ORDER BY CASE WHEN n.oldest IS NULL THEN 1 ELSE 0 END, n.oldest, r.timeclose DESC, r.id",
            $params,
            $from,
            $limit
        );
    }
}
