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
 * Writes a review from a backup.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Turns the rows of a backup file into a review.
 *
 * A backup file can come from anywhere and may have been edited. Every value is checked as if somebody had typed it: kinds
 * and states against the known ones, people and attempts against the restored quiz. A row that does not fit is left out.
 */
final class restorer {
    /** @var \stdClass[][] rows of the file by table */
    private array $rows = [];

    /** @var int number of the new review */
    private int $reviewid = 0;

    /** @var int[][] new numbers by table and old number */
    private array $new = [];

    /** @var \stdClass[] attempts of the quiz by number, with userid and uniqueid */
    private array $attempts = [];

    /** @var int[][] question by usage and slot */
    private array $questions = [];

    /**
     * Prepares the restore.
     *
     * @param \stdClass $quiz row of the restored quiz
     * @param \Closure $map gives the new number for "user", "group" or "quiz_attempt" and an old number, 0 for none
     * @param int $shift seconds the dates of the course have moved
     */
    public function __construct(
        /** @var \stdClass row of the restored quiz */
        private readonly \stdClass $quiz,
        /** @var \Closure gives the new number for an old one */
        private readonly \Closure $map,
        /** @var int seconds the dates of the course have moved */
        private readonly int $shift = 0
    ) {
    }

    /**
     * Writes the review.
     *
     * @param \stdClass[][] $rows rows of the file by table
     */
    public function run(array $rows): void {
        global $DB;
        if (review_repository::from_quiz((int) $this->quiz->id) || empty($rows['review'])) {
            return;
        }
        $this->rows = $rows;
        // A file without a record is not complete. Then only the settings are taken over, as a draft.
        $people = $this->load_attempts() && !empty($rows['log']);
        util::transaction(function () use ($DB, $rows, $people) {
            $this->reviewid = (int) $DB->insert_record('local_examreview', $this->get_review(reset($rows['review']), $people));
            $this->add_slots();
            $this->add_replies();
            if ($people) {
                $this->add_windows();
                $this->add_visits();
                $this->add_corrections();
                $this->add_cases();
                $this->add_practice();
            }
        });
        $review = room::ensure_code(review_repository::from_id($this->reviewid));
        if ($people) {
            record::import($review, $this->get_log());
        }
        record::add($review, 'restored');
    }

    /**
     * Loads the attempts that came with the quiz.
     *
     * @return bool whether there are any
     */
    private function load_attempts(): bool {
        global $DB;
        $this->attempts = $DB->get_records('quiz_attempts', ['quiz' => $this->quiz->id], '', 'id, userid, uniqueid');
        if ($this->attempts) {
            $rows = $DB->get_recordset_sql(
                'SELECT qa.id, qa.questionusageid, qa.slot, qa.questionid
                   FROM {question_attempts} qa
                   JOIN {quiz_attempts} a ON a.uniqueid = qa.questionusageid
                  WHERE a.quiz = ?',
                [$this->quiz->id]
            );
            foreach ($rows as $row) {
                $this->questions[$row->questionusageid][$row->slot] = (int) $row->questionid;
            }
            $rows->close();
        }
        return (bool) $this->attempts;
    }

    /**
     * Settings of the review. Only a complete review stays published; a copy without people starts as a draft.
     *
     * @param \stdClass $row row of the file
     * @param bool $people whether attempts and the record came along
     * @return \stdClass
     */
    private function get_review(\stdClass $row, bool $people): \stdClass {
        $blank = review_repository::blank($this->quiz)->record;
        $limits = ['showmarks' => 2, 'twoperson' => 2, 'maxminutes' => DAYMINS, 'tries' => 10, 'mingroup' => 1000];
        $texts = ['mode', 'networks', 'place', 'instructions', 'timeopen', 'timeclose', 'timeobject'];
        foreach (array_diff(review_repository::EDITABLE, $texts) as $name) {
            $value = (int) ($row->$name ?? $blank->$name);
            $blank->$name = max(0, min($limits[$name] ?? 1, $value));
        }
        $blank->tries = max(1, $blank->tries);
        $blank->mode = $this->pick($row->mode ?? '', review::MODES) ?? review::MODE_FORMAL;
        $networks = room::split_networks((string) ($row->networks ?? ''));
        $blank->networks = implode("\n", array_filter($networks, room::is_network(...)));
        $blank->place = self::text($row->place ?? '', 255);
        $blank->instructions = self::text($row->instructions ?? '');
        foreach (['timeopen', 'timeclose', 'timeobject'] as $name) {
            $blank->$name = $this->time($row->$name ?? 0);
        }
        $state = $this->pick($row->state ?? '', [review::PUBLISHED, review::FINAL]);
        if ($people && $state) {
            $blank->state = $state;
            $blank->timepublished = $this->time($row->timepublished ?? 0);
            $blank->publishedby = $this->staff($row->publishedby ?? null);
            $blank->timefinal = $state === review::FINAL ? $this->time($row->timefinal ?? 0) : 0;
            $blank->finalby = $state === review::FINAL ? $this->staff($row->finalby ?? null) : null;
            // Nobody gets a second reminder for dates that were announced on the other site.
            $blank->remindersent = util::now();
        }
        $blank->timecreated = $blank->timemodified = util::now();
        return $blank;
    }

    /**
     * A value that is one of the known ones.
     *
     * @param mixed $value value of the file
     * @param string[] $known known values
     * @return string|null
     */
    private function pick(mixed $value, array $known): ?string {
        return in_array((string) $value, $known, true) ? (string) $value : null;
    }

    /**
     * A text, cleaned and shortened.
     *
     * @param mixed $value value of the file
     * @param int $limit most letters
     * @return string
     */
    private static function text(mixed $value, int $limit = util::MAX_TEXT): string {
        return util::clean_text(\core_text::substr((string) $value, 0, $limit), false);
    }

    /**
     * A time, moved with the dates of the course.
     *
     * @param mixed $value value of the file
     * @return int
     */
    private function time(mixed $value): int {
        return (int) $value > 0 ? (int) $value + $this->shift : 0;
    }

    /**
     * Somebody of the staff.
     *
     * @param mixed $old number in the file
     * @return int|null null when there was nobody, 0 when the person did not come along
     */
    private function staff(mixed $old): ?int {
        return $old === null || $old === '' ? null : ((int) $old ? ($this->map)('user', (int) $old) : 0);
    }

    /**
     * Number of a student, 0 when the person did not come along.
     *
     * @param mixed $old number in the file
     * @return int
     */
    private function user(mixed $old): int {
        return (int) $old ? ($this->map)('user', (int) $old) : 0;
    }

    /**
     * The attempt of a row, if it belongs to the student of the row.
     *
     * @param \stdClass $row row with attemptid, userid and slot
     * @param bool $whole whether the slot may be 0
     * @return array|null attemptid, userid, slot, questionid
     */
    private function attempt(\stdClass $row, bool $whole = false): ?array {
        $id = ($this->map)('quiz_attempt', (int) $row->attemptid);
        $attempt = $this->attempts[$id] ?? null;
        if (!$attempt || (int) $attempt->userid !== $this->user($row->userid)) {
            return null;
        }
        $slot = (int) ($row->slot ?? 0);
        $question = $this->questions[$attempt->uniqueid][$slot] ?? 0;
        if (!$question && !($whole && $slot === 0)) {
            return null;
        }
        return ['attemptid' => $id, 'userid' => (int) $attempt->userid, 'slot' => $slot, 'questionid' => $question];
    }

    /**
     * Inserts a row and remembers its number.
     *
     * @param string $table short name of the table
     * @param \stdClass $old row of the file
     * @param array $values checked values
     * @return int
     */
    private function add(string $table, \stdClass $old, array $values): int {
        global $DB;
        $id = (int) $DB->insert_record('local_examreview_' . $table, (object) $values);
        $this->new[$table][(int) $old->id] = $id;
        return $id;
    }

    /**
     * Times in the room and who has booked them.
     */
    private function add_slots(): void {
        foreach ($this->rows['slot'] ?? [] as $row) {
            $this->add('slot', $row, [
                'reviewid' => $this->reviewid, 'timestart' => $this->time($row->timestart), 'timeend' => $this->time($row->timeend),
                'places' => max(1, min(10000, (int) $row->places)), 'room' => self::text($row->room, 255),
                'timecreated' => util::now(), 'timemodified' => util::now(),
            ]);
        }
        $seen = [];
        foreach ($this->rows['booking'] ?? [] as $row) {
            $userid = $this->user($row->userid);
            $slotid = $this->new['slot'][(int) $row->slotid] ?? 0;
            if ($userid && $slotid && !isset($seen[$userid])) {
                $seen[$userid] = true;
                $this->add('booking', $row, [
                    'slotid' => $slotid, 'reviewid' => $this->reviewid, 'userid' => $userid,
                    'timecreated' => (int) $row->timecreated,
                ]);
            }
        }
    }

    /**
     * Saved texts for answers.
     */
    private function add_replies(): void {
        foreach ($this->rows['reply'] ?? [] as $row) {
            $this->add('reply', $row, [
                'reviewid' => $this->reviewid, 'name' => self::text($row->name, 255), 'text' => self::text($row->text),
                'usermodified' => $this->staff($row->usermodified ?? 0) ?? 0, 'timemodified' => util::now(),
            ]);
        }
    }

    /**
     * Own dates of people and groups.
     */
    private function add_windows(): void {
        foreach ($this->rows['window'] ?? [] as $row) {
            $userid = $this->user($row->userid);
            $groupid = $userid || !(int) $row->groupid ? 0 : ($this->map)('group', (int) $row->groupid);
            if ($userid || $groupid) {
                $this->add('window', $row, [
                    'reviewid' => $this->reviewid, 'userid' => $userid ?: null, 'groupid' => $groupid ?: null,
                    'timeopen' => $this->time($row->timeopen), 'timeclose' => $this->time($row->timeclose),
                    'timeobject' => $this->time($row->timeobject),
                    'maxminutes' => max(0, min(DAYMINS, (int) $row->maxminutes)),
                    'reason' => self::text($row->reason, 255), 'usercreated' => $this->staff($row->usercreated) ?? 0,
                    'timecreated' => (int) $row->timecreated, 'timemodified' => (int) $row->timemodified,
                ]);
            }
        }
    }

    /**
     * Who has looked at an exam.
     */
    private function add_visits(): void {
        $seen = [];
        foreach ($this->rows['visit'] ?? [] as $row) {
            $attempt = $this->attempt($row, true);
            if (!$attempt || isset($seen[$attempt['attemptid']])) {
                continue;
            }
            $seen[$attempt['attemptid']] = true;
            $this->add('visit', $row, [
                'reviewid' => $this->reviewid, 'attemptid' => $attempt['attemptid'], 'userid' => $attempt['userid'],
                'timefirst' => (int) $row->timefirst, 'timelast' => (int) $row->timelast, 'seconds' => max(0, (int) $row->seconds),
                'views' => max(0, (int) $row->views), 'network' => self::text($row->network, 45), 'codetime' => 0,
            ]);
        }
    }

    /**
     * Corrections for everybody with their marks.
     */
    private function add_corrections(): void {
        global $DB;
        $items = [];
        foreach ($this->rows['correctionitem'] ?? [] as $row) {
            $attempt = $this->attempt($row);
            $state = $this->pick($row->state, ['applied', 'refused', 'undone', 'kept', 'planned']);
            if ($attempt && $state) {
                $items[(int) $row->correctionid][$attempt['attemptid'] . '-' . $attempt['slot']] = [$row, $attempt, $state];
            }
        }
        foreach ($this->rows['correction'] ?? [] as $row) {
            $own = $items[(int) $row->id] ?? [];
            $kind = $this->pick($row->kind, correction_service::KINDS);
            if (!$own || !$kind) {
                continue;
            }
            $entryid = (int) $DB->get_field('question_versions', 'questionbankentryid', [
                'questionid' => reset($own)[1]['questionid'],
            ]);
            $answers = json_decode((string) $row->answers, true);
            $id = $this->add('correction', $row, [
                'reviewid' => $this->reviewid, 'entryid' => $entryid, 'questionname' => self::text($row->questionname, 255),
                'kind' => $kind, 'points' => max(0, (float) $row->points),
                'answers' => json_encode(array_values(array_filter(is_array($answers) ? $answers : [], 'is_string'))),
                'reason' => self::text($row->reason), 'state' => $row->state === 'undone' ? 'undone' : 'done',
                'total' => count($own), 'done' => count(array_filter($own, fn($item) => in_array($item[2], ['applied', 'undone']))),
                'refused' => count(array_filter($own, fn($item) => !in_array($item[2], ['applied', 'undone']))),
                'usercreated' => $this->staff($row->usercreated) ?? 0, 'timecreated' => (int) $row->timecreated,
                'timemodified' => (int) $row->timemodified, 'timefinished' => (int) $row->timefinished,
            ]);
            foreach ($own as [$item, $attempt, $state]) {
                $this->add('correctionitem', $item, [
                    'correctionid' => $id, 'attemptid' => $attempt['attemptid'], 'userid' => $attempt['userid'],
                    'slot' => $attempt['slot'], 'markbefore' => self::mark($item->markbefore),
                    'markafter' => self::mark($item->markafter) ?? 0,
                    // A correction that was still at work does not go on here.
                    'state' => $state === 'planned' ? 'refused' : $state,
                    'reason' => $this->pick($item->reason ?? '', mark_writer::REFUSALS),
                    'timemodified' => (int) $item->timemodified,
                ]);
            }
        }
    }

    /**
     * A mark.
     *
     * @param mixed $value value of the file
     * @return float|null
     */
    private static function mark(mixed $value): ?float {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Objections with texts and decisions.
     */
    private function add_cases(): void {
        global $DB;
        $states = [
            case_service::DRAFT, case_service::SUBMITTED, case_service::INWORK, case_service::RECOMMENDED, case_service::DECIDED,
            case_service::RELEASED, case_service::WITHDRAWN,
        ];
        $seen = [];
        foreach ($this->rows['case'] ?? [] as $row) {
            $attempt = $this->attempt($row, true);
            $state = $this->pick($row->state, $states);
            $key = $attempt ? $attempt['attemptid'] . '-' . $attempt['slot'] : '';
            if (!$attempt || !$state || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $id = $this->add('case', $row, $attempt + [
                'reviewid' => $this->reviewid, 'quizid' => (int) $this->quiz->id, 'kind' => $attempt['slot'] ? 'question' : 'whole',
                'reason' => $this->pick($row->reason, case_service::get_reasons($attempt['slot'])) ?? 'other', 'state' => $state,
                'receipt' => '', 'assignedto' => $this->staff($row->assignedto) ?: null, 'lockuntil' => 0, 'revision' => 1,
                'overduesent' => (int) $row->overduesent, 'timecreated' => (int) $row->timecreated,
                'timesubmitted' => (int) $row->timesubmitted, 'timedecided' => (int) $row->timedecided,
                'timereleased' => (int) $row->timereleased, 'timemodified' => (int) $row->timemodified,
            ]);
            $DB->set_field('local_examreview_case', 'receipt', $this->reviewid . '-' . $id, ['id' => $id]);
        }
        foreach ($this->rows['entry'] ?? [] as $row) {
            if ($caseid = $this->new['case'][(int) $row->caseid] ?? 0) {
                $this->add('entry', $row, [
                    'caseid' => $caseid, 'userid' => $this->user($row->userid), 'role' => 'student', 'kind' => 'objection',
                    'text' => self::text($row->text), 'visible' => 1, 'timecreated' => (int) $row->timecreated,
                    'timemodified' => (int) $row->timemodified,
                ]);
            }
        }
        foreach ($this->rows['decision'] ?? [] as $row) {
            $caseid = $this->new['case'][(int) $row->caseid] ?? 0;
            $outcome = $this->pick($row->outcome, desk_service::OUTCOMES);
            if ($caseid && $outcome) {
                $this->add('decision', $row, [
                    'caseid' => $caseid, 'outcome' => $outcome, 'markbefore' => self::mark($row->markbefore),
                    'markafter' => self::mark($row->markafter), 'reason' => self::text($row->reason),
                    'note' => self::text($row->note) ?: null, 'recommendedby' => $this->staff($row->recommendedby),
                    'decidedby' => $this->staff($row->decidedby), 'timerecommended' => (int) $row->timerecommended,
                    'timedecided' => (int) $row->timedecided, 'released' => (int) $row->released ? 1 : 0,
                    'replacesid' => $this->new['decision'][(int) $row->replacesid] ?? null,
                    'correctionid' => $this->new['correction'][(int) $row->correctionid] ?? null,
                ]);
            }
        }
    }

    /**
     * Notes and questions of a learning review. The second tries themselves are not part of a backup.
     */
    private function add_practice(): void {
        foreach (['practice', 'question'] as $table) {
            $seen = [];
            foreach ($this->rows[$table] ?? [] as $row) {
                $attempt = $this->attempt($row);
                $key = $attempt ? $attempt['attemptid'] . '-' . $attempt['slot'] : '';
                if (!$attempt || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $this->add($table, $row, $attempt + ['reviewid' => $this->reviewid] + ($table === 'practice' ? [
                    'qubaid' => null, 'tries' => max(0, (int) $row->tries), 'solved' => (int) $row->solved ? 1 : 0,
                    'revealed' => (int) $row->revealed ? 1 : 0, 'cause' => $this->pick($row->cause, practice_service::CAUSES),
                    'note' => self::text($row->note) ?: null, 'aside' => (int) $row->aside ? 1 : 0,
                    'timecreated' => (int) $row->timecreated, 'timemodified' => (int) $row->timemodified,
                ] : [
                    'text' => self::text($row->text), 'answer' => self::text($row->answer) ?: null,
                    'answeredby' => $this->staff($row->answeredby), 'timecreated' => (int) $row->timecreated,
                    'timeanswered' => (int) $row->timeanswered,
                ]));
            }
        }
    }

    /**
     * Steps of the record with the new numbers.
     *
     * @return \stdClass[]
     */
    private function get_log(): array {
        $result = [];
        foreach ($this->rows['log'] ?? [] as $row) {
            $action = (string) $row->action;
            $known = preg_match('/^[a-z]{1,40}$/', $action)
                && get_string_manager()->string_exists("log_$action", 'local_examreview');
            if (!$known) {
                continue;
            }
            $attemptid = (int) $row->attemptid ? ($this->map)('quiz_attempt', (int) $row->attemptid) : 0;
            $result[] = (object) [
                'action' => $action, 'userid' => $this->staff($row->userid), 'relateduserid' => $this->staff($row->relateduserid),
                'caseid' => $this->new['case'][(int) $row->caseid] ?? null,
                'attemptid' => isset($this->attempts[$attemptid]) ? $attemptid : null,
                'slot' => $row->slot === null || $row->slot === '' ? null : (int) $row->slot,
                'detail' => $row->detail === null ? null : self::text($row->detail, 255), 'timecreated' => (int) $row->timecreated,
            ];
        }
        return $result;
    }
}
