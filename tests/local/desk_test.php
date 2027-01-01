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
 * Tests of the desk.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Tests of what staff do with objections.
 *
 * @covers     \local_examreview\local\desk_service
 * @covers     \local_examreview\local\mark_writer
 * @covers     \local_examreview\local\case_list
 * @covers     \local_examreview\local\reply_service
 * @covers     \local_examreview\task\release
 * @covers     \local_examreview\task\daily
 * @covers     \local_examreview\external\hold_case
 * @covers     \local_examreview\output\desk_page
 * @covers     \local_examreview\output\case_page
 */
#[\PHPUnit\Framework\Attributes\CoversClass(desk_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(mark_writer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(case_list::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(reply_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\task\release::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\task\daily::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\external\hold_case::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\output\desk_page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\output\case_page::class)]
final class desk_test extends \advanced_testcase {
    /** @var \stdClass the exam */
    private \stdClass $exam;

    /** @var \local_examreview_generator test data generator of the plugin */
    private \local_examreview_generator $generator;

    /** @var \stdClass[] students with an attempt */
    private array $students = [];

    /** @var \stdClass[] two teachers */
    private array $teachers = [];

    /** @var \stdClass the first objection */
    private \stdClass $case;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_examreview');
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_examreview');
    }

    /**
     * An exam with objections to its first question, seen by the first teacher.
     *
     * @param array $settings settings of the review
     * @param int $count number of students
     * @param array $types question types of the exam
     * @param array|null $answers answers of everybody
     */
    private function prepare(array $settings = [], int $count = 1, array $types = [], ?array $answers = null): void {
        $this->exam = $this->generator->create_exam($types);
        $this->teachers = [
            $this->getDataGenerator()->create_and_enrol($this->exam->course, 'editingteacher'),
            $this->getDataGenerator()->create_and_enrol($this->exam->course, 'editingteacher'),
        ];
        $this->generator->create_review(['quizid' => $this->exam->quiz->id] + $settings);
        for ($number = 0; $number < $count; $number++) {
            $student = $this->getDataGenerator()->create_and_enrol($this->exam->course);
            $this->students[] = $student;
            $this->generator->create_attempt($this->exam, (int) $student->id, $answers ?? [1 => 'False', 2 => 'toad']);
            if ($types) {
                $this->mark_by_hand((int) $student->id, 0.25);
            }
            $case = $this->generator->create_objection(['quizid' => $this->exam->quiz->id, 'userid' => $student->id]);
            $this->case ??= $case;
        }
        $this->setUser($this->teachers[0]);
    }

    /**
     * Somebody marks the first answer in the quiz.
     *
     * @param int $userid the student
     * @param float $mark the mark
     */
    private function mark_by_hand(int $userid, float $mark): void {
        global $DB;
        $attempt = $DB->get_record('quiz_attempts', ['userid' => $userid, 'quiz' => $this->exam->quiz->id]);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->uniqueid);
        $usage->manual_grade(1, '', $mark, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($usage);
        $DB->set_field('quiz_attempts', 'sumgrades', $usage->get_total_mark(), ['id' => $attempt->id]);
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
     * Saves a decision about the first case the way the page does it.
     *
     * @param string $outcome uphold, part or reject
     * @param float|null $mark the new mark
     * @param array $more other values
     * @param int|null $caseid another case
     * @return string
     */
    private function decide(string $outcome, ?float $mark = null, array $more = [], ?int $caseid = null): string {
        global $DB;
        $case = $DB->get_record('local_examreview_case', ['id' => $caseid ?? $this->case->id]);
        return desk_service::save($this->access(), (int) $case->id, (object) ($more + [
            'outcome' => $outcome, 'mark' => $mark, 'markbefore' => $this->mark($case), 'reason' => 'It is the same force.',
            'note' => '', 'revision' => (int) $case->revision,
        ]));
    }

    /**
     * Present mark of the answer a case is about.
     *
     * @param \stdClass $case the case
     * @return float|null
     */
    private function mark(\stdClass $case): ?float {
        $mark = \mod_quiz\quiz_attempt::create((int) $case->attemptid)->get_question_attempt((int) $case->slot)->get_mark();
        return $mark === null ? null : (float) $mark;
    }

    /**
     * Grade in the gradebook.
     *
     * @param int $userid the student
     * @return float
     */
    private function grade(int $userid): float {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $grades = grade_get_grades($this->exam->course->id, 'mod', 'quiz', $this->exam->quiz->id, $userid);
        return (float) $grades->items[0]->grades[$userid]->grade;
    }

    /**
     * State of a case.
     *
     * @param int|null $caseid the case, the first when left out
     * @return string
     */
    private function state(?int $caseid = null): string {
        global $DB;
        return $DB->get_field('local_examreview_case', 'state', ['id' => $caseid ?? $this->case->id]);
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
     * Upheld: mark, total, gradebook, record, event and message.
     */
    public function test_uphold(): void {
        global $DB;
        $this->prepare();
        $before = $this->grade((int) $this->students[0]->id);
        $events = $this->redirectEvents();
        $this->assertSame('release', $this->decide('uphold', 1.0));
        $names = array_map(fn($event) => get_class($event), $events->get_events());
        $this->assertContains(\mod_quiz\event\question_manually_graded::class, $names);
        $this->assertContains(\local_examreview\event\mark_changed::class, $names);
        $this->assertContains(\local_examreview\event\decision_released::class, $names);
        $events->close();

        $this->assertSame(case_service::RELEASED, $this->state());
        $this->assertEqualsWithDelta(1.0, $this->mark($this->case), 0.0001);
        $this->assertEqualsWithDelta($before + 5, $this->grade((int) $this->students[0]->id), 0.0001);
        $row = $DB->get_record('local_examreview_log', ['action' => 'markchanged']);
        $this->assertSame('0 -> 1', $row->detail);

        // Pressed twice: nothing happens a second time.
        $this->assertSame('decide', $this->decide('uphold', 1.0));
        $this->assertSame(1, $DB->count_records('local_examreview_decision'));

        $sink = $this->redirectMessages();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $mine = array_values(array_filter(
            $sink->get_messages(),
            fn($message) => str_contains($message->subject, 'is decided')
        ));
        $this->assertCount(1, $mine);
        $this->assertSame((int) $this->students[0]->id, (int) $mine[0]->useridto);
        $this->assertStringNotContainsString('same force', $mine[0]->fullmessage);
    }

    /**
     * Rejected: no step in the attempt at all.
     */
    public function test_reject_changes_nothing(): void {
        $this->prepare();
        $id = (int) $this->case->attemptid;
        $steps = fn() => \mod_quiz\quiz_attempt::create($id)->get_question_attempt(1)->get_num_steps();
        $before = $steps();
        $this->assertSame('release', $this->decide('reject'));
        $this->assertSame($before, $steps());
    }

    /**
     * Marks that cannot be, missing reasons and old pages.
     */
    public function test_wrong_input(): void {
        $this->prepare();
        $this->assert_refused('error_markrange', fn() => $this->decide('uphold', 1.5));
        $this->assert_refused('error_markmissing', fn() => $this->decide('part'));
        $this->assert_refused('error_outcome', fn() => $this->decide('maybe', 1.0));
        $this->assert_refused('error_textmissing', fn() => $this->decide('uphold', 1.0, ['reason' => '  ']));
        $this->assert_refused('error_markchanged', fn() => $this->decide('uphold', 1.0, ['markbefore' => 0.5]));
        $this->assert_refused('error_casechanged', fn() => $this->decide('uphold', 1.0, ['revision' => 99]));
        $this->assertEqualsWithDelta(0.0, $this->mark($this->case), 0.0001);
        $this->assertSame(case_service::SUBMITTED, $this->state());
    }

    /**
     * A locked grade: nothing of the decision is saved.
     */
    public function test_locked_grade(): void {
        global $DB;
        // The transaction around each test would keep what has to be rolled back.
        $this->preventResetByRollback();
        $this->prepare();
        $quiz = $this->exam->quiz;
        $find = ['itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quiz->id, 'courseid' => $quiz->course];
        \grade_item::fetch($find)->set_locked(1);
        $this->assert_refused('error_gradelocked', fn() => $this->decide('uphold', 1.0));
        $this->assertSame(0, $DB->count_records('local_examreview_decision'));
        $this->assertEqualsWithDelta(0.0, $this->mark($this->case), 0.0001);
    }

    /**
     * The comment of the marker and its picture stay when the mark changes.
     */
    public function test_comment_and_files_stay(): void {
        $this->prepare([], 1, [['essay', 'plain']], [1 => 'A sketch']);
        $context = $this->exam->context;
        $draft = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($this->teachers[0]->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draft, 'filepath' => '/', 'filename' => 'sketch.png',
        ], 'picture');
        $url = \moodle_url::make_draftfile_url($draft, '/', 'sketch.png')->out(false);
        $attempt = \mod_quiz\quiz_attempt::create((int) $this->case->attemptid);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $text = '<p>See <img src="' . $url . '" alt="sketch"></p>';
        $comment = new \question_file_saver($draft, 'question', 'response_bf_comment', $text);
        $usage->manual_grade(1, $comment, 0.25, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($usage);

        $this->decide('uphold', 1.0);
        $answer = \mod_quiz\quiz_attempt::create((int) $this->case->attemptid)->get_question_attempt(1);
        [$text, , $step] = $answer->get_manual_comment();
        $this->assertStringContainsString('sketch.png', $text);
        $this->assertSame(1, substr_count($text, 'File hash'));
        $files = get_file_storage()->get_area_files(
            $context->id,
            'question',
            'response_bf_comment',
            $step->get_id(),
            'id',
            false
        );
        $this->assertCount(1, $files);
        $this->assertSame('picture', reset($files)->get_content());
    }

    /**
     * Two persons: whoever has recommended cannot decide.
     */
    public function test_two_persons(): void {
        $this->prepare(['twoperson' => desk_service::TWO]);
        $this->assertSame('recommend', $this->decide('uphold', 1.0));
        $this->assertSame(case_service::RECOMMENDED, $this->state());
        $this->assertEqualsWithDelta(0.0, $this->mark($this->case), 0.0001);
        $this->assertSame('recommend', $this->decide('part', 0.5));
        $this->setUser($this->teachers[1]);
        $this->assertSame('release', $this->decide('uphold', 1.0));
        $this->assertEqualsWithDelta(1.0, $this->mark($this->case), 0.0001);
    }

    /**
     * Whoever has marked the answer by hand can only recommend.
     */
    public function test_not_the_marker(): void {
        $this->prepare(['twoperson' => desk_service::NOT_MARKER]);
        $attempt = \mod_quiz\quiz_attempt::create((int) $this->case->attemptid);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $usage->manual_grade(1, 'No.', 0.25, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($usage);
        $case = case_list::get_one($this->access(), (int) $this->case->id);
        $this->assertSame('recommend', desk_service::get_step($this->access(), $case));
        $this->setUser($this->teachers[1]);
        $this->mark_by_hand((int) $this->students[0]->id, 0.5);
        $case = case_list::get_one($this->access(), (int) $this->case->id);
        $this->assertSame('recommend', desk_service::get_step($this->access(), $case), 'The second marker counts too.');
        $third = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'editingteacher');
        $this->setUser($third);
        $this->assertSame('release', $this->decide('uphold', 1.0));
        desk_service::reopen($this->access(), (int) $this->case->id);
        $case = case_list::get_one($this->access(), (int) $this->case->id);
        $this->assertSame('decide', desk_service::get_step($this->access(), $case), 'An own decision is no marking.');
    }

    /**
     * A lower mark: only if allowed twice, only with a second person, and the student hears of it before.
     */
    public function test_lower_mark(): void {
        $this->prepare(['allowlower' => 1]);
        $attempt = \mod_quiz\quiz_attempt::create((int) $this->case->attemptid);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $usage->manual_grade(1, '', 0.75, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($usage);
        $this->assert_refused('error_lower', fn() => $this->decide('part', 0.5));

        set_config('allowlower', 1, 'local_examreview');
        $this->assertSame('second', $this->decide('part', 0.5));
        $this->assertSame('second', $this->decide('part', 0.5));
        $sink = $this->redirectMessages();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $subjects = array_column($sink->get_messages(), 'subject');
        $this->assertNotEmpty(array_filter($subjects, fn($subject) => str_contains($subject, 'may go down')));

        // Less than what was announced is a new recommendation.
        $this->setUser($this->teachers[1]);
        $this->assertSame('second', $this->decide('part', 0.25));
        $this->setUser($this->teachers[0]);
        $this->assertSame('release', $this->decide('part', 0.25));
        $this->assertEqualsWithDelta(0.25, $this->mark($this->case), 0.0001);
    }

    /**
     * One person works on a case, another one waits. After some minutes it is free again.
     */
    public function test_hold(): void {
        $clock = $this->mock_clock_with_frozen();
        $this->prepare();
        $cmid = (int) $this->exam->cm->id;
        $answer = \local_examreview\external\hold_case::execute($cmid, (int) $this->case->id);
        $this->assertSame('', $answer['holder']);
        $this->assertSame(case_service::INWORK, $this->state());

        $this->setUser($this->teachers[1]);
        $answer = \local_examreview\external\hold_case::execute($cmid, (int) $this->case->id);
        $this->assertSame(fullname($this->teachers[0]), $answer['holder']);
        $this->assert_refused('error_held', fn() => $this->decide('uphold', 1.0));
        $clock->bump(desk_service::HOLD + 1);
        $this->assertSame('release', $this->decide('uphold', 1.0));

        // Started work cannot be undone by the student.
        $this->setUser($this->students[0]);
        $this->assert_refused('nopermissions', fn() => \local_examreview\external\hold_case::execute($cmid, (int) $this->case->id));
    }

    /**
     * Decisions held back stay invisible, and go out together.
     */
    public function test_release_together(): void {
        $this->preventResetByRollback();
        $this->prepare(['holdrelease' => 1], 3);
        $cases = array_keys(case_list::get($this->access(), case_list::OPEN));
        $this->assertSame('decide', $this->decide('uphold', 1.0, [], $cases[0]));
        $this->decide('reject', null, [], $cases[1]);
        $this->decide('uphold', 1.0, [], $cases[2]);
        $this->assertEqualsWithDelta(0.0, $this->mark($this->case), 0.0001);

        $this->setUser($this->students[0]);
        $this->assertNull($this->get_panel()['sent']['decision']);

        // Somebody marks the third answer in the quiz in the meantime.
        $this->setUser($this->teachers[0]);
        $third = case_list::get_one($this->access(), $cases[2]);
        $attempt = \mod_quiz\quiz_attempt::create((int) $third->attemptid);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $usage->manual_grade(1, '', 0.5, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($usage);

        desk_service::release_all($this->access());
        desk_service::release_all($this->access());
        $this->runAdhocTasks(\local_examreview\task\release::class);
        $this->assertSame(case_service::RELEASED, $this->state($cases[0]));
        $this->assertSame(case_service::RELEASED, $this->state($cases[1]));
        $this->assertSame(case_service::INWORK, $this->state($cases[2]));
        $this->assertEqualsWithDelta(1.0, $this->mark($this->case), 0.0001);
        $this->assertEqualsWithDelta(0.5, $this->mark($third), 0.0001);
    }

    /**
     * What the first student sees beside the first question.
     *
     * @return array
     */
    private function get_panel(): array {
        global $DB;
        $access = $this->access();
        $attempt = $DB->get_record('quiz_attempts', ['id' => $this->case->attemptid]);
        $case = case_service::get_for_attempt($access->get_review(), (int) $attempt->id)[1];
        $panel = new \local_examreview\output\case_panel($access, $attempt, 1, '1', $case);
        return $panel->export_for_template($this->renderer());
    }

    /**
     * A hidden grade hides the decision too, until it is visible again.
     */
    public function test_hidden_grade(): void {
        $this->prepare();
        $this->decide('uphold', 1.0);
        $quiz = $this->exam->quiz;
        $find = ['itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quiz->id, 'courseid' => $quiz->course];
        $item = \grade_item::fetch($find);
        $item->set_hidden(1);
        $this->setUser($this->students[0]);
        $this->assertSame(['hidden' => true], $this->get_panel()['sent']['decision']);
        $item->set_hidden(0);
        $this->assertStringContainsString('1', $this->get_panel()['sent']['decision']['marks']);
    }

    /**
     * Renderer for the data of the templates.
     *
     * @return \core\output\renderer_base
     */
    private function renderer(): \core\output\renderer_base {
        global $PAGE;
        $PAGE->set_url('/local/examreview/case.php');
        return $PAGE->get_renderer('core');
    }

    /**
     * The task does nothing when the person has lost the right in the meantime.
     */
    public function test_release_without_right(): void {
        $this->prepare(['holdrelease' => 1]);
        $this->decide('uphold', 1.0);
        desk_service::release_all($this->access());
        $this->setAdminUser();
        $role = $this->getDataGenerator()->create_role();
        assign_capability('local/examreview:decide', CAP_PROHIBIT, $role, $this->exam->context->id);
        role_assign($role, $this->teachers[0]->id, $this->exam->context->id);
        $this->expectOutputRegex('/no right/');
        $this->runAdhocTasks(\local_examreview\task\release::class);
        $this->assertSame(case_service::DECIDED, $this->state());
    }

    /**
     * A wrong decision: opened again, decided anew, both in the record.
     */
    public function test_open_again(): void {
        global $DB;
        $this->prepare();
        $this->decide('reject');
        $first = $DB->get_record('local_examreview_decision', []);
        desk_service::reopen($this->access(), (int) $this->case->id);
        $this->assertSame(case_service::INWORK, $this->state());

        $this->setUser($this->students[0]);
        $this->assertTrue($this->get_panel()['sent']['decision']['again']);

        $this->setUser($this->teachers[1]);
        $this->decide('uphold', 1.0);
        $rows = array_values($DB->get_records('local_examreview_decision', [], 'id'));
        $this->assertCount(2, $rows);
        $this->assertSame($first->id, $rows[1]->replacesid);
        $this->assertSame($first->reason, $rows[0]->reason);
    }

    /**
     * The review can be completed only when nothing is left, and is closed then.
     */
    public function test_finish(): void {
        global $DB;
        $clock = $this->mock_clock_with_frozen();
        $this->prepare([], 2);
        $cases = array_keys(case_list::get($this->access(), case_list::OPEN));
        $this->decide('reject', null, [], $cases[0]);
        $clock->bump(WEEKSECS * 2);
        $this->assert_refused('error_finish', fn() => desk_service::finish($this->access()));
        $this->decide('reject', null, [], $cases[1]);
        $this->assertTrue(desk_service::can_finish($this->access()));
        $old = $this->access();
        $window = $DB->insert_record('local_examreview_window', (object) [
            'reviewid' => $old->get_review()->get_id(), 'userid' => $this->students[0]->id, 'groupid' => null,
            'timeopen' => 0, 'timeclose' => $clock->time() + DAYSECS, 'timeobject' => 0, 'maxminutes' => 0, 'reason' => '',
            'usercreated' => 2, 'timecreated' => 0, 'timemodified' => 0,
        ]);
        $this->assertFalse(desk_service::can_finish($this->access()));
        $this->assert_refused('error_finish', fn() => desk_service::finish($this->access()));
        $DB->delete_records('local_examreview_window', ['id' => $window]);
        desk_service::finish($this->access());
        // A page that was loaded before the review was sealed.
        $this->assert_refused('error_casechanged', fn() => desk_service::reopen($old, $cases[1]));
        $this->assertTrue($this->access()->get_review()->is_final());
        $this->assert_refused('error_casechanged', fn() => desk_service::reopen($this->access(), $cases[1]));
    }

    /**
     * A tutor with separate groups sees only the own group, also in counts, single cases and messages.
     */
    public function test_groups(): void {
        global $DB;
        $this->prepare([], 2);
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->exam->cm->id]);
        rebuild_course_cache($this->exam->course->id, true);
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->exam->course->id]);
        $tutor = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'teacher');
        $loner = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'teacher');
        groups_add_member($group, $tutor);
        groups_add_member($group, $this->students[0]);
        $other = $DB->get_field('local_examreview_case', 'id', ['userid' => $this->students[1]->id]);

        $this->setUser($tutor);
        $this->assertSame(1, case_list::count($this->access(), case_list::OPEN));
        $this->assertCount(1, case_list::get($this->access(), case_list::OPEN));
        foreach (['hold', 'reopen'] as $work) {
            try {
                desk_service::$work($this->access(), (int) $other);
                $this->fail('A case of another group was touched.');
            } catch (\moodle_exception $e) {
                $this->assertNotSame('', $e->errorcode);
            }
        }
        $this->assertSame(case_service::SUBMITTED, $this->state((int) $other));
        $this->setUser($loner);
        $this->assertSame(0, case_list::count($this->access(), case_list::OPEN));

        $sink = $this->redirectMessages();
        (new \local_examreview\task\daily())->execute();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $texts = array_column(
            array_filter($sink->get_messages(), fn($message) => str_contains($message->subject, 'New objections')),
            'fullmessage',
            'useridto'
        );
        $this->assertStringContainsString(': 1.', $texts[$tutor->id]);
        $this->assertStringContainsString(': 2.', $texts[$this->teachers[0]->id]);
        $this->assertArrayNotHasKey($loner->id, $texts);
    }

    /**
     * Waiting too long is reported once.
     */
    public function test_overdue(): void {
        global $DB;
        $this->prepare();
        $DB->set_field('local_examreview_case', 'timesubmitted', time() - 10 * DAYSECS, []);
        $count = function () {
            $sink = $this->redirectMessages();
            (new \local_examreview\task\daily())->execute();
            $this->runAdhocTasks(\local_examreview\task\notify::class);
            return count(array_filter($sink->get_messages(), fn($message) => str_contains($message->subject, 'waiting')));
        };
        $this->assertSame(2, $count());
        $this->assertSame(0, $count());
    }

    /**
     * Without names the pages do not give them away.
     */
    public function test_blind(): void {
        $this->prepare(['blind' => 1]);
        $access = $this->access();
        $case = case_list::get_one($access, (int) $this->case->id);
        $view = new exam_view($access, $access->get_attempt((int) $case->attemptid), true, true);
        $page = new \local_examreview\output\case_page($access, $case, $view);
        $desk = new \local_examreview\output\desk_page($access, 'open', (int) $case->entryid);
        foreach ([$page, $desk] as $output) {
            $data = json_encode($output->export_for_template($this->renderer()));
            $this->assertStringContainsString($case->receipt, $data);
            $this->assertStringNotContainsString($this->students[0]->lastname, $data);
        }
    }

    /**
     * Cards of the desk: grouped by question, equal answers counted. Saved texts once each.
     */
    public function test_desk_and_replies(): void {
        $this->prepare([], 3);
        $desk = new \local_examreview\output\desk_page($this->access(), 'open', null);
        $data = $desk->export_for_template($this->renderer());
        $this->assertCount(1, $data['groups']);
        $this->assertSame('Objections: 3', $data['groups'][0]['count']);
        $this->assertStringContainsString('Same answer 3 times: False', implode(' ', $data['groups'][0]['facts']));

        reply_service::add($this->access(), 'The same force.');
        reply_service::add($this->access(), 'The same force.');
        $replies = reply_service::get_all($this->access()->get_review());
        $this->assertCount(1, $replies);
        $this->setUser($this->students[0]);
        $this->assert_refused('nopermissions', fn() => reply_service::delete($this->access(), (int) key($replies)));
    }
}
