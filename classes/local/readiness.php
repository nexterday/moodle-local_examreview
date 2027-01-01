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
 * Checks whether a review can be published.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

use mod_quiz\question\display_options;
use mod_quiz\quiz_attempt;

/**
 * Finds what would go wrong after publishing, before students are told.
 */
final class readiness {
    /** @var int Times after an attempt at which the quiz itself could show it. */
    private const DOORS = display_options::IMMEDIATELY_AFTER | display_options::LATER_WHILE_OPEN | display_options::AFTER_CLOSE;

    /**
     * Prepares the checks.
     *
     * @param access $access the quiz and its review
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access
    ) {
    }

    /**
     * All results, those that block first.
     *
     * @return check[]
     */
    public function get_checks(): array {
        $formal = $this->access->get_review()->is_formal();
        $checks = [$this->check_visible(), $this->check_dates()];
        if ($formal) {
            $checks = array_merge($checks, [
                $this->check_door(), $this->check_finished(), $this->check_marked(), $this->check_versions(),
                $this->check_absent(), $this->check_gradebook(), $this->check_slots(), $this->check_deciders(),
            ]);
        } else {
            $checks[] = $this->check_learning_options();
        }
        $checks = array_values(array_filter($checks));
        $order = [check::BLOCK => 0, check::WARN => 1, check::OK => 2];
        usort($checks, fn($a, $b) => $order[$a->level] <=> $order[$b->level]);
        return $checks;
    }

    /**
     * Number of results that forbid publishing.
     *
     * @param check[] $checks results of get_checks()
     * @return int
     */
    public static function count_blocks(array $checks): int {
        return count(array_filter($checks, fn($check) => $check->level === check::BLOCK));
    }

    /**
     * Whether students can open their attempt in the quiz itself, past the review.
     *
     * @param \stdClass $quiz row of the quiz
     * @return bool
     */
    public static function is_door_open(\stdClass $quiz): bool {
        return ((int) $quiz->reviewattempt & self::DOORS) !== 0;
    }

    /**
     * Closes the review page of the quiz for students. What depends on it is switched off as well, as the form of the
     * quiz does. The settings for marks stay, because they decide about the grade on the quiz page.
     *
     * @param access $access the quiz
     */
    public static function close_door(access $access): void {
        global $DB;
        require_capability('mod/quiz:manage', $access->context());
        $fields = ['reviewattempt', 'reviewcorrectness', 'reviewspecificfeedback', 'reviewgeneralfeedback', 'reviewrightanswer'];
        $change = ['id' => $access->quiz->id, 'timemodified' => util::now()];
        foreach ($fields as $field) {
            $change[$field] = (int) $access->quiz->$field & ~self::DOORS;
        }
        $DB->update_record('quiz', (object) $change);
        \core\event\course_module_updated::create_from_cm($access->cm, $access->context())->trigger();
    }

    /**
     * Address of a report of the quiz.
     *
     * @param string $mode name of the report
     * @return \moodle_url
     */
    private function report(string $mode): \moodle_url {
        return new \moodle_url('/mod/quiz/report.php', ['id' => $this->access->cm->id, 'mode' => $mode]);
    }

    /**
     * Address of the quiz settings.
     *
     * @return \moodle_url
     */
    private function quiz_settings(): \moodle_url {
        return new \moodle_url('/course/modedit.php', ['update' => $this->access->cm->id]);
    }

    /**
     * Somebody has to be able to decide, and with two persons there have to be two.
     *
     * @return check|null
     */
    private function check_deciders(): ?check {
        $review = $this->access->get_review();
        if (!$review->is_on('allowobject')) {
            return null;
        }
        $deciders = $this->count_people('decide');
        $all = count($deciders + $this->count_people('answer'));
        $needed = $review->get_int('twoperson') === desk_service::ONE ? 1 : 2;
        $good = $deciders && $all >= $needed;
        return $good ? null : new check(check::WARN, 'deciders', $needed);
    }

    /**
     * Enrolled people who can decide or recommend. Managers of the site are not among them, so this can only warn.
     *
     * @param string $right decide or answer
     * @return \stdClass[] by id
     */
    private function count_people(string $right): array {
        $people = get_enrolled_users($this->access->context(), 'local/examreview:' . $right, 0, 'u.id', null, 0, 0, true);
        return array_filter($people, fn($person) => $this->access->can($right, (int) $person->id));
    }

    /**
     * With booking there have to be enough times for everybody.
     *
     * @return check|null
     */
    private function check_slots(): ?check {
        global $DB;
        $review = $this->access->get_review();
        if (!$review->is_on('usebooking')) {
            return null;
        }
        $url = page::url($this->access, 'room');
        $places = 0;
        foreach (slot_service::get_slots($review) as $slot) {
            $places += (int) $slot->timeend > util::now() ? (int) $slot->places : 0;
        }
        if (!$places) {
            return new check(check::BLOCK, 'slots', null, $url);
        }
        $people = $DB->count_records_select(
            'quiz_attempts',
            'quiz = ? AND preview = 0 AND state = ?',
            [$this->access->quiz->id, quiz_attempt::FINISHED],
            'COUNT(DISTINCT userid)'
        );
        $a = (object) ['places' => $places, 'people' => $people];
        return new check($places < $people ? check::WARN : check::OK, 'slots', $a, $url);
    }

    /**
     * A hidden quiz cannot be opened, and nothing that belongs to it.
     *
     * @return check|null
     */
    private function check_visible(): ?check {
        return $this->access->cm->visible && $this->access->course->visible
            ? null : new check(check::BLOCK, 'visible', null, $this->quiz_settings());
    }

    /**
     * Dates have to exist, lie ahead, and begin after the exam.
     *
     * @return check|null
     */
    private function check_dates(): ?check {
        $review = $this->access->get_review();
        $quizend = (int) $this->access->quiz->timeclose;
        [$open, $close] = [$review->get_int('timeopen'), $review->get_int('timeclose')];
        if (!$review->is_formal()) {
            return !$quizend && !$review->get_int('startwhen')
                ? new check(check::BLOCK, 'learningstart', null, $this->quiz_settings()) : null;
        }
        $form = new \moodle_url('#examreview-form');
        if (!$open || !$close) {
            return new check(check::BLOCK, 'dates', null, $form);
        }
        if ($close < util::now()) {
            return new check(check::BLOCK, 'past', util::date($close), $form);
        }
        if (!$quizend) {
            return new check(check::WARN, 'noend', null, $this->quiz_settings());
        }
        if ($quizend > $open) {
            return new check(check::BLOCK, 'early', util::date($quizend), $form);
        }
        return new check(check::OK, 'dates', util::span($open, $close));
    }

    /**
     * The quiz must not show the attempt itself.
     *
     * @return check
     */
    private function check_door(): check {
        if (!self::is_door_open($this->access->quiz)) {
            return new check(check::OK, 'door');
        }
        $phases = [];
        $names = [
            display_options::IMMEDIATELY_AFTER => 'reviewimmediately', display_options::LATER_WHILE_OPEN => 'reviewopen',
            display_options::AFTER_CLOSE => 'reviewclosed',
        ];
        foreach ($names as $bit => $name) {
            if ((int) $this->access->quiz->reviewattempt & $bit) {
                $phases[] = get_string($name, 'quiz');
            }
        }
        $canfix = has_capability('mod/quiz:manage', $this->access->context());
        return new check(
            check::BLOCK,
            'door',
            implode(', ', $phases),
            $canfix ? null : $this->quiz_settings(),
            $canfix ? 'closedoor' : null
        );
    }

    /**
     * Everybody has to have handed in.
     *
     * @return check
     */
    private function check_finished(): check {
        global $DB;
        $open = $DB->count_records_select(
            'quiz_attempts',
            'quiz = ? AND preview = 0 AND state IN (?, ?, ?)',
            [$this->access->quiz->id, quiz_attempt::IN_PROGRESS, quiz_attempt::OVERDUE, quiz_attempt::SUBMITTED]
        );
        if ($open) {
            return new check(check::BLOCK, 'finished', $open, $this->report('overview'));
        }
        $done = $this->count_finished();
        return $done ? new check(check::OK, 'finished', $done) : new check(check::BLOCK, 'nobody', null, $this->report('overview'));
    }

    /**
     * Every answer needs a mark.
     *
     * @return check|null
     */
    private function check_marked(): ?check {
        global $DB;
        $missing = $DB->count_records_select(
            'quiz_attempts',
            'quiz = ? AND preview = 0 AND state = ? AND sumgrades IS NULL',
            [$this->access->quiz->id, quiz_attempt::FINISHED]
        );
        if ($missing) {
            return new check(check::BLOCK, 'marked', $missing, $this->report('grading'));
        }
        return $this->count_finished() ? new check(check::OK, 'marked') : null;
    }

    /**
     * Number of exams handed in.
     *
     * @return int
     */
    private function count_finished(): int {
        global $DB;
        return $DB->count_records(
            'quiz_attempts',
            ['quiz' => $this->access->quiz->id, 'preview' => 0, 'state' => quiz_attempt::FINISHED]
        );
    }

    /**
     * Two students may have had different versions of a question.
     *
     * @return check|null
     */
    private function check_versions(): ?check {
        global $DB;
        $count = $DB->count_records_sql(
            'SELECT COUNT(1)
               FROM (SELECT v.questionbankentryid
                       FROM {quiz_attempts} a
                       JOIN {question_attempts} qa ON qa.questionusageid = a.uniqueid
                       JOIN {question_versions} v ON v.questionid = qa.questionid
                      WHERE a.quiz = ? AND a.preview = 0
                   GROUP BY v.questionbankentryid
                     HAVING COUNT(DISTINCT v.questionid) > 1) entries',
            [$this->access->quiz->id]
        );
        return $count ? new check(check::WARN, 'versions', $count) : null;
    }

    /**
     * Students without an exam get no message and have nothing to look at.
     *
     * @return check|null
     */
    private function check_absent(): ?check {
        global $DB;
        [$sql, $params] = get_enrolled_sql($this->access->context(), 'local/examreview:review', 0, true);
        $count = $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM ($sql) e
              WHERE NOT EXISTS (SELECT 1 FROM {quiz_attempts} a
                                 WHERE a.userid = e.id AND a.quiz = :quiz AND a.preview = 0 AND a.state = :state)",
            $params + ['quiz' => $this->access->quiz->id, 'state' => quiz_attempt::FINISHED]
        );
        return $count ? new check(check::WARN, 'absent', $count) : null;
    }

    /**
     * A hidden or locked grade changes what students see and whether a new mark arrives.
     *
     * @return check|null
     */
    private function check_gradebook(): ?check {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch([
            'itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $this->access->quiz->id, 'itemnumber' => 0,
            'courseid' => $this->access->course->id,
        ]);
        $link = new \moodle_url('/grade/edit/tree/index.php', ['id' => $this->access->course->id]);
        if ($item && $item->is_hidden()) {
            return new check(check::WARN, 'hidden', null, $link);
        }
        return $item && $item->is_locked() ? new check(check::WARN, 'locked', null, $link) : null;
    }

    /**
     * A learning review shows only what the quiz allows, so the quiz has to allow something.
     *
     * @return check
     */
    private function check_learning_options(): check {
        $quiz = $this->access->quiz;
        $when = $this->access->get_review()->get_int('startwhen')
            ? display_options::LATER_WHILE_OPEN : display_options::AFTER_CLOSE;
        $options = display_options::make_from_quiz($quiz, $when);
        $enough = $options->attempt && ($options->correctness || $options->marks >= display_options::MARK_AND_MAX);
        return $enough ? new check(check::OK, 'options') : new check(check::BLOCK, 'options', null, $this->quiz_settings());
    }
}
