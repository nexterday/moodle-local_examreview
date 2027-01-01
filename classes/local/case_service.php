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
 * Objections of students.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

use mod_quiz\quiz_attempt;

/**
 * What a student can do with an objection: write it, send it, take it back.
 *
 * There is one case for each question of an attempt, and one for the whole exam with slot 0. Every change runs under a
 * lock for the attempt, so that two tabs, a double click, or staff who start at the same moment cannot disturb it.
 */
final class case_service {
    /** @var string Only the student knows about it. */
    public const DRAFT = 'draft';

    /** @var string Sent, and nobody has started. */
    public const SUBMITTED = 'submitted';

    /** @var string Somebody has started. */
    public const INWORK = 'inwork';

    /** @var string A decision is recommended, and somebody else has to confirm it. */
    public const RECOMMENDED = 'recommended';

    /** @var string Decided, and the student does not know yet. */
    public const DECIDED = 'decided';

    /** @var string The student knows the decision. */
    public const RELEASED = 'released';

    /** @var string Taken back by the student. */
    public const WITHDRAWN = 'withdrawn';

    /** @var string[] States in which the student can write. */
    public const WRITABLE = [self::DRAFT, self::WITHDRAWN];

    /** @var string[] Reasons for an objection to a question. */
    public const REASONS = ['wrongmark', 'unclear', 'moreright', 'addition', 'other'];

    /** @var string[] Reasons for an objection to the whole exam. */
    public const REASONS_WHOLE = ['total', 'conduct', 'other'];

    /** @var int Most drafts of one person in a minute. */
    private const DRAFTS = 40;

    /**
     * Reasons somebody can choose.
     *
     * @param int $slot the question, 0 for the whole exam
     * @return string[]
     */
    public static function get_reasons(int $slot): array {
        return $slot ? self::REASONS : self::REASONS_WHOLE;
    }

    /**
     * All cases of one attempt with the text of the student.
     *
     * @param review $review the review
     * @param int $attemptid the attempt
     * @return \stdClass[] rows of local_examreview_case with "text", by slot
     */
    public static function get_for_attempt(review $review, int $attemptid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT c.*, e.text
               FROM {local_examreview_case} c
          LEFT JOIN {local_examreview_entry} e ON e.caseid = c.id AND e.kind = 'objection'
              WHERE c.reviewid = ? AND c.attemptid = ?
           ORDER BY c.slot",
            [$review->get_id(), $attemptid]
        );
        return array_column($rows, null, 'slot');
    }

    /**
     * Saves what a student has typed so far. Staff never see it.
     *
     * @param access $access the quiz and its review
     * @param int $attemptid the attempt
     * @param int $slot the question, 0 for the whole exam
     * @param string $reason one of get_reasons(), or empty
     * @param string $text the text
     * @param int $revision revision the page knows, 0 when there was no case yet
     * @return int the new revision, 0 when nothing is stored
     */
    public static function save_draft(
        access $access,
        int $attemptid,
        int $slot,
        string $reason,
        string $text,
        int $revision
    ): int {
        global $USER;
        $attempt = self::require_attempt($access, $attemptid, $slot);
        $reason = in_array($reason, self::get_reasons($slot)) ? $reason : '';
        $text = util::clean_text($text, false);
        $cache = \core_cache\cache::make('local_examreview', 'counters');
        $key = 'draft' . $USER->id . 'm' . intdiv(util::now(), MINSECS);
        $count = (int) $cache->get($key);
        if ($count >= self::DRAFTS) {
            throw new \moodle_exception('error_busy', 'local_examreview');
        }
        $cache->set($key, $count + 1);
        return util::locked('attempt' . $attemptid, function () use ($access, $attempt, $slot, $reason, $text, $revision) {
            $case = self::get_for_attempt($access->get_review(), $attempt->get_attemptid())[$slot] ?? null;
            self::require_writable($case);
            if ($case && (int) $case->revision !== $revision) {
                throw new \moodle_exception('error_othertab', 'local_examreview');
            }
            if ($text === '' && $reason === '') {
                self::delete($case);
                return 0;
            }
            return (int) self::store($access, $attempt, $slot, $case, [
                'reason' => $reason, 'text' => $text, 'state' => self::DRAFT,
            ])->revision;
        });
    }

    /**
     * Sends an objection.
     *
     * @param access $access the quiz and its review
     * @param int $attemptid the attempt
     * @param int $slot the question, 0 for the whole exam
     * @param string $reason one of get_reasons()
     * @param string $text the text
     * @return \stdClass the case
     */
    public static function submit(access $access, int $attemptid, int $slot, string $reason, string $text): \stdClass {
        $attempt = self::require_attempt($access, $attemptid, $slot);
        if (!in_array($reason, self::get_reasons($slot))) {
            throw new \moodle_exception('error_reason', 'local_examreview');
        }
        $text = util::clean_text($text);
        $review = $access->get_review();
        $sent = false;
        $work = function () use ($access, $review, $attempt, $slot, $reason, $text, &$sent) {
            $cases = self::get_for_attempt($review, $attempt->get_attemptid());
            $case = $cases[$slot] ?? null;
            if ($case && $case->state === self::SUBMITTED && $case->reason === $reason && $case->text === $text) {
                // The button was pressed twice, or an answer of the server got lost.
                return $case;
            }
            self::require_writable($case);
            $open = array_filter($cases, fn($other) => !in_array($other->state, self::WRITABLE));
            $most = (int) get_config('local_examreview', 'maxcases');
            if ($most && count($open) >= $most) {
                throw new \moodle_exception('error_maxcases', 'local_examreview', '', $most);
            }
            $sent = true;
            return self::store($access, $attempt, $slot, $case, [
                'reason' => $reason, 'text' => $text, 'state' => self::SUBMITTED, 'timesubmitted' => util::now(),
            ]);
        };
        $case = util::locked('attempt' . $attemptid, $work);
        if ($sent) {
            self::note($access, $case, 'objected', \local_examreview\event\case_submitted::class);
            notifier::queue($review, 'received', ['userid' => (int) $case->userid, 'caseid' => (int) $case->id]);
        }
        return $case;
    }

    /**
     * Takes an objection back, as long as nobody has started to work on it.
     *
     * @param access $access the quiz and its review
     * @param int $attemptid the attempt
     * @param int $slot the question, 0 for the whole exam
     */
    public static function withdraw(access $access, int $attemptid, int $slot): void {
        self::require_own($access, $attemptid);
        $case = util::locked('attempt' . $attemptid, function () use ($access, $attemptid, $slot) {
            global $DB;
            $case = self::get_for_attempt($access->get_review(), $attemptid)[$slot] ?? null;
            if (!$case || $case->state !== self::SUBMITTED) {
                throw new \moodle_exception('error_started', 'local_examreview');
            }
            $DB->update_record('local_examreview_case', (object) [
                'id' => $case->id, 'state' => self::WITHDRAWN, 'revision' => $case->revision + 1, 'timemodified' => util::now(),
            ]);
            return $case;
        });
        self::note($access, $case, 'objectionwithdrawn', \local_examreview\event\case_withdrawn::class);
    }

    /**
     * Writes a case and its text.
     *
     * @param access $access the quiz and its review
     * @param quiz_attempt $attempt the attempt
     * @param int $slot the question
     * @param \stdClass|null $case the case so far
     * @param array $values reason, text, state, timesubmitted
     * @return \stdClass the case
     */
    private static function store(
        access $access,
        quiz_attempt $attempt,
        int $slot,
        ?\stdClass $case,
        array $values
    ): \stdClass {
        global $DB;
        $now = util::now();
        $review = $access->get_review();
        $row = (object) ($values + ['timemodified' => $now] + (array) ($case ?? [
            'reviewid' => $review->get_id(), 'quizid' => $review->get_quizid(), 'attemptid' => $attempt->get_attemptid(),
            'slot' => $slot, 'userid' => $attempt->get_userid(), 'kind' => $slot ? 'question' : 'whole', 'timecreated' => $now,
            'questionid' => $slot ? (int) $attempt->get_question_attempt($slot)->get_question_id() : 0, 'revision' => 0,
        ]));
        $row->revision++;
        util::transaction(function () use ($DB, $row, $now) {
            if (empty($row->id)) {
                $row->id = $DB->insert_record('local_examreview_case', $row);
            }
            $row->receipt = $row->reviewid . '-' . $row->id;
            $DB->update_record('local_examreview_case', $row);
            $entry = ['caseid' => $row->id, 'kind' => 'objection'];
            $known = $DB->get_field('local_examreview_entry', 'id', $entry);
            $entry += ['userid' => $row->userid, 'role' => 'student', 'text' => $row->text, 'timemodified' => $now];
            if ($known) {
                $DB->update_record('local_examreview_entry', (object) (['id' => $known] + $entry));
            } else {
                $DB->insert_record('local_examreview_entry', (object) ($entry + ['timecreated' => $now]));
            }
        });
        return $row;
    }

    /**
     * Deletes a draft the student has emptied.
     *
     * @param \stdClass|null $case the case
     */
    private static function delete(?\stdClass $case): void {
        global $DB;
        if ($case) {
            util::transaction(function () use ($DB, $case) {
                $DB->delete_records('local_examreview_entry', ['caseid' => $case->id]);
                $DB->delete_records('local_examreview_case', ['id' => $case->id]);
            });
        }
    }

    /**
     * Stops when the student cannot write any more.
     *
     * @param \stdClass|null $case the case
     */
    private static function require_writable(?\stdClass $case): void {
        if ($case && !in_array($case->state, self::WRITABLE)) {
            throw new \moodle_exception('error_alreadysent', 'local_examreview');
        }
    }

    /**
     * The attempt, if the present person has written it.
     *
     * @param access $access the quiz and its review
     * @param int $attemptid the attempt
     * @return quiz_attempt
     */
    private static function require_own(access $access, int $attemptid): quiz_attempt {
        global $USER;
        $attempt = $access->get_attempt($attemptid);
        if ((int) $attempt->get_userid() !== (int) $USER->id) {
            throw new \moodle_exception('error_noattempt', 'local_examreview');
        }
        return $attempt;
    }

    /**
     * The attempt, if the present person can object to this question now.
     *
     * @param access $access the quiz and its review
     * @param int $attemptid the attempt
     * @param int $slot the question, 0 for the whole exam
     * @return quiz_attempt
     */
    private static function require_attempt(access $access, int $attemptid, int $slot): quiz_attempt {
        $attempt = self::require_own($access, $attemptid);
        $reason = $access->get_object_block((int) $attempt->get_userid(), $attempt->get_attempt());
        if ($reason) {
            throw new \moodle_exception('error_status', 'local_examreview', '', $reason->get_title());
        }
        $exists = $slot ? in_array($slot, $attempt->get_slots()) && $attempt->is_real_question($slot)
            : $access->get_review()->is_on('allowwhole');
        if (!$exists) {
            throw new \moodle_exception('error_noquestion', 'local_examreview');
        }
        return $attempt;
    }

    /**
     * Writes the record and the event of a change.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $case the case
     * @param string $action name for the record
     * @param string $event class of the event
     */
    private static function note(access $access, \stdClass $case, string $action, string $event): void {
        record::add($access->get_review(), $action, [
            'relateduserid' => (int) $case->userid, 'caseid' => (int) $case->id, 'attemptid' => (int) $case->attemptid,
            'slot' => (int) $case->slot,
        ]);
        $event::create([
            'context' => $access->context(), 'objectid' => (int) $case->id, 'relateduserid' => (int) $case->userid,
        ])->trigger();
    }
}
