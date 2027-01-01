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
 * Tests of learning reviews.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Tests of second tries, notes, questions and the figures of a class.
 *
 * @covers     \local_examreview\local\practice_service
 * @covers     \local_examreview\local\class_service
 * @covers     \local_examreview\output\practice_page
 * @covers     \local_examreview\output\class_page
 */
#[\PHPUnit\Framework\Attributes\CoversClass(practice_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(class_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\output\practice_page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\output\class_page::class)]
final class practice_test extends \advanced_testcase {
    /** @var \stdClass the practice test */
    private \stdClass $exam;

    /** @var \local_examreview_generator test data generator of the plugin */
    private \local_examreview_generator $generator;

    /** @var \stdClass a student with one wrong answer (slot 2) */
    private \stdClass $student;

    /** @var int the attempt of this student */
    private int $attemptid;

    #[\Override]
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_examreview');
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_examreview');
        $all = \mod_quiz\question\display_options::DURING | \mod_quiz\question\display_options::IMMEDIATELY_AFTER
            | \mod_quiz\question\display_options::LATER_WHILE_OPEN | \mod_quiz\question\display_options::AFTER_CLOSE;
        $fields = ['attempt', 'correctness', 'maxmarks', 'marks', 'specificfeedback', 'generalfeedback', 'rightanswer'];
        $this->exam = $this->generator->create_exam();
        $DB->update_record('quiz', (object) (['id' => $this->exam->quiz->id]
            + array_fill_keys(array_map(fn($name) => "review$name", $fields), $all)));
        [$this->exam->quiz, $this->exam->cm] = $this->generator->reload((int) $this->exam->quiz->id);
        $review = ['quizid' => $this->exam->quiz->id, 'mode' => 'learning', 'timeopen' => 0, 'timeclose' => 0];
        $this->generator->create_review($review);
        $this->student = $this->add_student();
    }

    /**
     * A student with an attempt: the first question is right, the short question has the answer "newt".
     *
     * @return \stdClass
     */
    private function add_student(): \stdClass {
        $student = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $attempt = $this->generator->create_attempt($this->exam, (int) $student->id, [1 => 'True', 2 => 'newt']);
        $this->attemptid ??= (int) $attempt->get_attemptid();
        return $student;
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
     * The review of a student, who is logged in with it.
     *
     * @param \stdClass|null $student the student, the first one when left out
     * @return practice_service
     */
    private function practice(?\stdClass $student = null): practice_service {
        $student ??= $this->student;
        $this->setUser($student);
        $access = $this->access();
        $attempts = $access->get_attempts((int) $student->id);
        return new practice_service($access, $access->get_attempt((int) reset($attempts)->id));
    }

    /**
     * Answers the try of the short question as a browser does.
     *
     * @param practice_service $practice the review
     * @param string $answer the answer
     * @return array what was sent
     */
    private function answer(practice_service $practice, string $answer): array {
        $usage = \question_engine::load_questions_usage_by_activity((int) $practice->get_questions()[2]->row->qubaid);
        $data = $usage->prepare_simulated_post_data([1 => ['answer' => $answer, '-submit' => 1]]);
        $practice->answer(2, $data);
        return $data;
    }

    /**
     * The page of a student as HTML.
     *
     * @param practice_service $practice the review
     * @param int $slot the question
     * @return string
     */
    private function page(practice_service $practice, int $slot = 2): string {
        global $PAGE;
        $PAGE->set_url('/local/examreview/practice.php', ['id' => $this->exam->cm->id]);
        $access = $this->access();
        $page = new \local_examreview\output\practice_page($access, $practice, new exam_view($access, $practice->attempt), $slot);
        $output = $PAGE->get_renderer('core');
        return $output->render_from_template('local_examreview/practice', $page->export_for_template($output));
    }

    /**
     * Wrong, then right: the solution appears only at the end, and the attempt in the quiz stays as it is.
     */
    public function test_try_until_right(): void {
        global $DB;
        $before = $DB->get_record('quiz_attempts', ['id' => $this->attemptid]);
        $practice = $this->practice();
        $questions = $practice->get_questions();
        $this->assertFalse($questions[1]->wrong);
        $this->assertTrue($questions[2]->open);
        $html = $this->page($practice);
        $this->assertStringContainsString('Try again', $html);
        $this->assertStringNotContainsString('frog', $html);

        $practice->start(2);
        $first = $practice->get_questions()[2]->row->qubaid;
        $practice->start(2);
        $this->assertSame($first, $practice->get_questions()[2]->row->qubaid, 'A second click goes on with the same try');
        $this->assertStringNotContainsString('frog', $this->page($practice));
        $data = $this->answer($practice, 'newt');
        $practice->answer(2, $data);
        $row = $practice->get_questions()[2]->row;
        $this->assertEquals([1, 0], [$row->tries, $row->solved], 'Sent twice, counted once');
        $this->assertStringNotContainsString('frog', $this->page($practice));

        $practice->start(2);
        $this->assertFalse($DB->record_exists('question_usages', ['id' => $first]), 'The old try is deleted');
        $this->answer($practice, 'frog');
        $question = $practice->get_questions()[2];
        $this->assertEquals([2, 1], [$question->row->tries, $question->row->solved]);
        $this->assertFalse($question->open);
        $this->assertStringContainsString('frog', $this->page($practice));
        $this->assertEquals($before, $DB->get_record('quiz_attempts', ['id' => $this->attemptid]));
    }

    /**
     * The number of tries is limited, and a right answer cannot be tried.
     */
    public function test_limit(): void {
        global $DB;
        $DB->set_field('local_examreview', 'tries', 1);
        $practice = $this->practice();
        $practice->start(2);
        $this->answer($practice, 'newt');
        foreach ([2, 1, 99] as $slot) {
            try {
                $practice->start($slot);
                $this->fail('No try expected for ' . $slot);
            } catch (\moodle_exception $e) {
                $this->assertSame('error_notry', $e->errorcode);
            }
        }
    }

    /**
     * "Show me" shows only what the quiz allows.
     */
    public function test_reveal_follows_quiz(): void {
        global $DB;
        $practice = $this->practice();
        $practice->reveal(2);
        $this->assertStringContainsString('The correct answer is: frog', $this->page($practice));
        $DB->set_field('quiz', 'reviewrightanswer', 0, ['id' => $this->exam->quiz->id]);
        $this->assertStringNotContainsString('The correct answer is', $this->page($this->practice()));
    }

    /**
     * When the review is closed: quiz still open, results hidden, grade hidden, plugin off.
     */
    public function test_when_it_opens(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $userid = (int) $this->student->id;
        $this->setUser($this->student);
        $status = function () use ($userid): string {
            $attempts = $this->access()->get_attempts($userid);
            return $this->access()->get_status($userid, reset($attempts))->code;
        };
        $this->assertSame('ok', $status());
        $DB->set_field('quiz', 'timeclose', time() + HOURSECS, ['id' => $this->exam->quiz->id]);
        $this->assertSame('practiceearly', $status());
        $DB->set_field('local_examreview', 'startwhen', 1);
        $this->assertSame('ok', $status());
        $DB->set_field('quiz', 'timeclose', 0, ['id' => $this->exam->quiz->id]);
        $item = \grade_item::fetch(['itemmodule' => 'quiz', 'iteminstance' => $this->exam->quiz->id]);
        $item->set_hidden(1);
        $this->assertSame('practiceoff', $status());
        $item->set_hidden(0);
        $this->assertSame('ok', $status());
        $DB->set_field('quiz', 'reviewcorrectness', 0, ['id' => $this->exam->quiz->id]);
        $DB->set_field('quiz', 'reviewmarks', 0, ['id' => $this->exam->quiz->id]);
        $this->assertSame('practiceoff', $status());
        set_config('enabled', 0, 'local_examreview');
        $this->assertSame('notpublished', $status());
    }

    /**
     * Notes belong to the student, and the teacher sees only counts from the minimum number of people on.
     */
    public function test_class_figures(): void {
        global $PAGE;
        set_config('mingroup', 3, 'local_examreview');
        $students = [$this->student, $this->add_student(), $this->add_student()];
        $teacher = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'editingteacher');
        foreach (array_slice($students, 0, 2) as $student) {
            $this->practice($student)->describe(2, 'misread', 'I mixed up mass & weight <b>again</b>');
        }
        $this->setUser($teacher);
        $view = class_service::get_view($this->access());
        $this->assertFalse($view->enough);
        $first = reset($view->questions);
        $this->assertSame([3, 3, []], [$first->answers, $first->missed, $first->causes]);

        $this->practice($students[2])->describe(2, 'nonsense', '');
        $this->practice($students[2])->describe(2, 'guessed', '');
        $this->setUser($teacher);
        $view = class_service::get_view($this->access());
        $this->assertTrue($view->enough);
        $this->assertEquals(['misread' => 2, 'guessed' => 1], reset($view->questions)->causes);
        $this->assertTrue($view->complete);
        $fourth = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $this->generator->create_attempt($this->exam, (int) $fourth->id, [1 => 'False', 2 => 'frog']);
        $this->practice($fourth)->describe(1, 'time', '');
        $this->setUser($teacher);
        $view = class_service::get_view($this->access());
        $this->assertFalse($view->complete);
        $causes = array_merge(...array_map(fn($question) => array_keys($question->causes), array_values($view->questions)));
        $this->assertNotContains('time', $causes, 'One person behind a question could be recognised.');
        $PAGE->set_url('/local/examreview/classview.php', ['id' => $this->exam->cm->id]);
        $output = $PAGE->get_renderer('core');
        $data = (new \local_examreview\output\class_page($this->access()))->export_for_template($output);
        $html = $output->render_from_template('local_examreview/class', $data);
        $this->assertStringContainsString('I misread it: 2', $html);
        $this->assertStringNotContainsString('mixed up', $html);
        $this->assertStringContainsString('&lt;b&gt;again', $this->page($this->practice()));
    }

    /**
     * One answer for everybody who has asked, without names, and only for the groups of the teacher.
     */
    public function test_ask_and_answer(): void {
        global $DB;
        $second = $this->add_student();
        $tutor = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'teacher');
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->exam->course->id]);
        groups_add_member($group, $tutor);
        groups_add_member($group, $this->student);
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->exam->cm->id]);
        rebuild_course_cache($this->exam->course->id, true);
        $this->practice()->ask(2, 'Why not a newt?');
        $this->practice()->ask(2, 'Why not a newt? p<0.05');
        $this->practice($second)->ask(2, 'What about toads?');
        $this->assertEquals(2, $DB->count_records('local_examreview_question'));
        $find = ['questionid' => $this->exam->questions[2]->id];
        $entryid = (int) $DB->get_field('question_versions', 'questionbankentryid', $find);

        $this->setUser($tutor);
        $asked = class_service::get_asked($this->access());
        $this->assertSame(['Why not a newt? p<0.05'], array_column($asked[$entryid], 'text'));
        $this->assertObjectNotHasProperty('userid', reset($asked[$entryid]));
        $this->assertSame(1, class_service::count_waiting($this->access()));
        $this->assertTrue($this->access()->can('answer'));
        $sink = $this->redirectMessages();
        $this->assertSame(1, class_service::answer($this->access(), $entryid, 'A newt has a tail.'));
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $messages = $sink->get_messages();
        $this->assertSame([$this->student->id], array_column($messages, 'useridto'));
        $this->assertStringNotContainsString('tail', $messages[0]->fullmessage);
        $this->assertStringContainsString('A newt has a tail.', $this->page($this->practice()));
        $this->assertStringNotContainsString('has a tail', $this->page($this->practice($second)));
        $this->expectExceptionMessage(get_string('error_answered', 'local_examreview'));
        $this->practice()->ask(2, 'And now?');
    }

    /**
     * Put aside and taken back.
     */
    public function test_aside(): void {
        $practice = $this->practice();
        $practice->put_aside(2, true);
        $this->assertFalse($practice->get_questions()[2]->open);
        $practice->put_aside(2, false);
        $this->assertTrue($practice->get_questions()[2]->open);
        $this->expectException(\moodle_exception::class);
        $practice->put_aside(1, true);
    }

    /**
     * Students cannot answer, and a deleted review takes the tries with it.
     */
    public function test_rights_and_deletion(): void {
        global $DB;
        $practice = $this->practice();
        $practice->start(2);
        $usage = $practice->get_questions()[2]->row->qubaid;
        life::delete_review($this->access()->get_review()->get_id());
        $this->assertFalse($DB->record_exists('question_usages', ['id' => $usage]));
        $this->generator->create_review(['quizid' => $this->exam->quiz->id, 'mode' => 'learning']);
        $this->setUser($this->student);
        $this->expectException(\required_capability_exception::class);
        class_service::answer($this->access(), 1, 'No');
    }
}
