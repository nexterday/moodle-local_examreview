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
 * Tests of the check, publishing and messages.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Tests of the way from a draft to messages for students.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_examreview\local\readiness
 * @covers     \local_examreview\local\check
 * @covers     \local_examreview\local\publisher
 * @covers     \local_examreview\local\notifier
 * @covers     \local_examreview\task\notify
 * @covers     \local_examreview\task\remind
 * @covers     \local_examreview\task\daily
 */
#[\PHPUnit\Framework\Attributes\CoversClass(readiness::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(check::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(publisher::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(notifier::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\task\notify::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\task\remind::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\task\daily::class)]
final class publish_test extends \advanced_testcase {
    /** @var \stdClass the exam */
    private \stdClass $exam;

    /** @var \stdClass a student who has written it */
    private \stdClass $student;

    /** @var \local_examreview_generator test data generator of the plugin */
    private \local_examreview_generator $generator;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_examreview');
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_examreview');
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Forces & <fields>']);
        $this->exam = $this->generator->create_exam([], ['name' => 'Exam A & B'], $course);
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student', ['lang' => 'en']);
        $this->generator->create_attempt($this->exam, (int) $this->student->id);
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
     * Names of the results on one level.
     *
     * @param string $level one of the constants of the class check
     * @return string[]
     */
    private function checks(string $level): array {
        $checks = (new readiness($this->access()))->get_checks();
        foreach ($checks as $check) {
            $this->assertStringNotContainsString('[[', $check->get_text());
        }
        $names = array_map(fn($check) => $check->name, array_filter($checks, fn($check) => $check->level === $level));
        sort($names);
        return array_values($names);
    }

    /**
     * A draft with good dates.
     *
     * @return review
     */
    private function draft(): review {
        $now = util::now();
        $settings = ['timeopen' => $now + 3600, 'timeclose' => $now + 7200, 'place' => 'F 30 & G'];
        return publisher::save($this->access(), $settings, null);
    }

    /**
     * Each obstacle is found, and gone once it is solved.
     */
    public function test_checks(): void {
        global $DB;
        publisher::save($this->access(), [], null);
        $this->assertSame(['dates'], $this->checks(check::BLOCK));
        $this->draft();
        $this->assertSame([], $this->checks(check::BLOCK));
        $this->assertSame(['dates', 'door', 'finished', 'marked'], $this->checks(check::OK));

        $DB->set_field('quiz', 'reviewattempt', 0x11110, ['id' => $this->exam->quiz->id]);
        $DB->set_field('quiz', 'reviewrightanswer', 0x00010, ['id' => $this->exam->quiz->id]);
        $this->assertSame(['door'], $this->checks(check::BLOCK));
        readiness::close_door($this->access());
        $quiz = $DB->get_record('quiz', ['id' => $this->exam->quiz->id]);
        $this->assertSame([0x10000, 0], [(int) $quiz->reviewattempt, (int) $quiz->reviewrightanswer]);

        $this->assertSame(['deciders'], $this->checks(check::WARN));
        $this->getDataGenerator()->create_and_enrol($this->exam->course, 'editingteacher');
        $absent = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $this->assertSame(['absent'], $this->checks(check::WARN));
        $quizzes = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $this->setUser($absent);
        $DB->set_field('quiz', 'timeclose', 0, ['id' => $this->exam->quiz->id]);
        $running = $quizzes->create_attempt($this->exam->quiz->id, $absent->id);
        $this->setAdminUser();
        $this->assertSame(['finished'], $this->checks(check::BLOCK));
        $this->assertSame(['absent', 'noend'], $this->checks(check::WARN));
        $DB->set_field('quiz_attempts', 'state', 'finished', ['id' => $running->id]);
        $this->assertSame(['marked'], $this->checks(check::BLOCK));
    }

    /**
     * Publishing twice sends one message, and the names arrive as they were written.
     */
    public function test_publish_once(): void {
        global $DB;
        $this->draft();
        $old = $this->access();
        publisher::publish($old);
        publisher::publish($old);
        $sink = $this->redirectMessages();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($this->student->id, $messages[0]->useridto);
        $this->assertSame('You can look at your exam: Exam A & B', $messages[0]->subject);
        $this->assertStringContainsString('F 30 & G', $messages[0]->fullmessage);
        $this->assertStringContainsString('F 30 &amp; G', $messages[0]->fullmessagehtml);
        $this->assertSame(1, $DB->count_records('local_examreview_log', ['action' => 'published']));
    }

    /**
     * New dates reach the students with the old ones, other changes do not.
     */
    public function test_changed_dates(): void {
        $this->draft();
        publisher::publish($this->access());
        $sink = $this->redirectMessages();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $sink->clear();
        publisher::save($this->access(), ['showgeneral' => 0], null);
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $this->assertCount(0, $sink->get_messages());
        $end = util::now() + 9000;
        publisher::save($this->access(), ['timeclose' => $end], null);
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $text = $sink->get_messages()[0]->fullmessage;
        $this->assertStringContainsString('New end: ' . util::date($end), $text);
        $this->assertStringNotContainsString('New start', $text);
    }

    /**
     * Back to a draft works until somebody has looked at an exam.
     */
    public function test_withdraw(): void {
        $this->draft();
        publisher::publish($this->access());
        publisher::withdraw($this->access());
        $this->assertFalse($this->access()->get_review()->is_published());
        $sink = $this->redirectMessages();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $this->assertSame(['withdrawn'], array_map(
            fn($message) => str_contains($message->subject, 'no longer count') ? 'withdrawn' : $message->subject,
            $sink->get_messages()
        ), 'The message about publishing is dropped, because it is no longer true.');
        publisher::publish($this->access());
        $attempt = current($this->access()->get_attempts((int) $this->student->id));
        visit::note($this->access(), (int) $attempt->id, (int) $this->student->id);
        $this->expectExceptionMessage(get_string('error_used', 'local_examreview'));
        publisher::withdraw($this->access());
    }

    /**
     * A review that is not ready cannot be published by a prepared request either.
     */
    public function test_publish_needs_checks(): void {
        publisher::save($this->access(), [], null);
        $this->expectExceptionMessage(get_string('error_notready', 'local_examreview'));
        publisher::publish($this->access());
    }

    /**
     * A student cannot publish.
     */
    public function test_publish_needs_right(): void {
        $this->draft();
        $this->setUser($this->student);
        $this->expectException(\required_capability_exception::class);
        publisher::publish($this->access());
    }

    /**
     * Everybody who has not looked yet is reminded once, a day before the own end.
     */
    public function test_reminder(): void {
        $now = util::now();
        $review = $this->generator->create_review(['quizid' => $this->exam->quiz->id, 'timeclose' => $now + 30 * HOURSECS]);
        $early = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $seen = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $this->generator->create_attempt($this->exam, (int) $early->id);
        $attempt = $this->generator->create_attempt($this->exam, (int) $seen->id);
        visit::note($this->access(), (int) $attempt->get_attemptid(), (int) $seen->id);
        $own = (object) ['userid' => $early->id, 'timeopen' => $now - 9, 'timeclose' => $now + 3600];
        window_service::save($this->access(), $own);
        $sink = $this->redirectMessages();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $sink->clear();

        $remind = function () use ($sink) {
            (new \local_examreview\task\remind())->execute();
            $this->runAdhocTasks(\local_examreview\task\notify::class);
            $people = array_map(fn($message) => (int) $message->useridto, $sink->get_messages());
            $sink->clear();
            return $people;
        };
        $this->assertSame([(int) $early->id], $remind());
        $this->assertSame([], $remind());
        review_repository::set($review, ['timeclose' => $now + 20 * HOURSECS, 'remindersent' => $now + 10 * HOURSECS]);
        $this->assertSame([(int) $this->student->id], $remind());
    }

    /**
     * The person who has published is told once when the quiz is opened again.
     */
    public function test_open_door_is_reported(): void {
        global $DB;
        $teacher = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'editingteacher');
        $this->generator->create_review(['quizid' => $this->exam->quiz->id, 'publishedby' => $teacher->id]);
        $sink = $this->redirectMessages();
        $task = new \local_examreview\task\daily();
        $task->execute();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $this->assertCount(0, $sink->get_messages());
        $DB->set_field('quiz', 'reviewattempt', 0x00010, ['id' => $this->exam->quiz->id]);
        $task->execute();
        $task->execute();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $this->assertSame([(int) $teacher->id], array_map(fn($message) => (int) $message->useridto, $sink->get_messages()));
    }

    /**
     * The settings of the quiz create, change and remove a draft, and keep what is set on the own page.
     */
    public function test_quiz_form(): void {
        $now = util::now();
        $save = fn(array $data) => local_examreview_coursemodule_edit_post_actions(
            (object) ($data + ['modulename' => 'quiz', 'coursemodule' => $this->exam->cm->id]),
            $this->exam->course
        );
        $save([]);
        $this->assertNull($this->access()->review);
        $save(['examreview_mode' => 'formal', 'examreview_timeopen' => $now + 10, 'examreview_timeclose' => $now + 20]);
        publisher::save($this->access(), ['place' => 'Room A'], null);
        $save(['examreview_mode' => 'formal', 'examreview_timeopen' => $now + 11, 'examreview_timeclose' => $now + 20]);
        $review = $this->access()->get_review();
        $this->assertSame(['Room A', $now + 11], [$review->record->place, $review->get_int('timeopen')]);
        $save(['examreview_mode' => '']);
        $this->assertNull($this->access()->review);
    }
}
