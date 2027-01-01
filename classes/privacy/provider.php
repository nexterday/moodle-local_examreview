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
 * Personal data of the plugin.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_examreview\local\access;
use local_examreview\local\case_service;
use local_examreview\local\life;
use local_examreview\local\review;
use local_examreview\local\review_repository;

/**
 * Finds people in every role: student, marker, second person, supervisor and author of settings.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string[][] Columns with a student: table => columns. */
    private const STUDENT = [
        'window' => ['userid'], 'booking' => ['userid'], 'visit' => ['userid'], 'case' => ['userid'],
        'correctionitem' => ['userid'], 'practice' => ['userid'], 'question' => ['userid'], 'log' => ['relateduserid'],
    ];

    /** @var string[][] Columns with somebody of the staff: table => columns. The empty name is the review itself. */
    private const STAFF = [
        '' => ['publishedby', 'finalby', 'usermodified'], 'window' => ['usercreated'], 'case' => ['assignedto'],
        'entry' => ['userid'], 'decision' => ['recommendedby', 'decidedby'], 'reply' => ['usermodified'],
        'correction' => ['usercreated'], 'question' => ['answeredby'], 'log' => ['userid'],
    ];

    /** @var string[][] Fields that are declared: table => columns. */
    private const FIELDS = [
        '' => ['instructions', 'place', 'publishedby', 'finalby', 'usermodified', 'timepublished', 'timefinal', 'timemodified'],
        'window' => [
            'userid', 'groupid', 'timeopen', 'timeclose', 'timeobject', 'maxminutes', 'reason', 'usercreated', 'timecreated',
            'timemodified',
        ],
        'booking' => ['userid', 'slotid', 'timecreated'],
        'visit' => ['userid', 'attemptid', 'timefirst', 'timelast', 'seconds', 'views', 'network', 'codetime'],
        'case' => [
            'userid', 'attemptid', 'slot', 'questionid', 'kind', 'reason', 'state', 'receipt', 'assignedto', 'timecreated',
            'timesubmitted', 'timedecided', 'timereleased', 'timemodified',
        ],
        'entry' => ['userid', 'role', 'kind', 'text', 'visible', 'timecreated', 'timemodified'],
        'decision' => [
            'outcome', 'markbefore', 'markafter', 'reason', 'note', 'recommendedby', 'decidedby', 'timerecommended',
            'timedecided', 'released',
        ],
        'reply' => ['name', 'text', 'usermodified', 'timemodified'],
        'correction' => [
            'questionname', 'kind', 'points', 'answers', 'reason', 'usercreated', 'timecreated', 'timemodified', 'timefinished',
        ],
        'correctionitem' => ['userid', 'attemptid', 'slot', 'markbefore', 'markafter', 'state', 'reason', 'timemodified'],
        'practice' => [
            'userid', 'attemptid', 'slot', 'questionid', 'qubaid', 'tries', 'solved', 'revealed', 'cause', 'note', 'aside',
            'timecreated', 'timemodified',
        ],
        'question' => [
            'userid', 'attemptid', 'slot', 'questionid', 'text', 'answer', 'answeredby', 'timecreated', 'timeanswered',
        ],
        'log' => ['userid', 'relateduserid', 'action', 'caseid', 'attemptid', 'slot', 'detail', 'timecreated'],
    ];

    #[\Override]
    public static function get_metadata(collection $collection): collection {
        foreach (self::FIELDS as $table => $fields) {
            $keys = array_map(fn($field) => 'privacy:metadata:' . $field, $fields);
            $name = self::get_table($table);
            $collection->add_database_table($name, array_combine($fields, $keys), 'privacy:metadata:table_' . ($table ?: 'review'));
        }
        $collection->add_subsystem_link('core_question', [], 'privacy:metadata:core_question');
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');
        return $collection;
    }

    /**
     * Full name of a table.
     *
     * @param string $table short name
     * @return string
     */
    private static function get_table(string $table): string {
        return 'local_examreview' . ($table === '' ? '' : '_' . $table);
    }

    /**
     * Tables from a row to its review.
     *
     * @param string $table short name
     * @return string SQL with the alias t for the table and r for the review
     */
    private static function get_from(string $table): string {
        $name = '{' . self::get_table($table) . '}';
        return match ($table) {
            '' => "$name t JOIN {local_examreview} r ON r.id = t.id",
            'entry', 'decision' => "$name t JOIN {local_examreview_case} c ON c.id = t.caseid
                                    JOIN {local_examreview} r ON r.id = c.reviewid",
            'correctionitem' => "$name t JOIN {local_examreview_correction} c ON c.id = t.correctionid
                                 JOIN {local_examreview} r ON r.id = c.reviewid",
            default => "$name t JOIN {local_examreview} r ON r.id = t.reviewid",
        };
    }

    /**
     * All columns with a person.
     *
     * @return array[] table, column
     */
    private static function get_columns(): array {
        $result = [];
        foreach ([self::STUDENT, self::STAFF] as $list) {
            foreach ($list as $table => $columns) {
                foreach ($columns as $column) {
                    $result[] = [$table, $column];
                }
            }
        }
        return $result;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        foreach (self::get_columns() as [$table, $column]) {
            $list->add_from_sql(
                "SELECT x.id
                   FROM " . self::get_from($table) . "
                   JOIN {course_modules} cm ON cm.instance = r.quizid
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                   JOIN {context} x ON x.instanceid = cm.id AND x.contextlevel = :level
                  WHERE t.$column = :userid",
                ['level' => CONTEXT_MODULE, 'userid' => $userid]
            );
        }
        return $list;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist) {
        $review = self::get_review($userlist->get_context());
        foreach ($review ? self::get_columns() : [] as [$table, $column]) {
            $sql = "SELECT t.$column AS person FROM " . self::get_from($table) . " WHERE r.id = :id AND t.$column > 0";
            $userlist->add_from_sql('person', $sql, ['id' => $review->get_id()]);
        }
    }

    /**
     * The review that belongs to a context.
     *
     * @param \context $context the context
     * @return review|null
     */
    private static function get_review(\context $context): ?review {
        $cm = $context instanceof \context_module ? get_coursemodule_from_id('quiz', $context->instanceid) : false;
        return $cm ? review_repository::from_quiz((int) $cm->instance) : null;
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            $review = self::get_review($context);
            if (!$review) {
                continue;
            }
            $path = [get_string('pluginname', 'local_examreview')];
            $student = self::export_student($review, $userid);
            $staff = self::export_staff($review, $userid);
            if ($student) {
                writer::with_context($context)->export_data(
                    [...$path, get_string('privacy:asstudent', 'local_examreview')],
                    (object) $student
                );
            }
            if ($staff) {
                writer::with_context($context)->export_data(
                    [...$path, get_string('privacy:asstaff', 'local_examreview')],
                    (object) $staff
                );
            }
            self::export_tries($context, $review, $userid, $path);
        }
    }

    /**
     * Rows of a table that name a person.
     *
     * @param string $table short name
     * @param string $column column with the person
     * @param review $review the review
     * @param int $userid the person
     * @return \stdClass[]
     */
    private static function get_rows(string $table, string $column, review $review, int $userid): array {
        global $DB;
        return $DB->get_records_sql(
            'SELECT t.* FROM ' . self::get_from($table) . " WHERE r.id = ? AND t.$column = ? ORDER BY t.id",
            [$review->get_id(), $userid]
        );
    }

    /**
     * Rows as they are exported: only declared fields, readable times, and no number of another person.
     *
     * @param string $table short name
     * @param \stdClass[] $rows rows
     * @param string[] $without more fields to leave out
     * @return \stdClass[]
     */
    private static function clean(string $table, array $rows, array $without = []): array {
        $people = array_merge(self::STUDENT[$table] ?? [], self::STAFF[$table] ?? [], $without);
        $result = [];
        foreach ($rows as $row) {
            $clean = new \stdClass();
            foreach (array_diff(self::FIELDS[$table], $people) as $field) {
                $istime = str_starts_with($field, 'time') || $field === 'codetime';
                $clean->$field = $istime ? ($row->$field ? transform::datetime($row->$field) : '') : $row->$field;
            }
            $result[] = $clean;
        }
        return $result;
    }

    /**
     * What is stored about a student. Decisions and marks the student cannot see yet are left out.
     *
     * @param review $review the review
     * @param int $userid the student
     * @return array
     */
    private static function export_student(review $review, int $userid): array {
        global $DB;
        $data = [];
        $hidden = access::from_review($review)->is_grade_hidden($userid);
        foreach (['window', 'booking', 'visit', 'case', 'practice', 'question', 'log'] as $table) {
            // The steps of the record name marks of a decision, sometimes before it was released.
            $without = ['log' => ['detail'], 'case' => ['state', 'timedecided']][$table] ?? [];
            $rows = self::get_rows($table, self::STUDENT[$table][0], $review, $userid);
            if ($table === 'log') {
                // That somebody has decided stays unknown until the release, as on the pages.
                $find = ['reviewid' => $review->get_id(), 'userid' => $userid, 'state' => case_service::RELEASED];
                $released = $DB->get_records_menu('local_examreview_case', $find, '', 'id, id AS same');
                $rows = array_filter($rows, fn($row) => $row->userid === $row->relateduserid || isset($released[$row->caseid]));
            }
            $data[$table] = self::clean($table, $rows, $without);
        }
        $marks = $hidden ? ['markbefore', 'markafter', 'outcome', 'reason'] : [];
        if (!$hidden) {
            $items = self::get_rows('correctionitem', 'userid', $review, $userid);
            $data['correctionitem'] = self::clean('correctionitem', $items);
        }
        $find = [$review->get_id(), $userid];
        $from = 'JOIN {local_examreview_case} c ON c.id = t.caseid WHERE c.reviewid = ? AND c.userid = ?';
        $data['entry'] = self::clean('entry', $DB->get_records_sql(
            "SELECT t.* FROM {local_examreview_entry} t $from AND t.visible = 1 ORDER BY t.id",
            $find
        ));
        $data['decision'] = self::clean('decision', $DB->get_records_sql(
            "SELECT t.* FROM {local_examreview_decision} t $from AND t.released = 1 AND c.state = ? ORDER BY t.id",
            [...$find, case_service::RELEASED]
        ), ['note', ...$marks]);
        return array_filter($data);
    }

    /**
     * What somebody of the staff has done and written. It never says about whom.
     *
     * @param review $review the review
     * @param int $userid the person
     * @return array
     */
    private static function export_staff(review $review, int $userid): array {
        $data = [];
        foreach (self::STAFF as $table => $columns) {
            $rows = [];
            foreach ($columns as $column) {
                $rows += self::get_rows($table, $column, $review, $userid);
            }
            if ($table === 'entry') {
                // Texts of a student are part of the other list.
                $rows = array_filter($rows, fn($row) => $row->role !== 'student');
            } else if ($table === 'log') {
                $rows = array_filter($rows, fn($row) => $row->userid !== $row->relateduserid);
            }
            $without = ['window' => ['groupid'], 'case' => ['receipt', 'attemptid'], 'question' => ['text', 'attemptid'],
                'log' => ['attemptid', 'caseid'], ][$table] ?? [];
            $data[$table ?: 'review'] = self::clean($table, $rows, $without);
        }
        return array_filter($data);
    }

    /**
     * Second tries of a student with their answers.
     *
     * @param \context $context context of the quiz
     * @param review $review the review
     * @param int $userid the student
     * @param string[] $path where to put them
     */
    private static function export_tries(\context $context, review $review, int $userid, array $path): void {
        foreach (self::get_rows('practice', 'userid', $review, $userid) as $row) {
            if ($row->qubaid) {
                $options = new \question_display_options();
                $options->hide_all_feedback();
                $options->context = $context;
                \core_question\privacy\provider::export_question_usage(
                    $userid,
                    $context,
                    [...$path, get_string('privacy:tries', 'local_examreview'), $row->attemptid . '-' . $row->slot],
                    (int) $row->qubaid,
                    $options,
                    true
                );
            }
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        $review = self::get_review($context);
        if (!$review) {
            return;
        }
        life::reset_review($review);
        foreach (self::STAFF as $table => $columns) {
            foreach ($columns as $column) {
                self::erase($table, $column, $review, null);
            }
        }
        $DB->delete_records('local_examreview_log', ['reviewid' => $review->get_id()]);
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        foreach ($contextlist->get_contexts() as $context) {
            $review = self::get_review($context);
            if ($review) {
                self::delete_person($review, (int) $contextlist->get_user()->id);
            }
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist) {
        $review = self::get_review($userlist->get_context());
        foreach ($review ? $userlist->get_userids() : [] as $userid) {
            self::delete_person($review, (int) $userid);
        }
    }

    /**
     * Removes a person from a review. What the person has decided about others stays, without the name.
     *
     * @param review $review the review
     * @param int $userid the person
     */
    private static function delete_person(review $review, int $userid): void {
        global $DB;
        $find = [$review->get_id(), $userid];
        life::delete_usages('reviewid = ? AND userid = ?', $find);
        life::delete_cases('reviewid = ? AND userid = ?', $find);
        foreach (['window', 'booking', 'visit', 'practice', 'question'] as $table) {
            $DB->delete_records_select(self::get_table($table), 'reviewid = ? AND userid = ?', $find);
        }
        self::erase('correctionitem', 'userid', $review, $userid);
        self::erase('log', 'relateduserid', $review, $userid);
        foreach (self::STAFF as $table => $columns) {
            foreach ($columns as $column) {
                self::erase($table, $column, $review, $userid);
            }
        }
    }

    /**
     * Replaces the number of a person by 0.
     *
     * @param string $table short name
     * @param string $column column with the person
     * @param review $review the review
     * @param int|null $userid the person, null for everybody
     */
    private static function erase(string $table, string $column, review $review, ?int $userid): void {
        global $DB;
        $parent = ['entry' => 'case', 'decision' => 'case', 'correctionitem' => 'correction'][$table] ?? '';
        $where = match (true) {
            $table === '' => 'id = ?',
            $parent !== '' => "{$parent}id IN (SELECT id FROM {local_examreview_$parent} WHERE reviewid = ?)",
            default => 'reviewid = ?',
        };
        $params = [$review->get_id()];
        if ($userid !== null) {
            $where .= " AND $column = ?";
            $params[] = $userid;
        } else {
            $where .= " AND $column IS NOT NULL";
        }
        $DB->set_field_select(self::get_table($table), $column, 0, $where, $params);
    }
}
