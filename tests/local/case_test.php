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
 * Tests of objections.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Tests of what students can do with objections.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_examreview\local\case_service
 * @covers     \local_examreview\external\save_draft
 * @covers     \local_examreview\output\case_panel
 * @covers     \local_examreview\output\cases_page
 */
#[\PHPUnit\Framework\Attributes\CoversClass(case_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\external\save_draft::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\output\case_panel::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\output\cases_page::class)]
final class case_test extends \advanced_testcase {
    /** @var \stdClass the exam */
    private \stdClass $exam;

    /** @var \local_examreview_generator test data generator of the plugin */
    private \local_examreview_generator $generator;

    /** @var \stdClass a student who has written the exam */
    private \stdClass $student;

    /** @var int the attempt of this student */
    private int $attemptid;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_examreview');
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_examreview');
        $this->exam = $this->generator->create_exam();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $this->attemptid = (int) $this->generator->create_attempt($this->exam, (int) $this->student->id)->get_attemptid();
    }

    /**
     * Rights and review as a new request would load them.
     *
     * @return access
     */
    private function access(): access {
        return access::from_cm((int) $this->exam->cm->id);
    }

    /**
     * Publishes the review and logs the student in.
     *
     * @param array $settings settings of the review
     */
    private function open(array $settings = []): void {
        $this->generator->create_review(['quizid' => $this->exam->quiz->id] + $settings);
        $this->setUser($this->student);
    }

    /**
     * Runs something that has to be refused.
     *
     * @param string $code expected error
     * @param callable $work what to run
     */
    private function assert_refused(string $code, callable $work): void {
        try {
            $work();
            $this->fail("Expected the error $code.");
        } catch (\moodle_exception $e) {
            $this->assertSame($code, $e->errorcode);
        }
    }

    /**
     * From the first letters to the receipt.
     */
    public function test_way_of_an_objection(): void {
        global $DB;
        $this->open();
        $access = $this->access();
        $revision = case_service::save_draft($access, $this->attemptid, 1, '', 'In the book it says p<0.05', 0);
        $this->assertSame(1, $revision);
        $text = 'In the book it says p<0.05 & more';
        $revision = case_service::save_draft($access, $this->attemptid, 1, 'wrongmark', $text, $revision);
        $this->assertSame(2, $revision);
        $case = case_service::submit($access, $this->attemptid, 1, 'wrongmark', $text);
        $this->assertSame(case_service::SUBMITTED, $case->state);
        $this->assertSame((int) $this->exam->questions[1]->id, (int) $case->questionid);
        $this->assertMatchesRegularExpression('/^\d+-\d+$/', $case->receipt);
        $this->assertSame(1, $DB->count_records('local_examreview_case'));
        $this->assertSame($text, $DB->get_field('local_examreview_entry', 'text', []));

        $sink = $this->redirectMessages();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        [$message] = $sink->get_messages();
        $this->assertSame('caseupdate', $message->eventtype);
        $this->assertStringContainsString($case->receipt, $message->fullmessage);
        $this->assertStringNotContainsString('p<0.05', $message->fullmessage);
    }

    /**
     * A button pressed twice makes one case, one message and one row in the record.
     */
    public function test_sent_twice(): void {
        global $DB;
        $this->open();
        $events = $this->redirectEvents();
        $first = case_service::submit($this->access(), $this->attemptid, 1, 'other', 'Text');
        $second = case_service::submit($this->access(), $this->attemptid, 1, 'other', "Text\r\n");
        $this->assertSame((int) $first->id, (int) $second->id);
        $sent = array_filter($events->get_events(), fn($event) => $event instanceof \local_examreview\event\case_submitted);
        $this->assertCount(1, $sent);
        $this->assertSame(1, $DB->count_records('local_examreview_log', ['action' => 'objected']));
        $data = [$this->access(), $this->attemptid, 1];
        $this->assert_refused('error_alreadysent', fn() => case_service::submit(...[...$data, 'other', 'New']));
        $this->assert_refused('error_alreadysent', fn() => case_service::save_draft(...[...$data, '', 'x', 1]));
    }

    /**
     * Two tabs: the older text does not replace the newer one. An emptied draft leaves nothing behind.
     */
    public function test_drafts(): void {
        global $DB;
        $this->open();
        $access = $this->access();
        case_service::save_draft($access, $this->attemptid, 1, '', 'first', 0);
        $this->assert_refused('error_othertab', fn() => case_service::save_draft($access, $this->attemptid, 1, '', 'other tab', 0));
        $this->assertSame(0, case_service::save_draft($access, $this->attemptid, 1, '', '  ', 1));
        $this->assertSame(0, $DB->count_records('local_examreview_case') + $DB->count_records('local_examreview_entry'));
        $this->assert_refused('error_textlong', fn() => case_service::save_draft(
            $access,
            $this->attemptid,
            1,
            '',
            str_repeat('a', 5001),
            0
        ));
        $this->mock_clock_with_frozen();
        $this->assert_refused('error_toooften', function () use ($access) {
            for ($i = 0; $i < 401; $i++) {
                case_service::save_draft($access, $this->attemptid, 2, '', "text $i", $i);
            }
        });
    }

    /**
     * Taking back works until somebody has started, and the text can be sent again.
     */
    public function test_take_back(): void {
        global $DB;
        $this->open();
        $case = case_service::submit($this->access(), $this->attemptid, 1, 'other', 'Text');
        case_service::withdraw($this->access(), $this->attemptid, 1);
        $this->assertSame('withdrawn', $DB->get_field('local_examreview_case', 'state', ['id' => $case->id]));
        $sink = $this->redirectMessages();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $this->assertCount(0, $sink->get_messages(), 'Nothing arrives about an objection that was taken back.');
        // The task has logged everybody out.
        $this->setUser($this->student);
        $again = case_service::submit($this->access(), $this->attemptid, 1, 'unclear', 'Better text');
        $this->assertSame((int) $case->id, (int) $again->id);
        $DB->set_field('local_examreview_case', 'state', case_service::INWORK, ['id' => $case->id]);
        $this->assert_refused('error_started', fn() => case_service::withdraw($this->access(), $this->attemptid, 1));
    }

    /**
     * The deadline counts to the second, also after the exam has left the screen, and own dates move it.
     */
    public function test_deadline(): void {
        $clock = $this->mock_clock_with_frozen();
        $now = $clock->time();
        $this->open(['timeopen' => $now - 100, 'timeclose' => $now + 10, 'timeobject' => $now + 20]);
        $clock->bump(20);
        $this->assertSame('late', $this->access()->get_status((int) $this->student->id)->code);
        case_service::save_draft($this->access(), $this->attemptid, 1, '', 'In the last second', 0);
        $clock->bump(1);
        $this->assert_refused('error_status', fn() => case_service::submit($this->access(), $this->attemptid, 1, 'other', 'Late'));
        $this->setAdminUser();
        window_service::save($this->access(), (object) [
            'userid' => $this->student->id, 'timeopen' => $now - 100, 'timeclose' => $now + 10, 'timeobject' => $now + 500,
        ]);
        $this->setUser($this->student);
        $case = case_service::submit($this->access(), $this->attemptid, 1, 'other', 'With own dates');
        $this->assertSame('submitted', $case->state);
    }

    /**
     * Attempts and questions of others, and questions that do not exist, are refused.
     */
    public function test_foreign_numbers(): void {
        $this->open();
        $this->assert_refused('error_noquestion', fn() => case_service::submit($this->access(), $this->attemptid, 9, 'other', 'x'));
        $this->assert_refused('error_noquestion', fn() => case_service::submit($this->access(), $this->attemptid, 0, 'other', 'x'));
        $this->assert_refused('error_reason', fn() => case_service::submit($this->access(), $this->attemptid, 1, 'total', 'x'));
        case_service::submit($this->access(), $this->attemptid, 1, 'other', 'x');
        $other = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $this->setUser($other);
        foreach (['submit', 'save_draft', 'withdraw'] as $method) {
            $more = ['submit' => ['other', 'x'], 'save_draft' => ['', 'x', 0], 'withdraw' => []][$method];
            $this->assert_refused(
                'error_noattempt',
                fn() => case_service::$method($this->access(), $this->attemptid, 1, ...$more)
            );
        }
    }

    /**
     * Objections to the whole exam, the limit for questions, and a review without objections.
     */
    public function test_settings(): void {
        global $DB;
        set_config('maxcases', 2, 'local_examreview');
        $this->open(['allowwhole' => 1]);
        $case = case_service::submit($this->access(), $this->attemptid, 0, 'total', 'The total is 12, not 11.');
        $this->assertSame(['whole', '0'], [$case->kind, (string) $case->questionid]);
        case_service::submit($this->access(), $this->attemptid, 1, 'other', 'x');
        $this->assert_refused('error_maxcases', fn() => case_service::submit($this->access(), $this->attemptid, 2, 'other', 'x'));
        $DB->set_field('local_examreview', 'allowobject', 0);
        $this->assert_refused('error_status', fn() => case_service::save_draft($this->access(), $this->attemptid, 2, '', 'x', 0));
    }

    /**
     * The web service checks login and right itself.
     */
    public function test_web_service(): void {
        $this->open();
        $cmid = (int) $this->exam->cm->id;
        $data = [$cmid, $this->attemptid, 1, 'other', 'Text', 0];
        $result = \local_examreview\external\save_draft::execute(...$data);
        $result = \core_external\external_api::clean_returnvalue(\local_examreview\external\save_draft::execute_returns(), $result);
        $this->assertSame(1, $result['revision']);
        $teacher = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'editingteacher');
        $this->setUser($teacher);
        $this->expectException(\required_capability_exception::class);
        \local_examreview\external\save_draft::execute(...$data);
    }

    /**
     * Texts are escaped once, and a decision that is not released looks like work in progress.
     */
    public function test_pages(): void {
        global $DB, $PAGE;
        $this->open();
        $PAGE->set_url('/local/examreview/cases.php');
        $case = case_service::submit($this->access(), $this->attemptid, 1, 'other', '<b>Ann</b> & p<0.05');
        $DB->set_field('local_examreview_case', 'state', case_service::DECIDED, ['id' => $case->id]);
        $access = $this->access();
        $cases = case_service::get_for_attempt($access->get_review(), $this->attemptid);
        $page = new \local_examreview\output\cases_page($access, $access->get_attempt($this->attemptid), $cases, 1);
        $output = $PAGE->get_renderer('core');
        $html = $output->render_from_template('local_examreview/cases', $page->export_for_template($output));
        $this->assertStringContainsString('&lt;b&gt;Ann&lt;/b&gt; &amp; p&lt;0.05', $html);
        $this->assertStringContainsString('Being worked on', $html);
        $this->assertStringNotContainsString('Decided', $html);
        $this->assertStringNotContainsString('value="withdraw"', $html);
    }

    /**
     * Sending and taking back in a loop would fill the record for ever.
     */
    public function test_too_often(): void {
        $this->open();
        $this->mock_clock_with_frozen();
        $this->assert_refused('error_toooften', function () {
            for ($number = 0; $number < 70; $number++) {
                case_service::submit($this->access(), $this->attemptid, 1, 'unclear', "Text $number");
                case_service::withdraw($this->access(), $this->attemptid, 1);
            }
        });
    }
}
