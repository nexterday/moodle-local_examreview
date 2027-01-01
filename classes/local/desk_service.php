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
 * What staff do with an objection.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Takes a case, recommends, decides, releases and opens it again.
 *
 * Every step runs under the same lock as the steps of the student. A decision that was made is never edited. When it
 * was wrong, the case is opened again and gets another decision that names the one before.
 */
final class desk_service {
    /** @var string[] What can come out. */
    public const OUTCOMES = ['uphold', 'part', 'reject'];

    /** @var int One person is enough. */
    public const ONE = 0;

    /** @var int One recommends, somebody else decides. */
    public const TWO = 1;

    /** @var int Whoever has marked the answer does not decide. */
    public const NOT_MARKER = 2;

    /** @var int Seconds a case stays with somebody who does nothing. */
    public const HOLD = 600;

    /**
     * Somebody else who works on a case now.
     *
     * @param \stdClass $case the case
     * @return int 0 for nobody
     */
    public static function get_holder(\stdClass $case): int {
        global $USER;
        $busy = (int) $case->lockuntil > util::now() && (int) $case->assignedto !== (int) $USER->id;
        return $busy ? (int) $case->assignedto : 0;
    }

    /**
     * What the present person can do with a case.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case, with "recommendedby"
     * @return string decide, recommend, or empty for nothing
     */
    public static function get_step(access $access, \stdClass $case): string {
        global $USER;
        if (!in_array($case->state, case_list::OPEN) || $access->get_review()->is_final()) {
            return '';
        }
        $rule = $access->get_review()->get_int('twoperson');
        $recommended = $case->state === case_service::RECOMMENDED;
        $own = (int) $case->recommendedby === (int) $USER->id;
        if ($access->can('decide') && ($rule !== self::TWO || ($recommended && !$own)) && !self::is_marker($access, $case)) {
            return 'decide';
        }
        // A recommendation waits for somebody else. Its author can still change it.
        return ($access->can('answer') || $access->can('decide')) && (!$recommended || $own) ? 'recommend' : '';
    }

    /**
     * Whether the present person has marked the answer and must not decide.
     *
     * Decisions and corrections of this plugin are marks by hand as well. They do not count, or nobody could decide again
     * about a case that was opened once more.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case
     * @return bool
     */
    private static function is_marker(access $access, \stdClass $case): bool {
        global $DB, $USER;
        if ($access->get_review()->get_int('twoperson') !== self::NOT_MARKER || !$case->slot) {
            return false;
        }
        $userid = (int) $USER->id;
        $marks = mark_writer::get_marks_by($access->get_attempt((int) $case->attemptid), (int) $case->slot, $userid);
        if (!$marks) {
            return false;
        }
        $find = ['caseid' => $case->id, 'decidedby' => $userid, 'released' => 1];
        $own = $DB->get_fieldset('local_examreview_decision', 'markafter', $find);
        $items = $DB->get_records_sql(
            'SELECT i.id, i.markbefore, i.markafter
               FROM {local_examreview_correctionitem} i
               JOIN {local_examreview_correction} c ON c.id = i.correctionid
              WHERE i.attemptid = ? AND i.slot = ? AND c.usercreated = ?',
            [$case->attemptid, $case->slot, $userid]
        );
        foreach ($items as $item) {
            array_push($own, $item->markbefore, $item->markafter);
        }
        $known = fn(float $mark): bool => (bool) array_filter($own, fn($one) => abs((float) $one - $mark) <= mark_writer::TINY);
        return (bool) array_filter($marks, fn($mark) => !$known($mark));
    }

    /**
     * Takes a case for some minutes, so that nobody else works on it. From now on the student cannot take it back.
     *
     * @param access $access the quiz and its review
     * @param int $caseid the case
     * @return \stdClass the case as it is now
     */
    public static function hold(access $access, int $caseid): \stdClass {
        $access->require('viewcases');
        $case = case_list::get_one($access, $caseid);
        return util::locked('attempt' . $case->attemptid, function () use ($access, $caseid) {
            global $DB, $USER;
            $case = case_list::get_one($access, $caseid);
            if (self::get_step($access, $case) === '' || self::get_holder($case)) {
                return $case;
            }
            $started = $case->state === case_service::SUBMITTED;
            $case->assignedto = (int) $USER->id;
            $case->lockuntil = util::now() + self::HOLD;
            $case->state = $started ? case_service::INWORK : $case->state;
            $DB->update_record('local_examreview_case', (object) [
                'id' => $case->id, 'assignedto' => $case->assignedto, 'lockuntil' => $case->lockuntil, 'state' => $case->state,
            ]);
            if ($started) {
                self::note($access, $case, 'casestarted');
            }
            return $case;
        });
    }

    /**
     * Saves a recommendation or a decision, whatever the present person can give.
     *
     * @param access $access the quiz and its review
     * @param int $caseid the case
     * @param \stdClass $data outcome, mark (null for none), markbefore (the mark on the page), reason, note, revision
     * @return string what it was: recommend, second (a lower mark that needs a second person), decide, release
     */
    public static function save(access $access, int $caseid, \stdClass $data): string {
        $access->require('viewcases');
        $case = case_list::get_one($access, $caseid);
        $row = self::check($data, (bool) $case->slot);
        $work = fn() => self::save_locked($access, $caseid, $row, (int) $data->revision);
        [$case, $step, $changed] = util::locked('attempt' . $case->attemptid, $work);
        if ($step === 'same') {
            return 'decide';
        }
        self::note($access, $case, $step === 'decide' || $step === 'release' ? 'decided' : 'recommended', $row->outcome);
        if ($step === 'second') {
            notifier::queue($access->get_review(), 'lowering', ['userid' => (int) $case->userid, 'caseid' => (int) $case->id]);
        }
        if (in_array($step, ['decide', 'release'])) {
            self::trigger($access, $case, \local_examreview\event\case_decided::class);
        }
        if ($step === 'release') {
            self::tell_released($access, $case, $changed);
        }
        return $step;
    }

    /**
     * Checks what was entered.
     *
     * @param \stdClass $data outcome, mark, markbefore, reason, note
     * @param bool $hasmark whether the case belongs to a question
     * @return \stdClass row for local_examreview_decision
     */
    private static function check(\stdClass $data, bool $hasmark): \stdClass {
        if (!in_array($data->outcome, self::OUTCOMES)) {
            throw new \moodle_exception('error_outcome', 'local_examreview');
        }
        $row = (object) [
            'outcome' => $data->outcome, 'reason' => util::clean_text((string) $data->reason),
            'note' => util::clean_text((string) $data->note, false), 'markbefore' => null, 'markafter' => null,
        ];
        if ($hasmark) {
            $row->markbefore = $data->markbefore;
            $row->markafter = $data->outcome === 'reject' ? $data->markbefore : $data->mark;
            if ($row->markafter === null && $data->outcome !== 'reject') {
                throw new \moodle_exception('error_markmissing', 'local_examreview');
            }
        }
        return $row;
    }

    /**
     * The part of save() that needs the lock.
     *
     * @param access $access the quiz and its review
     * @param int $caseid the case
     * @param \stdClass $row row for local_examreview_decision
     * @param int $revision revision of the case on the page
     * @return array case, step, whether a mark was changed
     */
    private static function save_locked(access $access, int $caseid, \stdClass $row, int $revision): array {
        global $DB, $USER;
        $case = case_list::get_one($access, $caseid);
        $last = self::get_last($case);
        $mine = $last && in_array($case->state, case_list::DONE) && (int) $last->decidedby === (int) $USER->id;
        if ($mine && $last->outcome === $row->outcome && $last->reason === $row->reason) {
            // Sent twice.
            return [$case, 'same', false];
        }
        $holder = self::get_holder($case);
        if ($holder) {
            throw new \moodle_exception('error_held', 'local_examreview', '', fullname(\core_user::get_user($holder)));
        }
        $step = self::get_step($access, $case);
        if ($step === '' || (int) $case->revision !== $revision) {
            throw new \moodle_exception('error_casechanged', 'local_examreview');
        }
        $step = self::check_mark($access, $case, $row, $step);
        $now = util::now();
        $deciding = $step === 'decide';
        $row = (object) ((array) $row + ['caseid' => $case->id] + ($deciding
            ? ['decidedby' => (int) $USER->id, 'timedecided' => $now]
            : ['recommendedby' => (int) $USER->id, 'timerecommended' => $now]));
        $changed = util::transaction(function () use ($DB, $access, $case, $row, $last, $deciding, $now) {
            // A recommendation is a decision without a time. Deciding completes the same row, so both names stay together.
            $open = $DB->get_field('local_examreview_decision', 'id', ['caseid' => $case->id, 'timedecided' => 0]);
            if ($open) {
                $DB->update_record('local_examreview_decision', (object) ((array) $row + ['id' => $open]));
            } else {
                $row->replacesid = $last->id ?? null;
                $DB->insert_record('local_examreview_decision', $row);
            }
            $case->state = $deciding ? case_service::DECIDED : case_service::RECOMMENDED;
            $case->revision++;
            $DB->update_record('local_examreview_case', (object) [
                'id' => $case->id, 'state' => $case->state, 'revision' => $case->revision, 'lockuntil' => 0,
                'assignedto' => $case->assignedto, 'timedecided' => $deciding ? $now : 0, 'timemodified' => $now,
            ]);
            $atonce = $deciding && !$access->get_review()->is_on('holdrelease');
            return $atonce ? self::apply($access, $case) : false;
        });
        return [$case, $case->state === case_service::RELEASED ? 'release' : $step, $changed];
    }

    /**
     * Checks the new mark against the answer as it is now.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case
     * @param \stdClass $row markbefore and markafter
     * @param string $step what the person wants to do
     * @return string what it is: decide, recommend, or second for a lower mark that somebody else has to confirm
     */
    private static function check_mark(access $access, \stdClass $case, \stdClass $row, string $step): string {
        global $DB, $USER;
        if (!$case->slot) {
            return $step;
        }
        $attempt = $access->get_attempt((int) $case->attemptid);
        $present = $attempt->get_question_attempt((int) $case->slot)->get_mark();
        $moved = abs((float) $present - (float) $row->markbefore) > mark_writer::TINY;
        if ($moved || ($present === null) !== ($row->markbefore === null)) {
            throw new \moodle_exception('error_markchanged', 'local_examreview');
        }
        if ($row->markafter === null) {
            return $step;
        }
        [$lowest, $highest] = mark_writer::get_limits($attempt, (int) $case->slot);
        if ($row->markafter < $lowest - mark_writer::TINY || $row->markafter > $highest + mark_writer::TINY) {
            throw new \moodle_exception('error_markrange', 'local_examreview', '', (object) [
                'min' => util::mark($lowest, 5), 'max' => util::mark($highest, 5),
            ]);
        }
        if ($row->markafter >= (float) $row->markbefore - mark_writer::TINY) {
            return $step;
        }
        if (!self::can_lower($access)) {
            throw new \moodle_exception('error_lower', 'local_examreview');
        }
        // The student was told about the recommended mark. A mark below it would be news, so it needs a new round.
        $open = $DB->get_record('local_examreview_decision', ['caseid' => $case->id, 'timedecided' => 0]);
        $confirms = $open && (int) $open->recommendedby !== (int) $USER->id && $open->markafter !== null
            && $row->markafter >= (float) $open->markafter - mark_writer::TINY;
        return $step === 'decide' && $confirms ? 'decide' : 'second';
    }

    /**
     * Whether a mark can go down. The site and the review have to allow it.
     *
     * @param access $access the quiz and its review
     * @return bool
     */
    public static function can_lower(access $access): bool {
        return get_config('local_examreview', 'allowlower') && $access->get_review()->is_on('allowlower');
    }

    /**
     * The last decision that was made.
     *
     * @param \stdClass $case the case
     * @param bool $released only one the student knows
     * @return \stdClass|null row of local_examreview_decision
     */
    public static function get_last(\stdClass $case, bool $released = false): ?\stdClass {
        global $DB;
        $where = 'caseid = ? AND timedecided > 0' . ($released ? ' AND released = 1' : '');
        $rows = $DB->get_records_select('local_examreview_decision', $where, [$case->id], 'id DESC', '*', 0, 1);
        return reset($rows) ?: null;
    }

    /**
     * Writes the mark of a decision and makes it visible for the student. Runs in a transaction.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case
     * @return bool whether a mark was changed
     */
    private static function apply(access $access, \stdClass $case): bool {
        global $DB;
        $last = self::get_last($case);
        $changed = false;
        if ($case->slot && $last->markafter !== null) {
            $before = $last->markbefore === null ? null : (float) $last->markbefore;
            $mark = (float) $last->markafter;
            $changed = mark_writer::change($access, (int) $case->attemptid, (int) $case->slot, $before, $mark);
        }
        $case->state = case_service::RELEASED;
        $DB->set_field('local_examreview_decision', 'released', 1, ['id' => $last->id]);
        $DB->update_record('local_examreview_case', (object) [
            'id' => $case->id, 'state' => $case->state, 'timereleased' => util::now(), 'timemodified' => util::now(),
        ]);
        return $changed;
    }

    /**
     * Writes record, events and message after a release.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case
     * @param bool $changed whether a mark was changed
     */
    private static function tell_released(access $access, \stdClass $case, bool $changed): void {
        if ($changed) {
            $last = self::get_last($case);
            $detail = util::plain_mark($last->markbefore) . ' -> ' . util::plain_mark($last->markafter);
            self::note($access, $case, 'markchanged', $detail);
            $reviewid = $access->get_review()->get_id();
            self::trigger($access, $case, \local_examreview\event\mark_changed::class, $reviewid);
        }
        self::note($access, $case, 'released');
        self::trigger($access, $case, \local_examreview\event\decision_released::class);
        notifier::queue($access->get_review(), 'decided', ['userid' => (int) $case->userid, 'caseid' => (int) $case->id]);
    }

    /**
     * Queues the release of all decisions that were held back.
     *
     * @param access $access the quiz and its review
     */
    public static function release_all(access $access): void {
        global $USER;
        $access->require('decide');
        $task = new \local_examreview\task\release();
        $task->set_custom_data(['cmid' => (int) $access->cm->id]);
        $task->set_userid((int) $USER->id);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Releases one decision that was held back.
     *
     * When the mark was changed in the quiz in the meantime, or the gradebook is locked, the case goes back to the desk.
     *
     * @param access $access the quiz and its review
     * @param int $caseid the case
     * @return bool whether it was released
     */
    public static function release(access $access, int $caseid): bool {
        $case = case_list::get_one($access, $caseid);
        $done = util::locked('attempt' . $case->attemptid, function () use ($access, $caseid) {
            global $DB;
            $case = case_list::get_one($access, $caseid);
            if ($case->state !== case_service::DECIDED) {
                return null;
            }
            try {
                return [$case, util::transaction(fn() => self::apply($access, $case)), ''];
            } catch (\moodle_exception $e) {
                if (!in_array($e->errorcode, mark_writer::REFUSALS)) {
                    throw $e;
                }
                $case = case_list::get_one($access, $caseid);
                util::transaction(function () use ($DB, $case) {
                    // Without its time the decision is a recommendation again, and somebody has to look at the new mark.
                    $DB->set_field('local_examreview_decision', 'timedecided', 0, ['id' => self::get_last($case)->id]);
                    $DB->update_record('local_examreview_case', (object) [
                        'id' => $case->id, 'state' => case_service::INWORK, 'timedecided' => 0, 'timemodified' => util::now(),
                        'revision' => $case->revision + 1,
                    ]);
                });
                return [$case, false, $e->errorcode];
            }
        });
        if (!$done) {
            return false;
        }
        [$case, $changed, $error] = $done;
        if ($error) {
            self::note($access, $case, 'releaserefused', $error);
            return false;
        }
        self::tell_released($access, $case, $changed);
        return true;
    }

    /**
     * Opens a settled case again. The decision stays in the record, and the student still sees it until there is another.
     *
     * @param access $access the quiz and its review
     * @param int $caseid the case
     */
    public static function reopen(access $access, int $caseid): void {
        $access->require('decide');
        $case = case_list::get_one($access, $caseid);
        util::locked('attempt' . $case->attemptid, function () use ($access, $caseid) {
            // The same lock as in finish(), so that no case is opened while the review is being sealed.
            util::locked('quiz' . $access->quiz->id, function () use ($access, $caseid) {
                global $DB;
                $case = case_list::get_one($access, $caseid);
                $final = review_repository::from_id($access->get_review()->get_id())->is_final();
                if (!in_array($case->state, case_list::DONE) || $final) {
                    throw new \moodle_exception('error_casechanged', 'local_examreview');
                }
                $DB->update_record('local_examreview_case', (object) [
                    'id' => $case->id, 'state' => case_service::INWORK, 'timedecided' => 0, 'timemodified' => util::now(),
                    'revision' => $case->revision + 1, 'lockuntil' => 0,
                ]);
            });
        });
        self::note($access, $case, 'reopened');
    }

    /**
     * Answers the open objection to a mark that was raised for everybody. Runs under the lock of the attempt.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $correction row of local_examreview_correction
     * @param \stdClass $item row of local_examreview_correctionitem
     */
    public static function settle(access $access, \stdClass $correction, \stdClass $item): void {
        global $DB, $USER;
        $case = $DB->get_record('local_examreview_case', ['attemptid' => $item->attemptid, 'slot' => $item->slot]);
        if (!$case || !in_array($case->state, [...case_list::OPEN, case_service::DECIDED])) {
            return;
        }
        $attempt = $access->get_attempt((int) $item->attemptid);
        $full = $item->markafter >= $attempt->get_question_attempt((int) $item->slot)->get_max_mark() - mark_writer::TINY;
        $now = util::now();
        $last = self::get_last($case);
        util::transaction(function () use ($DB, $USER, $correction, $item, $case, $full, $now, $last) {
            // The correction answers the objection, so a recommendation that still waits has lost its purpose.
            $DB->delete_records('local_examreview_decision', ['caseid' => $case->id, 'timedecided' => 0]);
            $DB->insert_record('local_examreview_decision', (object) [
                'caseid' => $case->id, 'outcome' => $full ? 'uphold' : 'part', 'markbefore' => $item->markbefore,
                'markafter' => $item->markafter, 'reason' => $correction->reason, 'decidedby' => (int) $USER->id,
                'timedecided' => $now, 'released' => 1, 'correctionid' => $correction->id, 'replacesid' => $last->id ?? null,
            ]);
            $DB->update_record('local_examreview_case', (object) [
                'id' => $case->id, 'state' => case_service::RELEASED, 'revision' => $case->revision + 1, 'lockuntil' => 0,
                'timedecided' => $now, 'timereleased' => $now, 'timemodified' => $now,
            ]);
        });
        self::note($access, $case, 'decided', $full ? 'uphold' : 'part');
        self::note($access, $case, 'released');
        self::trigger($access, $case, \local_examreview\event\decision_released::class);
    }

    /**
     * Opens an objection again whose answer was a correction that is taken back.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $correction row of local_examreview_correction
     * @param \stdClass $item row of local_examreview_correctionitem
     */
    public static function unsettle(access $access, \stdClass $correction, \stdClass $item): void {
        global $DB;
        $find = ['attemptid' => $item->attemptid, 'slot' => $item->slot, 'state' => case_service::RELEASED];
        $case = $DB->get_record('local_examreview_case', $find);
        $last = $case ? self::get_last($case) : null;
        if (!$last || (int) $last->correctionid !== (int) $correction->id) {
            return;
        }
        $DB->update_record('local_examreview_case', (object) [
            'id' => $case->id, 'state' => case_service::INWORK, 'timedecided' => 0, 'timemodified' => util::now(),
            'revision' => $case->revision + 1,
        ]);
        self::note($access, $case, 'reopened');
    }

    /**
     * Seals the review. From then on nothing of it can be changed.
     *
     * @param access $access the quiz and its review
     */
    public static function finish(access $access): void {
        $access->require('manage');
        if ($access->get_groups() !== null) {
            // Sealing concerns everybody, also people this person cannot see.
            throw new \moodle_exception('error_finish', 'local_examreview');
        }
        util::locked('quiz' . $access->quiz->id, function () use ($access) {
            global $USER;
            $review = review_repository::from_id($access->get_review()->get_id());
            if (!self::is_over($review) || self::count_unsettled($review) || self::is_correcting($review)) {
                throw new \moodle_exception('error_finish', 'local_examreview');
            }
            review_repository::set($review, ['state' => review::FINAL, 'timefinal' => util::now(), 'finalby' => (int) $USER->id]);
        });
        record::add($access->get_review(), 'sealed');
    }

    /**
     * Whether nobody can look or object any more, also not with own dates or a booked time.
     *
     * @param review $review the review
     * @return bool
     */
    private static function is_over(review $review): bool {
        global $DB;
        $find = ['id' => $review->get_id(), 'now1' => util::now(), 'now2' => util::now()];
        return $review->get_state() === review::DECIDING
            && !$DB->record_exists_select(
                'local_examreview_window',
                'reviewid = :id AND (timeclose >= :now1 OR timeobject >= :now2)',
                $find
            )
            && !$DB->record_exists_sql(
                'SELECT 1
                   FROM {local_examreview_booking} b
                   JOIN {local_examreview_slot} s ON s.id = b.slotid
                  WHERE b.reviewid = ? AND s.timeend >= ?',
                [$review->get_id(), util::now()]
            );
    }

    /**
     * Whether the present person can seal the review now.
     *
     * @param access $access the quiz and its review
     * @return bool
     */
    public static function can_finish(access $access): bool {
        $review = $access->get_review();
        return $access->can('manage') && $access->get_groups() === null && self::is_over($review)
            && !self::count_unsettled($review) && !self::is_correcting($review);
    }

    /**
     * Whether a correction for everybody is at work.
     *
     * @param review $review the review
     * @return bool
     */
    public static function is_correcting(review $review): bool {
        global $DB;
        return $DB->record_exists_select(
            'local_examreview_correction',
            "reviewid = ? AND state IN ('running', 'undoing')",
            [$review->get_id()]
        );
    }

    /**
     * Cases that are not released yet, of all groups.
     *
     * @param review $review the review
     * @return int
     */
    public static function count_unsettled(review $review): int {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal([...case_list::OPEN, case_service::DECIDED]);
        $params[] = $review->get_id();
        return $DB->count_records_select('local_examreview_case', "state $in AND reviewid = ?", $params);
    }

    /**
     * Writes a row of the record.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case
     * @param string $action name for the record
     * @param string|null $detail more, never a text of a person
     */
    private static function note(access $access, \stdClass $case, string $action, ?string $detail = null): void {
        record::add($access->get_review(), $action, [
            'relateduserid' => (int) $case->userid, 'caseid' => (int) $case->id, 'attemptid' => (int) $case->attemptid,
            'slot' => (int) $case->slot, 'detail' => $detail,
        ]);
    }

    /**
     * Triggers an event about a case.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case
     * @param string $class class of the event
     * @param int|null $objectid number of the object, the case when left out
     */
    private static function trigger(access $access, \stdClass $case, string $class, ?int $objectid = null): void {
        $class::create([
            'context' => $access->context(), 'objectid' => $objectid ?? (int) $case->id, 'relateduserid' => (int) $case->userid,
        ])->trigger();
    }
}
