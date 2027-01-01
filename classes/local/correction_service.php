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
 * Corrects one faulty question for everybody.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

use mod_quiz\quiz_attempt;

/**
 * Plans a correction, writes it in portions and takes it back.
 *
 * The plan is stored before the first mark is changed: who, from which mark, to which mark. Each row is written once,
 * and only while the mark is still the one of the plan. So a task that was interrupted can simply go on, and nothing
 * somebody has changed by hand in the meantime is overwritten. A correction never takes marks away.
 */
final class correction_service {
    /** @var string[] Full marks for all, full marks for some answers, or some points more for all. */
    public const KINDS = ['full', 'answers', 'points'];

    /** @var int Attempts of one task. */
    public const PORTION = 50;

    /** @var int Different answers to choose from. */
    public const MOST_ANSWERS = 50;

    /**
     * Stops when the present person cannot correct a question for everybody, which includes all groups.
     *
     * @param access $access the quiz and its review
     */
    public static function require_right(access $access): void {
        $access->require('correctall');
        if ($access->get_groups() !== null) {
            throw new \required_capability_exception(
                $access->context(),
                'moodle/site:accessallgroups',
                'nopermissions',
                ''
            );
        }
    }

    /**
     * Whether the present person can correct a question for everybody.
     *
     * @param access $access the quiz and its review
     * @return bool
     */
    public static function can(access $access): bool {
        return $access->can('correctall') && $access->get_groups() === null;
    }

    /**
     * Answers to one question, or to all, of everybody the present person may see.
     *
     * @param access $access the quiz and its review
     * @param int|null $entryid question of the question bank
     * @return \stdClass[] rows with attemptid, userid, slot, entryid, questionname, answer, mark (null without one), maxmark
     */
    public static function get_answers(access $access, ?int $entryid = null): array {
        global $DB;
        $where = $entryid ? ' AND v.questionbankentryid = :entryid' : '';
        [$people, $params] = $access->get_people_sql('a.userid');
        $rows = $DB->get_records_sql(
            "SELECT qa.id, a.id AS attemptid, a.userid, qa.slot, v.questionbankentryid AS entryid, q.name AS questionname,
                    qa.responsesummary AS answer, qa.maxmark, s.fraction
               FROM {quiz_attempts} a
               JOIN {question_attempts} qa ON qa.questionusageid = a.uniqueid
               JOIN {question} q ON q.id = qa.questionid
               JOIN {question_versions} v ON v.questionid = q.id
               JOIN {question_attempt_steps} s ON s.questionattemptid = qa.id
                AND s.sequencenumber = (SELECT MAX(l.sequencenumber)
                                          FROM {question_attempt_steps} l
                                         WHERE l.questionattemptid = qa.id)
              WHERE a.quiz = :quizid AND a.preview = 0 AND a.state = :finished AND qa.maxmark > 0 AND $people$where
           ORDER BY qa.slot, qa.id",
            ['quizid' => $access->quiz->id, 'finished' => quiz_attempt::FINISHED, 'entryid' => $entryid] + $params
        );
        foreach ($rows as $row) {
            $row->maxmark = (float) $row->maxmark;
            $row->mark = $row->fraction === null ? null : $row->fraction * $row->maxmark;
            $row->answer = (string) $row->answer;
        }
        return $rows;
    }

    /**
     * Different answers with their number, the most frequent first. Each is named by a hash, because answers can be long.
     *
     * @param \stdClass[] $rows rows of get_answers()
     * @return \stdClass[] hash => answer, count, full (how many have full marks)
     */
    public static function group_answers(array $rows): array {
        $groups = [];
        foreach ($rows as $row) {
            $hash = sha1($row->answer);
            $groups[$hash] ??= (object) ['answer' => $row->answer, 'count' => 0, 'full' => 0];
            $groups[$hash]->count++;
            $groups[$hash]->full += (float) $row->mark >= $row->maxmark - mark_writer::TINY ? 1 : 0;
        }
        uasort($groups, fn($a, $b) => $b->count <=> $a->count);
        return array_slice($groups, 0, self::MOST_ANSWERS, true);
    }

    /**
     * Checks what was entered.
     *
     * @param \stdClass $data kind, answers (hashes), points, reason
     * @return \stdClass the same, clean
     */
    public static function check(\stdClass $data): \stdClass {
        $clean = (object) ['kind' => $data->kind, 'answers' => [], 'points' => 0.0];
        if (!in_array($data->kind, self::KINDS)) {
            throw new \moodle_exception('error_correctkind', 'local_examreview');
        }
        if ($data->kind === 'answers') {
            $clean->answers = array_values(array_unique(array_filter($data->answers, 'is_string')));
            if (!$clean->answers) {
                throw new \moodle_exception('error_correctanswers', 'local_examreview');
            }
        }
        if ($data->kind === 'points') {
            $clean->points = round((float) $data->points, 5);
            if ($clean->points <= 0) {
                throw new \moodle_exception('error_correctpoints', 'local_examreview');
            }
        }
        $clean->reason = util::clean_text((string) $data->reason);
        return $clean;
    }

    /**
     * Calculates what a correction would change, without changing anything.
     *
     * @param access $access the quiz and its review
     * @param int $entryid question of the question bank
     * @param \stdClass $data result of check()
     * @return \stdClass items (rows with markafter), all (number of answers), grades (number of grades that rise),
     *     pass (number of people who pass only then), key (changes when the plan does)
     */
    public static function plan(access $access, int $entryid, \stdClass $data): \stdClass {
        $rows = self::get_answers($access, $entryid);
        $before = $data->kind === 'points' ? self::get_attempts_with_points($access, $entryid) : [];
        $items = [];
        foreach ($rows as $row) {
            // A zero below means no change: only marks that go up are taken over, so nobody can lose anything here.
            $after = match ($data->kind) {
                'full' => $row->maxmark,
                'answers' => in_array(sha1($row->answer), $data->answers, true) ? $row->maxmark : 0.0,
                'points' => isset($before[$row->attemptid]) ? 0.0 : min($row->maxmark, (float) $row->mark + $data->points),
            };
            if ($after > (float) $row->mark + mark_writer::TINY) {
                $row->markafter = round($after, 7);
                $items[] = $row;
            }
        }
        $plan = self::compare_grades($access, $items);
        $plan->items = $items;
        $plan->all = count($rows);
        // What was confirmed has to be what is carried out. If a mark changes after the preview, the key no longer fits.
        $plan->key = sha1(json_encode([$data, array_map(fn($row) => [$row->id, $row->mark, $row->markafter], $items)]));
        return $plan;
    }

    /**
     * Attempts that have got points for this question already. They do not get them twice.
     *
     * @param access $access the quiz and its review
     * @param int $entryid question of the question bank
     * @return array by attempt
     */
    private static function get_attempts_with_points(access $access, int $entryid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT DISTINCT i.attemptid
               FROM {local_examreview_correctionitem} i
               JOIN {local_examreview_correction} c ON c.id = i.correctionid
              WHERE c.reviewid = ? AND c.entryid = ? AND c.kind = 'points' AND i.state IN ('applied', 'kept')",
            [$access->get_review()->get_id(), $entryid]
        );
    }

    /**
     * How many grades a plan would raise, and who passes then.
     *
     * @param access $access the quiz and its review
     * @param \stdClass[] $items changes
     * @return \stdClass grades, pass, haspass
     */
    private static function compare_grades(access $access, array $items): \stdClass {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        // Every attempt counts, not only the corrected ones: the grade may be the best or the average of several.
        $more = [];
        foreach ($items as $item) {
            $more[$item->attemptid] = ($more[$item->attemptid] ?? 0.0) + $item->markafter - (float) $item->mark;
        }
        $old = $new = [];
        $find = ['quiz' => $access->quiz->id, 'preview' => 0, 'state' => quiz_attempt::FINISHED];
        foreach ($DB->get_records('quiz_attempts', $find, 'userid, attempt', 'id, userid, sumgrades') as $attempt) {
            $old[$attempt->userid][] = (float) $attempt->sumgrades;
            $new[$attempt->userid][] = (float) $attempt->sumgrades + ($more[$attempt->id] ?? 0.0);
        }
        $item = \grade_item::fetch([
            'itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $access->quiz->id, 'itemnumber' => 0,
            'courseid' => $access->course->id,
        ]);
        $pass = $item ? (float) $item->gradepass : 0.0;
        $result = (object) ['grades' => 0, 'pass' => 0, 'haspass' => $pass > 0];
        foreach ($old as $userid => $sums) {
            $before = self::get_grade($access->quiz, $sums);
            $after = self::get_grade($access->quiz, $new[$userid]);
            $result->grades += $after > $before + mark_writer::TINY ? 1 : 0;
            $result->pass += $pass > 0 && $before < $pass - mark_writer::TINY && $after >= $pass - mark_writer::TINY ? 1 : 0;
        }
        return $result;
    }

    /**
     * Grade of a student the way the quiz calculates it.
     *
     * @param \stdClass $quiz row of the quiz
     * @param float[] $sums totals of the attempts, the first attempt first
     * @return float
     */
    private static function get_grade(\stdClass $quiz, array $sums): float {
        $sum = match ((int) $quiz->grademethod) {
            QUIZ_GRADEAVERAGE => array_sum($sums) / count($sums),
            QUIZ_ATTEMPTFIRST => reset($sums),
            QUIZ_ATTEMPTLAST => end($sums),
            default => max($sums),
        };
        return (float) $quiz->sumgrades > 0 ? $sum * (float) $quiz->grade / (float) $quiz->sumgrades : 0.0;
    }

    /**
     * Stores the plan and starts the task.
     *
     * @param access $access the quiz and its review
     * @param int $entryid question of the question bank
     * @param \stdClass $data kind, answers, points, reason
     * @param string $key key of the plan the person has seen
     * @return int number of the correction, 0 when the plan is not the one that was seen
     */
    public static function start(access $access, int $entryid, \stdClass $data, string $key): int {
        self::require_right($access);
        $data = self::check($data);
        $started = util::locked('quiz' . $access->quiz->id, function () use ($access, $entryid, $data, $key) {
            global $DB, $USER;
            self::require_open($access);
            $reviewid = $access->get_review()->get_id();
            $running = $DB->get_records_select(
                'local_examreview_correction',
                "reviewid = ? AND state IN ('running', 'undoing')",
                [$reviewid]
            );
            if ($running) {
                $same = reset($running);
                $twice = (int) $same->usercreated === (int) $USER->id && $same->reason === $data->reason
                    && (int) $same->entryid === $entryid && $same->kind === $data->kind;
                if ($twice) {
                    return (int) $same->id;
                }
                throw new \moodle_exception('error_correctrunning', 'local_examreview');
            }
            mark_writer::require_unlocked($access, 0);
            $plan = self::plan($access, $entryid, $data);
            if (!$plan->items) {
                throw new \moodle_exception('error_correctnothing', 'local_examreview');
            }
            return $plan->key === $key ? self::store($access, $entryid, $data, $plan) : 0;
        });
        return $started;
    }

    /**
     * Stops when marks of this review can no longer change.
     *
     * @param access $access the quiz and its review
     */
    private static function require_open(access $access): void {
        // Read again under the lock: somebody may have sealed the review since this page was loaded.
        $review = review_repository::from_id($access->get_review()->get_id());
        if (!$review->is_formal() || !$review->is_published() || $review->is_final()) {
            throw new \moodle_exception('error_correctstate', 'local_examreview');
        }
    }

    /**
     * Writes the plan.
     *
     * @param access $access the quiz and its review
     * @param int $entryid question of the question bank
     * @param \stdClass $data result of check()
     * @param \stdClass $plan result of plan()
     * @return int number of the correction
     */
    private static function store(access $access, int $entryid, \stdClass $data, \stdClass $plan): int {
        global $DB, $USER;
        $now = util::now();
        $id = util::transaction(function () use ($DB, $USER, $access, $entryid, $data, $plan, $now) {
            $id = (int) $DB->insert_record('local_examreview_correction', (object) [
                'reviewid' => $access->get_review()->get_id(), 'entryid' => $entryid,
                'questionname' => reset($plan->items)->questionname, 'kind' => $data->kind, 'points' => $data->points,
                'answers' => $data->answers ? json_encode($data->answers) : null, 'reason' => $data->reason,
                'state' => 'running', 'total' => count($plan->items), 'usercreated' => (int) $USER->id,
                'timecreated' => $now, 'timemodified' => $now,
            ]);
            $DB->insert_records('local_examreview_correctionitem', array_map(fn($item) => (object) [
                'correctionid' => $id, 'attemptid' => $item->attemptid, 'userid' => $item->userid, 'slot' => $item->slot,
                'markbefore' => $item->mark, 'markafter' => $item->markafter, 'state' => 'planned', 'timemodified' => $now,
            ], $plan->items));
            // Queued in the same transaction. A correction without a task would say "Running" for ever.
            self::queue($access, $id, (int) $USER->id);
            return $id;
        });
        record::add($access->get_review(), 'correctionstarted', ['detail' => "$id: $data->kind, " . count($plan->items)]);
        return $id;
    }

    /**
     * Queues the next portion.
     *
     * @param access $access the quiz and its review
     * @param int $id the correction
     * @param int $userid who has started it
     */
    private static function queue(access $access, int $id, int $userid): void {
        $task = new \local_examreview\task\correct();
        $task->set_custom_data(['cmid' => (int) $access->cm->id, 'correctionid' => $id]);
        $task->set_userid($userid);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Starts taking a correction back. Marks that were changed since stay as they are.
     *
     * @param access $access the quiz and its review
     * @param int $id the correction
     */
    public static function undo(access $access, int $id): void {
        self::require_right($access);
        util::locked('quiz' . $access->quiz->id, function () use ($access, $id) {
            global $DB, $USER;
            self::require_open($access);
            $find = ['id' => $id, 'reviewid' => $access->get_review()->get_id()];
            $correction = $DB->get_record('local_examreview_correction', $find, '*', MUST_EXIST);
            if ($correction->state === 'undoing') {
                return;
            }
            $newer = $DB->record_exists_select(
                'local_examreview_correction',
                "reviewid = ? AND entryid = ? AND id > ? AND state <> 'undone'",
                [$correction->reviewid, $correction->entryid, $id]
            );
            if ($correction->state !== 'done' || $newer) {
                throw new \moodle_exception('error_correctundo', 'local_examreview');
            }
            mark_writer::require_unlocked($access, 0);
            $DB->update_record('local_examreview_correction', (object) [
                'id' => $id, 'state' => 'undoing', 'done' => 0, 'refused' => 0, 'timemodified' => util::now(), 'timefinished' => 0,
            ]);
            self::queue($access, $id, (int) $USER->id);
        });
    }

    /**
     * Writes one portion of a correction, or of taking it back.
     *
     * @param access $access the quiz and its review
     * @param int $id the correction
     */
    public static function run(access $access, int $id): void {
        global $DB, $USER;
        $find = ['id' => $id, 'reviewid' => $access->get_review()->get_id()];
        $correction = $DB->get_record('local_examreview_correction', $find);
        if (!$correction || !in_array($correction->state, ['running', 'undoing'])) {
            return;
        }
        $waiting = $correction->state === 'running' ? 'planned' : 'applied';
        $find = ['correctionid' => $id, 'state' => $waiting];
        $items = $DB->get_records('local_examreview_correctionitem', $find, 'id', '*', 0, self::PORTION);
        // Each mark is a step of its own. After a crash the next run finds exactly those that still wait.
        foreach ($items as $item) {
            util::locked('attempt' . $item->attemptid, fn() => self::write($access, $correction, (int) $item->id, $waiting));
        }
        self::count($correction);
        if ($DB->record_exists('local_examreview_correctionitem', $find)) {
            self::queue($access, $id, (int) $USER->id);
            return;
        }
        self::finish($access, $correction);
    }

    /**
     * Writes one mark. Runs under the lock of the attempt.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $correction the correction
     * @param int $itemid the row
     * @param string $waiting state of rows that are still to do
     */
    private static function write(access $access, \stdClass $correction, int $itemid, string $waiting): void {
        global $DB;
        $item = $DB->get_record('local_examreview_correctionitem', ['id' => $itemid]);
        if ($item->state !== $waiting) {
            return;
        }
        $forward = $waiting === 'planned';
        $low = $item->markbefore === null ? null : (float) $item->markbefore;
        $high = (float) $item->markafter;
        // An answer that was never given had no mark. Zero is the same total.
        [$from, $to] = $forward ? [$low, $high] : [$high, (float) $low];
        $result = ['id' => $itemid, 'state' => $forward ? 'applied' : 'undone', 'reason' => null, 'timemodified' => util::now()];
        try {
            util::transaction(function () use ($DB, $access, $item, $from, $to, $result) {
                mark_writer::change($access, (int) $item->attemptid, (int) $item->slot, $from, $to);
                $DB->update_record('local_examreview_correctionitem', (object) $result);
            });
        } catch (\moodle_exception $e) {
            if (!in_array($e->errorcode, mark_writer::REFUSALS)) {
                // Not about this mark but about the server. The task is tried again.
                throw $e;
            }
            $result = ['state' => $forward ? 'refused' : 'kept', 'reason' => $e->errorcode] + $result;
            $DB->update_record('local_examreview_correctionitem', (object) $result);
            return;
        }
        $data = ['relateduserid' => (int) $item->userid, 'attemptid' => (int) $item->attemptid, 'slot' => (int) $item->slot];
        $detail = util::plain_mark($from) . ' -> ' . util::plain_mark($to) . ", $correction->id";
        record::add($access->get_review(), 'markchanged', $data + ['detail' => $detail]);
        if ($forward) {
            desk_service::settle($access, $correction, $item);
        } else {
            desk_service::unsettle($access, $correction, $item);
        }
    }

    /**
     * Updates the numbers of a correction.
     *
     * @param \stdClass $correction the correction
     */
    private static function count(\stdClass $correction): void {
        global $DB;
        $states = $correction->state === 'running' ? ['applied', 'refused'] : ['undone', 'kept'];
        $count = fn($state) => $DB->count_records(
            'local_examreview_correctionitem',
            ['correctionid' => $correction->id, 'state' => $state]
        );
        $DB->update_record('local_examreview_correction', (object) [
            'id' => $correction->id, 'done' => $count($states[0]), 'refused' => $count($states[1]), 'timemodified' => util::now(),
        ]);
    }

    /**
     * Closes a correction: state, record, event and messages.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $correction the correction
     */
    private static function finish(access $access, \stdClass $correction): void {
        global $DB;
        $forward = $correction->state === 'running';
        $DB->update_record('local_examreview_correction', (object) [
            'id' => $correction->id, 'state' => $forward ? 'done' : 'undone', 'timefinished' => util::now(),
        ]);
        record::add($access->get_review(), $forward ? 'corrected' : 'correctionundone', ['detail' => (string) $correction->id]);
        $event = $forward ? \local_examreview\event\correction_applied::class : \local_examreview\event\correction_reverted::class;
        $event::create(['context' => $access->context(), 'objectid' => $correction->id])->trigger();
        notifier::queue($access->get_review(), $forward ? 'corrected' : 'uncorrected', ['correctionid' => (int) $correction->id]);
    }

    /**
     * Corrections of a review, the newest first.
     *
     * @param review $review the review
     * @return \stdClass[]
     */
    public static function get_all(review $review): array {
        global $DB;
        return $DB->get_records('local_examreview_correction', ['reviewid' => $review->get_id()], 'id DESC');
    }

    /**
     * The correction that holds for an answer now.
     *
     * @param review $review the review
     * @param int $attemptid the attempt
     * @param int $slot the question
     * @return \stdClass|null row with reason and timefinished
     */
    public static function get_for_answer(review $review, int $attemptid, int $slot): ?\stdClass {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT c.id, c.reason, c.timecreated
               FROM {local_examreview_correction} c
               JOIN {local_examreview_correctionitem} i ON i.correctionid = c.id
              WHERE c.reviewid = ? AND i.attemptid = ? AND i.slot = ? AND i.state IN ('applied', 'kept')
           ORDER BY c.id DESC",
            [$review->get_id(), $attemptid, $slot],
            0,
            1
        );
        return reset($rows) ?: null;
    }
}
