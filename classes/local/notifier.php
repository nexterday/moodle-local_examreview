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
 * Messages to students and staff.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Queues messages and sends them in portions.
 *
 * A page never waits for messages. Each one is written in the language and time zone of its reader, and rights and
 * dates are looked up when it is sent, not when it was queued.
 */
final class notifier {
    /** @var int People handled by one task. */
    private const PORTION = 200;

    /** @var string[] Messages that go to everybody who has written the exam. */
    private const TO_ALL = ['published', 'changed', 'withdrawn', 'corrected', 'uncorrected'];

    /** @var string[] Messages to staff, with the right the reader needs when they are sent. */
    private const TO_STAFF = [
        'door' => 'manage', 'retention' => 'manage', 'newcases' => 'viewcases', 'overdue' => 'viewcases',
        'questions' => 'viewcases',
    ];

    /**
     * Queues a message.
     *
     * @param review $review the review
     * @param string $kind what it is about; there are the strings "msg_<kind>_subject" and "msg_<kind>"
     * @param array $data more for the message, and "userid" when it goes to one person only
     */
    public static function queue(review $review, string $kind, array $data = []): void {
        $task = new \local_examreview\task\notify();
        $task->set_custom_data(['reviewid' => $review->get_id(), 'kind' => $kind, 'data' => (object) $data, 'after' => 0]);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Sends what a task has to send, and queues the rest.
     *
     * @param \stdClass $job custom data of the task
     */
    public static function run(\stdClass $job): void {
        global $DB;
        $record = $DB->get_record('local_examreview', ['id' => $job->reviewid]);
        if (!$record || !access::is_enabled()) {
            return;
        }
        $review = new review($record);
        // The task may run long after the click. What counts is the state of the review now.
        $expected = $job->kind === 'withdrawn' ? !$review->is_published() : $review->is_published();
        if (!$expected) {
            // Published and withdrawn again before the task ran.
            return;
        }
        $access = access::from_review($review);
        if (isset(self::TO_STAFF[$job->kind])) {
            self::send_staff($access, (int) $job->data->userid, $job->kind, $job->data);
            return;
        }
        if (!in_array($job->kind, self::TO_ALL)) {
            self::send($access, (int) $job->data->userid, $job->kind, $job->data);
            return;
        }
        $people = self::get_people($access, (int) $job->after, (int) ($job->data->correctionid ?? 0));
        foreach ($people as $userid) {
            self::send($access, $userid, $job->kind, $job->data);
        }
        if (count($people) === self::PORTION) {
            $next = new \local_examreview\task\notify();
            $next->set_custom_data(['after' => end($people)] + (array) $job);
            \core\task\manager::queue_adhoc_task($next);
        }
    }

    /**
     * People who have written the exam, in portions.
     *
     * @param access $access the quiz
     * @param int $after last person of the portion before
     * @param int $correctionid only those whose mark this correction has changed
     * @return int[]
     */
    private static function get_people(access $access, int $after, int $correctionid = 0): array {
        global $DB;
        if ($correctionid) {
            return array_map('intval', array_keys($DB->get_records_sql(
                "SELECT DISTINCT userid
                   FROM {local_examreview_correctionitem}
                  WHERE correctionid = ? AND state IN ('applied', 'undone') AND userid > ?
               ORDER BY userid",
                [$correctionid, $after],
                0,
                self::PORTION
            )));
        }
        return array_map('intval', array_keys($DB->get_records_sql(
            'SELECT DISTINCT userid
               FROM {quiz_attempts}
              WHERE quiz = ? AND preview = 0 AND state = ? AND userid > ?
           ORDER BY userid',
            [$access->quiz->id, \mod_quiz\quiz_attempt::FINISHED, $after],
            0,
            self::PORTION
        )));
    }

    /**
     * Sends one message to one student.
     *
     * @param access $access the quiz and its review
     * @param int $userid the student
     * @param string $kind what it is about
     * @param \stdClass|null $data more for the message
     */
    public static function send(access $access, int $userid, string $kind, ?\stdClass $data = null): void {
        $user = \core_user::get_user($userid);
        $allowed = $user && !$user->deleted && !$user->suspended && $access->is_active($userid)
            && has_capability('local/examreview:review', $access->context(), $user, false);
        if (!$allowed) {
            return;
        }
        if (in_array($kind, ['corrected', 'uncorrected']) && $access->is_grade_hidden($userid)) {
            // While the grade is hidden, even "this concerns your marks" says too much.
            return;
        }
        self::as_reader($user, $access, function () use ($access, $user, $userid, $kind, $data) {
            $names = self::get_names($access);
            if (!empty($data->caseid)) {
                self::send_case($access, $user, $kind, $names, (int) $data->caseid);
                return;
            }
            $lines = array_merge(
                [get_string('msg_' . $kind, 'local_examreview', $names)],
                self::get_lines($access, $userid, $kind, $data)
            );
            $url = new \moodle_url('/local/examreview/view.php', ['id' => $access->cm->id]);
            self::deliver($user, $kind, $names, $lines, $url, $access);
        });
    }

    /**
     * Sends a message about an objection to the student. It never holds the text, a mark or the decision.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $user the student
     * @param string $kind what it is about
     * @param \stdClass $names quiz and course
     * @param int $caseid the objection
     */
    private static function send_case(access $access, \stdClass $user, string $kind, \stdClass $names, int $caseid): void {
        global $DB;
        $find = ['id' => $caseid, 'userid' => $user->id, 'reviewid' => $access->get_review()->get_id()];
        $case = $DB->get_record('local_examreview_case', $find);
        if (!$case || in_array($case->state, case_service::WRITABLE)) {
            // Taken back before the message was sent.
            return;
        }
        $number = $case->slot ? $access->get_attempt((int) $case->attemptid)->get_question_number((int) $case->slot) : '';
        $lines = [
            get_string('msg_' . $kind, 'local_examreview', $names),
            $case->slot ? get_string('exam_question', 'local_examreview', $number) : get_string('wholeexam', 'local_examreview'),
            get_string('case_info', 'local_examreview', (object) [
                'receipt' => $case->receipt, 'time' => util::date((int) $case->timesubmitted),
            ]),
        ];
        $url = new \moodle_url('/local/examreview/cases.php', [
            'id' => $access->cm->id, 'attempt' => $case->attemptid, 'q' => $case->slot,
        ]);
        self::deliver($user, $kind, $names, $lines, $url, $access, 'caseupdate');
    }

    /**
     * Sends one message to somebody of the staff.
     *
     * @param access $access the quiz and its review
     * @param int $userid the person
     * @param string $kind what it is about
     * @param \stdClass $data "after" for the time from which objections count
     */
    public static function send_staff(access $access, int $userid, string $kind, \stdClass $data): void {
        $user = \core_user::get_user($userid);
        if (!$user || $user->deleted || $user->suspended || !$access->can(self::TO_STAFF[$kind], $userid)) {
            return;
        }
        self::as_reader($user, $access, function () use ($access, $user, $kind, $data) {
            $names = self::get_names($access);
            $page = 'setup';
            $names->date = util::date($access->get_review()->get_int('timedelete'));
            if (!in_array($kind, ['door', 'retention'])) {
                // Counted for the reader, so that nobody learns how many there are in other groups.
                $after = (int) ($data->after ?? 0);
                $states = $kind === 'newcases' ? [case_service::SUBMITTED] : case_list::OPEN;
                $asked = $kind === 'questions';
                $names->count = $asked ? class_service::count_waiting($access, $after) : case_list::count($access, $states, $after);
                $page = $asked ? 'classview' : 'desk';
                if (!$names->count) {
                    return;
                }
            }
            $url = new \moodle_url("/local/examreview/$page.php", ['id' => $access->cm->id]);
            $lines = [get_string('msg_' . $kind, 'local_examreview', $names)];
            self::deliver($user, $kind, $names, $lines, $url, $access, 'staffcases');
        });
    }

    /**
     * Runs something in the language and time zone of the reader.
     *
     * @param \stdClass $user the reader
     * @param access $access the quiz
     * @param callable $work the work
     */
    private static function as_reader(\stdClass $user, access $access, callable $work): void {
        \core\cron::setup_user($user, $access->course, !CLI_SCRIPT);
        try {
            $work();
        } finally {
            \core\cron::setup_user(null, null, !CLI_SCRIPT);
        }
    }

    /**
     * Names of the quiz and the course for the texts.
     *
     * @param access $access the quiz
     * @return \stdClass
     */
    private static function get_names(access $access): \stdClass {
        return (object) [
            'quiz' => util::name($access->quiz->name, $access->context()),
            'course' => util::name($access->course->fullname, \context_course::instance($access->course->id)),
        ];
    }

    /**
     * Lines of a message that depend on the reader.
     *
     * @param access $access the quiz and its review
     * @param int $userid the student
     * @param string $kind what it is about
     * @param \stdClass|null $data more for the message
     * @return string[] plain text
     */
    private static function get_lines(access $access, int $userid, string $kind, ?\stdClass $data): array {
        if (in_array($kind, ['withdrawn', 'corrected', 'uncorrected', 'answered'])) {
            return [];
        }
        $review = $access->get_review();
        $slot = $access->needs_booking($userid) ? slot_service::get_own($review, $userid) : null;
        if ($slot) {
            $lines = [get_string('msgline_slot', 'local_examreview', util::span((int) $slot->timestart, (int) $slot->timeend))];
            $room = (string) $slot->room !== '' ? (string) $slot->room : (string) $review->record->place;
            if ($room !== '') {
                $lines[] = get_string('msgline_place', 'local_examreview', $room);
            }
            return array_merge($lines, array_filter([(string) $review->record->instructions]));
        }
        $lines = $access->needs_booking($userid) ? [get_string('msgline_book', 'local_examreview')] : [];
        if (!empty($data->old)) {
            $lines = array_merge(self::get_changes($review, $data->old), $lines);
        }
        $window = $access->get_window($userid);
        $lines[] = get_string('msgline_window', 'local_examreview', util::span($window->timeopen, $window->timeclose));
        if ($review->is_on('allowobject')) {
            $lines[] = get_string('msgline_object', 'local_examreview', util::date($window->timeobject));
        }
        if ((string) $review->record->place !== '') {
            $lines[] = get_string('msgline_place', 'local_examreview', $review->record->place);
        }
        if ((string) $review->record->instructions !== '') {
            $lines[] = $review->record->instructions;
        }
        return $lines;
    }

    /**
     * What is different from the message before.
     *
     * @param review $review the review
     * @param \stdClass $old the dates as students knew them
     * @return string[]
     */
    private static function get_changes(review $review, \stdClass $old): array {
        $lines = [];
        $now = [
            'timeopen' => $review->get_int('timeopen'), 'timeclose' => $review->get_int('timeclose'),
            'timeobject' => $review->is_on('allowobject') ? $review->get_object_deadline() : 0,
        ];
        foreach ($now as $name => $time) {
            if ((int) $old->$name !== $time) {
                $change = (object) ['old' => util::date((int) $old->$name), 'new' => util::date($time)];
                $lines[] = get_string('msgchange_' . $name, 'local_examreview', $change);
            }
        }
        return $lines;
    }

    /**
     * Hands a message to Moodle.
     *
     * @param \stdClass $user the reader
     * @param string $kind what it is about
     * @param \stdClass $names quiz and course
     * @param string[] $lines paragraphs, plain text
     * @param \moodle_url $url the page to open
     * @param access $access the quiz
     * @param string $provider name of the message provider
     */
    private static function deliver(
        \stdClass $user,
        string $kind,
        \stdClass $names,
        array $lines,
        \moodle_url $url,
        access $access,
        string $provider = 'reviewinfo'
    ): void {
        $message = new \core\message\message();
        $message->component = 'local_examreview';
        $message->name = $provider;
        $message->courseid = $access->course->id;
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = get_string('msg_' . $kind . '_subject', 'local_examreview', $names);
        $message->fullmessage = implode("\n\n", $lines) . "\n\n" . $url->out(false);
        $message->fullmessageformat = FORMAT_PLAIN;
        $link = \html_writer::link($url, get_string('msg_open', 'local_examreview'));
        $message->fullmessagehtml = '<p>' . implode('</p><p>', array_map([util::class, 'text_html'], $lines)) . "</p><p>$link</p>";
        $message->smallmessage = $message->subject;
        $message->notification = 1;
        $message->contexturl = $url->out(false);
        $message->contexturlname = $names->quiz;
        message_send($message);
    }
}
