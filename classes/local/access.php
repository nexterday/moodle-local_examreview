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
 * Who may see and do what in a review.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

use mod_quiz\quiz_attempt;

/**
 * The only place that decides about rights, groups and dates.
 *
 * A right alone answers "may this person do this here". The questions after that are answered here too: whose data is
 * it, does the row belong to this quiz, and is it the right moment.
 */
final class access {
    /** @var array|null groups whose members the person sees, null for everybody; cached */
    private ?array $groups = null;

    /** @var bool whether $groups was worked out already */
    private bool $groupsknown = false;

    /**
     * Use from_cm() instead.
     *
     * @param \stdClass $course the course
     * @param \cm_info $cm the quiz as activity
     * @param \stdClass $quiz row of the quiz
     * @param review|null $review the review, null when none was set up
     */
    private function __construct(
        /** @var \stdClass the course */
        public readonly \stdClass $course,
        /** @var \cm_info the quiz as activity */
        public readonly \cm_info $cm,
        /** @var \stdClass row of the quiz */
        public readonly \stdClass $quiz,
        /** @var review|null the review, null when none was set up */
        public readonly ?review $review
    ) {
    }

    /**
     * Loads everything that belongs to a quiz.
     *
     * @param int $cmid course module of the quiz
     * @return self
     */
    public static function from_cm(int $cmid): self {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/questionlib.php');
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'quiz');
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        return new self($course, $cm, $quiz, review_repository::from_quiz((int) $quiz->id));
    }

    /**
     * Loads everything that belongs to a review.
     *
     * @param review $review the review
     * @return self
     */
    public static function from_review(review $review): self {
        $cm = get_coursemodule_from_instance('quiz', $review->get_quizid(), 0, false, MUST_EXIST);
        return self::from_cm((int) $cm->id);
    }

    /**
     * Context of the quiz.
     *
     * @return \context_module
     */
    public function context(): \context_module {
        return \context_module::instance($this->cm->id);
    }

    /**
     * The review. Stops when there is none.
     *
     * @return review
     */
    public function get_review(): review {
        return $this->review ?? throw new \moodle_exception('error_noreview', 'local_examreview');
    }

    /**
     * Whether the plugin is switched on for the site.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        return (bool) get_config('local_examreview', 'enabled');
    }

    /**
     * Whether somebody takes part in the course at the moment. A suspended person keeps the role, so the right alone
     * would still say yes.
     *
     * @param int $userid the person
     * @return bool
     */
    public function is_active(int $userid): bool {
        $context = \context_course::instance($this->course->id);
        return is_enrolled($context, $userid, '', true) || (!is_enrolled($context, $userid) && !isguestuser($userid));
    }

    /**
     * Whether somebody of the staff has a right here.
     *
     * @param string $right last part of the name, for example "decide"
     * @param int|null $userid the person, the present one if left out
     * @return bool
     */
    public function can(string $right, ?int $userid = null): bool {
        global $USER;
        $userid ??= (int) $USER->id;
        // A right of this plugin never opens more than the quiz does: no reports there means no objections here.
        $core = [
            'viewcases' => 'mod/quiz:viewreports', 'answer' => 'mod/quiz:viewreports', 'decide' => 'mod/quiz:grade',
            'correctall' => 'mod/quiz:regrade',
        ];
        $context = $this->context();
        return has_capability('local/examreview:' . $right, $context, $userid)
            && (!isset($core[$right]) || has_capability($core[$right], $context, $userid))
            && $this->is_active($userid);
    }

    /**
     * Stops when somebody of the staff lacks a right.
     *
     * @param string $right last part of the name
     */
    public function require(string $right): void {
        if (!$this->can($right)) {
            throw new \required_capability_exception(
                $this->context(),
                'local/examreview:' . $right,
                'nopermissions',
                ''
            );
        }
    }

    /**
     * Whether somebody has any right of the staff here.
     *
     * @return bool
     */
    public function is_staff(): bool {
        return $this->can('manage') || $this->can('viewcases') || $this->can('supervise') || $this->can('viewlog');
    }

    /**
     * Groups whose members the present person may see.
     *
     * @return int[]|null null means everybody, an empty list means nobody
     */
    public function get_groups(): ?array {
        global $USER;
        if (!$this->groupsknown) {
            $separate = (int) groups_get_activity_groupmode($this->cm, $this->course) === SEPARATEGROUPS;
            if ($separate && !has_capability('moodle/site:accessallgroups', $this->context())) {
                $groups = groups_get_all_groups($this->course->id, $USER->id, $this->cm->groupingid, 'g.*', false, true);
                $this->groups = array_map('intval', array_keys($groups));
            }
            $this->groupsknown = true;
        }
        return $this->groups;
    }

    /**
     * Condition for a query that leaves only people the present person may see.
     *
     * @param string $column column with the person, for example "a.userid"
     * @return array condition, values (named)
     */
    public function get_people_sql(string $column): array {
        global $DB;
        static $number = 0;
        $groups = $this->get_groups();
        if ($groups === null) {
            return ['1 = 1', []];
        }
        if (!$groups) {
            // In no group means nobody. An empty list must never switch the condition off.
            return ['1 = 0', []];
        }
        [$in, $params] = $DB->get_in_or_equal($groups, SQL_PARAMS_NAMED, 'erg' . (++$number) . 'x');
        $sql = "EXISTS (SELECT 1 FROM {groups_members} ergm WHERE ergm.userid = $column AND ergm.groupid $in)";
        return [$sql, $params];
    }

    /**
     * Whether the present person may see data of a student.
     *
     * @param int $userid the student
     * @return bool
     */
    public function can_see_person(int $userid): bool {
        global $DB;
        $groups = $this->get_groups();
        if ($groups === null) {
            return true;
        }
        if (!$groups) {
            return false;
        }
        [$in, $params] = $DB->get_in_or_equal($groups);
        return $DB->record_exists_select('groups_members', "userid = ? AND groupid $in", array_merge([$userid], $params));
    }

    /**
     * Stops when the present person may not see data of a student.
     *
     * @param int $userid the student
     */
    public function require_person(int $userid): void {
        if (!$this->can_see_person($userid)) {
            throw new \moodle_exception('error_othergroup', 'local_examreview');
        }
    }

    /**
     * Attempts of a student that belong to an exam: handed in and not a preview of a teacher.
     *
     * @param int $userid the student
     * @return \stdClass[] rows of quiz_attempts, the one that counts for the grade first
     */
    public function get_attempts(int $userid): array {
        global $DB;
        $attempts = $DB->get_records(
            'quiz_attempts',
            ['quiz' => $this->quiz->id, 'userid' => $userid, 'preview' => 0, 'state' => quiz_attempt::FINISHED],
            'attempt'
        );
        if ((int) $this->quiz->grademethod === QUIZ_ATTEMPTLAST) {
            $attempts = array_reverse($attempts, true);
        } else if ((int) $this->quiz->grademethod === QUIZ_GRADEHIGHEST) {
            uasort($attempts, fn($a, $b) => (float) $b->sumgrades <=> (float) $a->sumgrades ?: $a->attempt <=> $b->attempt);
        }
        return $attempts;
    }

    /**
     * An attempt of this quiz by its number. Stops when it belongs to another quiz or is no finished exam.
     *
     * @param int $attemptid row of quiz_attempts
     * @return quiz_attempt
     */
    public function get_attempt(int $attemptid): quiz_attempt {
        global $DB;
        $row = $DB->get_record('quiz_attempts', ['id' => $attemptid, 'quiz' => $this->quiz->id, 'preview' => 0]);
        if (!$row || $row->state !== quiz_attempt::FINISHED) {
            throw new \moodle_exception('error_noattempt', 'local_examreview');
        }
        return new quiz_attempt($row, $this->quiz, $this->cm, $this->course);
    }

    /**
     * Whether a student can look at the exam at this moment.
     *
     * @param int $userid the student
     * @param \stdClass|null $attempt row of quiz_attempts, the first one of get_attempts() if left out
     * @return status
     */
    public function get_status(int $userid, ?\stdClass $attempt = null): status {
        $status = $this->get_base_status($userid);
        if ($status) {
            return $status;
        }
        $attempts = $this->get_attempts($userid);
        $attempt ??= $attempts ? reset($attempts) : null;
        if (!$attempt) {
            return new status('noattempt');
        }
        if (!$this->review->is_formal()) {
            return $this->get_learning_status($userid, $attempt) ?? new status(status::OK);
        }
        return $this->get_time_status($userid) ?? $this->get_attempt_status($attempt)
            ?? $this->get_room_status($userid) ?? new status(status::OK);
    }

    /**
     * What speaks against a learning review. It follows the quiz: its end, and what it shows after the attempt.
     *
     * @param int $userid the student
     * @param \stdClass $attempt row of the attempt
     * @return status|null null when nothing does
     */
    private function get_learning_status(int $userid, \stdClass $attempt): ?status {
        $quiz = clone $this->quiz;
        quiz_update_effective_access($quiz, $userid);
        if (!$this->review->is_on('startwhen') && $quiz->timeclose && util::now() < (int) $quiz->timeclose) {
            return new status('practiceearly', (int) $quiz->timeclose);
        }
        $options = practice_service::get_quiz_options($this, $attempt);
        $enough = $options->attempt && ($options->correctness || $options->marks >= \question_display_options::MARK_AND_MAX);
        if (!$enough || $this->is_grade_hidden($userid)) {
            return new status('practiceoff');
        }
        return $attempt->state === quiz_attempt::FINISHED ? null : new status('notready');
    }

    /**
     * Whether the dates allow a look at the exam.
     *
     * @param int $userid the student
     * @return status|null null when nothing speaks against it
     */
    private function get_time_status(int $userid): ?status {
        $window = $this->get_window($userid);
        $now = util::now();
        $slot = $this->needs_booking($userid) ? slot_service::get_own($this->get_review(), $userid) : null;
        // Whoever has booked a time can look only then, whatever the dates of the review say.
        if ($slot) {
            return match (true) {
                $now < (int) $slot->timestart => new status('slotearly', (int) $slot->timestart),
                $now > (int) $slot->timeend => new status('slotlate', (int) $slot->timeend),
                default => null,
            };
        }
        if ($this->needs_booking($userid) && (!$window->timeclose || $now <= $window->timeclose)) {
            return new status('notbooked');
        }
        if (!$window->timeopen || $now < $window->timeopen) {
            return new status('early', $window->timeopen);
        }
        if ($window->timeclose && $now > $window->timeclose) {
            return new status('late', $window->timeclose);
        }
        return null;
    }

    /**
     * Whether there is a review for this person at all.
     *
     * @param int $userid the student
     * @return status|null null when there is one
     */
    private function get_base_status(int $userid): ?status {
        if (!self::is_enabled() || !$this->review || !$this->review->is_published()) {
            return new status('notpublished');
        }
        if (!has_capability('local/examreview:review', $this->context(), $userid, false) || !$this->is_active($userid)) {
            return new status('notallowed');
        }
        return null;
    }

    /**
     * What speaks against an objection now. It has its own deadline, and can be sent after the exam has left the screen.
     *
     * @param int $userid the student
     * @param \stdClass $attempt row of the attempt
     * @return status|null null when nothing does
     */
    public function get_object_block(int $userid, \stdClass $attempt): ?status {
        $status = $this->get_base_status($userid);
        if ($status) {
            return $status;
        }
        if (!$this->review->is_formal() || !$this->review->is_on('allowobject')) {
            return new status('objectoff');
        }
        $window = $this->get_window($userid);
        if (!$window->timeopen || util::now() < $window->timeopen) {
            return new status('early', $window->timeopen);
        }
        if ($this->review->is_final() || ($window->timeobject && util::now() > $window->timeobject)) {
            return new status('objectlate', $window->timeobject);
        }
        return $this->get_attempt_status($attempt);
    }

    /**
     * Whether a student has to choose a time in the room. Own dates of a person replace that.
     *
     * @param int $userid the student
     * @return bool
     */
    public function needs_booking(int $userid): bool {
        return $this->get_review()->is_on('usebooking') && $this->get_window($userid)->source !== 'user';
    }

    /**
     * Whether network, room code and time limit allow a look. They belong to the browser of the present person, so for
     * somebody else there is nothing to check.
     *
     * @param int $userid the student
     * @return status|null null when nothing speaks against it
     */
    private function get_room_status(int $userid): ?status {
        global $USER;
        return $userid === (int) $USER->id ? room::get_status($this, $userid) : null;
    }

    /**
     * The last moment a student can look at the exam: end of the review, of the booked time, or of the time limit.
     *
     * @param int $userid the student
     * @return int 0 without any end
     */
    public function get_end(int $userid): int {
        $slot = $this->needs_booking($userid) ? slot_service::get_own($this->get_review(), $userid) : null;
        $ends = [$slot ? (int) $slot->timeend : $this->get_window($userid)->timeclose, room::get_time_limit($this, $userid)];
        $ends = array_filter($ends);
        return $ends ? min($ends) : 0;
    }

    /**
     * Whether the attempt is complete.
     *
     * @param \stdClass $attempt row of quiz_attempts
     * @return status|null null when nothing speaks against it
     */
    private function get_attempt_status(\stdClass $attempt): ?status {
        if ($attempt->state !== quiz_attempt::FINISHED || $attempt->sumgrades === null) {
            return new status('notready');
        }
        $hook = new \local_examreview\hook\attempt_ready((int) $attempt->id, (int) $this->quiz->id);
        \core\di::get(\core\hook\manager::class)->dispatch($hook);
        $reasons = $hook->get_reasons();
        return $reasons ? new status('missing', 0, implode(' ', $reasons)) : null;
    }

    /**
     * The dates that count for a student.
     *
     * @param int $userid the student
     * @return window
     */
    public function get_window(int $userid): window {
        return window::for_user($this->get_review(), $userid);
    }

    /**
     * Whether the gradebook hides the grade of this quiz from a student.
     *
     * @param int $userid the student
     * @return bool
     */
    public function is_grade_hidden(int $userid): bool {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch([
            'itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $this->quiz->id, 'itemnumber' => 0,
            'courseid' => $this->course->id,
        ]);
        if (!$item) {
            return false;
        }
        $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);
        if ($grade) {
            $grade->grade_item = $item;
            return (bool) $grade->is_hidden();
        }
        return (bool) $item->is_hidden();
    }
}
