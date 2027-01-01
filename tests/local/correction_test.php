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
 * Tests of corrections for everybody.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Tests of corrections for everybody.
 *
 * @covers     \local_examreview\local\correction_service
 * @covers     \local_examreview\local\desk_service
 * @covers     \local_examreview\task\correct
 * @covers     \local_examreview\output\correct_page
 */
#[\PHPUnit\Framework\Attributes\CoversClass(correction_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(desk_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\task\correct::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\output\correct_page::class)]
final class correction_test extends \advanced_testcase {
    /** @var \stdClass the exam */
    private \stdClass $exam;

    /** @var \local_examreview_generator test data generator of the plugin */
    private \local_examreview_generator $generator;

    /** @var \stdClass[] students: three wrong answers (toad), one half right (frog is right) and one without an answer */
    private array $students = [];

    /** @var \stdClass a teacher */
    private \stdClass $teacher;

    /** @var int the short question in the question bank */
    private int $entryid;

    #[\Override]
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_examreview');
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_examreview');
        $this->exam = $this->generator->create_exam();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'editingteacher');
        $this->generator->create_review(['quizid' => $this->exam->quiz->id]);
        foreach (['toad', 'toad', 'frog', 'newt', ''] as $answer) {
            $student = $this->getDataGenerator()->create_and_enrol($this->exam->course);
            $this->students[] = $student;
            $answers = [1 => 'True'] + ($answer === '' ? [] : [2 => $answer]);
            $this->generator->create_attempt($this->exam, (int) $student->id, $answers);
        }
        $find = ['questionid' => $this->exam->questions[2]->id];
        $this->entryid = (int) $DB->get_field('question_versions', 'questionbankentryid', $find);
        $this->setUser($this->teacher);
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
     * Marks of the short question by student.
     *
     * @return array null without a mark
     */
    private function marks(): array {
        $marks = array_column(correction_service::get_answers($this->access(), $this->entryid), 'mark', 'userid');
        return array_map(fn($student) => $marks[$student->id] === null ? null : round($marks[$student->id], 3), $this->students);
    }

    /**
     * Starts a correction as the page does it, and runs its tasks.
     *
     * @param string $kind kind of correction
     * @param array $more other values
     * @return int number of the correction
     */
    private function correct(string $kind, array $more = []): int {
        $data = (object) ($more + ['kind' => $kind, 'answers' => [], 'points' => 0, 'reason' => 'The question was unclear.']);
        $plan = correction_service::plan($this->access(), $this->entryid, correction_service::check($data));
        $id = correction_service::start($this->access(), $this->entryid, $data, $plan->key);
        $this->work();
        return $id;
    }

    /**
     * Runs the tasks and logs the teacher in again.
     */
    private function work(): void {
        $this->runAdhocTasks(\local_examreview\task\correct::class);
        $this->setUser($this->teacher);
    }

    /**
     * Full marks for all, also without an answer; gradebook, messages, objections; then everything back.
     */
    public function test_full_and_back(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $this->assertSame([0.8, 0.8, 1.0, 0.0, null], $this->marks());
        $case = $this->generator->create_objection([
            'quizid' => $this->exam->quiz->id, 'userid' => $this->students[3]->id, 'slot' => 2,
        ]);
        $clean = (object) ['kind' => 'full', 'answers' => [], 'points' => 0];
        $plan = correction_service::plan($this->access(), $this->entryid, $clean);
        $this->assertSame([4, 5, 4], [count($plan->items), $plan->all, $plan->grades]);

        $id = $this->correct('full');
        $this->assertSame([1.0, 1.0, 1.0, 1.0, 1.0], $this->marks());
        $row = $DB->get_record('local_examreview_correction', ['id' => $id]);
        $this->assertSame(['done', '4', '0'], [$row->state, $row->done, $row->refused]);
        $ids = array_column($this->students, 'id');
        $grades = grade_get_grades($this->exam->course->id, 'mod', 'quiz', $this->exam->quiz->id, $ids)->items[0]->grades;
        foreach ($grades as $grade) {
            $this->assertEqualsWithDelta(10.0, (float) $grade->grade, 0.0001);
        }
        $this->assertSame(case_service::RELEASED, $DB->get_field('local_examreview_case', 'state', ['id' => $case->id]));
        $decision = $DB->get_record('local_examreview_decision', ['caseid' => $case->id]);
        $this->assertSame(['uphold', (string) $id], [$decision->outcome, $decision->correctionid]);
        $attemptid = (int) $case->attemptid;
        $this->assertNotNull(correction_service::get_for_answer($this->access()->get_review(), $attemptid, 2));

        $sink = $this->redirectMessages();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $this->setUser($this->teacher);
        $people = array_column(
            array_filter($sink->get_messages(), fn($message) => str_contains($message->subject, 'was corrected')),
            'useridto'
        );
        $this->assertCount(4, $people);
        $this->assertNotContains((int) $this->students[2]->id, array_map('intval', $people));

        correction_service::undo($this->access(), $id);
        $this->work();
        $this->assertSame([0.8, 0.8, 1.0, 0.0, 0.0], $this->marks());
        $this->assertSame(case_service::INWORK, $DB->get_field('local_examreview_case', 'state', ['id' => $case->id]));
        $this->assertNull(correction_service::get_for_answer($this->access()->get_review(), $attemptid, 2));
        $this->assertTrue(record::verify($this->access()->get_review()->get_id())->ok);
    }

    /**
     * Full marks for one answer only.
     */
    public function test_chosen_answers(): void {
        $groups = correction_service::group_answers(correction_service::get_answers($this->access(), $this->entryid));
        $this->assertSame('toad', reset($groups)->answer);
        $this->assertSame(2, reset($groups)->count);
        $this->correct('answers', ['answers' => [sha1('newt')]]);
        $this->assertSame([0.8, 0.8, 1.0, 1.0, null], $this->marks());
    }

    /**
     * Points for all: never above the maximum, and never twice.
     */
    public function test_points(): void {
        $this->correct('points', ['points' => 0.5]);
        $this->assertSame([1.0, 1.0, 1.0, 0.5, 0.5], $this->marks());
        try {
            $this->correct('points', ['points' => 0.5]);
            $this->fail('The points were given twice.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_correctnothing', $e->errorcode);
        }
        // A kind that does not add up can follow.
        $this->correct('full');
        $this->assertSame([1.0, 1.0, 1.0, 1.0, 1.0], $this->marks());
    }

    /**
     * A mark that changes between plan and task stays, and so does one that changes before taking back.
     */
    public function test_marks_changed_by_hand(): void {
        global $DB;
        // The transaction around each test would keep what has to be rolled back.
        $this->preventResetByRollback();
        $data = (object) ['kind' => 'full', 'answers' => [], 'points' => 0, 'reason' => 'Unclear.'];
        $plan = correction_service::plan($this->access(), $this->entryid, correction_service::check($data));
        $id = correction_service::start($this->access(), $this->entryid, $data, $plan->key);
        $this->assertSame($id, correction_service::start($this->access(), $this->entryid, $data, $plan->key));
        $this->mark_by_hand(0, 0.9);
        $this->work();
        $this->assertSame([0.9, 1.0, 1.0, 1.0, 1.0], $this->marks());
        $refused = $DB->get_record('local_examreview_correctionitem', ['correctionid' => $id, 'state' => 'refused']);
        $this->assertSame('error_markchanged', $refused->reason);

        $this->mark_by_hand(3, 0.3);
        correction_service::undo($this->access(), $id);
        $this->work();
        $this->assertSame([0.9, 0.8, 1.0, 0.3, 0.0], $this->marks());
        $page = new \local_examreview\output\correct_page($this->access(), 0);
        $data = $page->export_for_template($this->renderer());
        $this->assertCount(2, $data['corrections'][0]['refused']);
        $this->assertFalse($data['corrections'][0]['canundo']);
    }

    /**
     * Somebody marks an answer in the quiz.
     *
     * @param int $number the student
     * @param float $mark the mark
     */
    private function mark_by_hand(int $number, float $mark): void {
        global $DB;
        $find = ['userid' => $this->students[$number]->id, 'quiz' => $this->exam->quiz->id];
        $usage = \question_engine::load_questions_usage_by_activity($DB->get_field('quiz_attempts', 'uniqueid', $find));
        $usage->manual_grade(2, '', $mark, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($usage);
    }

    /**
     * An old preview starts nothing.
     */
    public function test_old_preview(): void {
        global $DB;
        $data = (object) ['kind' => 'full', 'answers' => [], 'points' => 0, 'reason' => 'Unclear.'];
        $this->assertSame(0, correction_service::start($this->access(), $this->entryid, $data, 'old'));
        $this->assertSame(0, $DB->count_records('local_examreview_correction'));
    }

    /**
     * Who passes only then, and the highest attempt that counts.
     */
    public function test_grades_of_the_plan(): void {
        $quiz = $this->exam->quiz;
        $find = ['itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quiz->id, 'courseid' => $quiz->course];
        $item = \grade_item::fetch($find);
        $item->gradepass = 7;
        $item->update();
        $clean = (object) ['kind' => 'full', 'answers' => [], 'points' => 0];
        $plan = correction_service::plan($this->access(), $this->entryid, $clean);
        $this->assertTrue($plan->haspass);
        $this->assertSame(2, $plan->pass);
    }

    /**
     * Rights: a tutor, a teacher without all groups, and somebody who has lost the right before the task runs.
     */
    public function test_rights(): void {
        global $DB;
        $tutor = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'teacher');
        $this->setUser($tutor);
        $this->assertFalse(correction_service::can($this->access()));
        $this->setUser($this->teacher);
        $this->assertTrue(correction_service::can($this->access()));

        $data = (object) ['kind' => 'full', 'answers' => [], 'points' => 0, 'reason' => 'Unclear.'];
        $plan = correction_service::plan($this->access(), $this->entryid, correction_service::check($data));
        correction_service::start($this->access(), $this->entryid, $data, $plan->key);
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->exam->cm->id]);
        rebuild_course_cache($this->exam->course->id, true);
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $role, $this->exam->context->id, true);
        $this->assertFalse(correction_service::can($this->access()));
        $this->expectOutputRegex('/no right/');
        $this->work();
        $this->setAdminUser();
        $this->assertSame([0.8, 0.8, 1.0, 0.0, null], $this->marks());
    }

    /**
     * Renderer for the data of the templates.
     *
     * @return \core\output\renderer_base
     */
    private function renderer(): \core\output\renderer_base {
        global $PAGE;
        $PAGE->set_url('/local/examreview/correct.php');
        return $PAGE->get_renderer('core');
    }

    /**
     * Pages: list with figures, form with the plan.
     */
    public function test_pages(): void {
        $data = (new \local_examreview\output\correct_page($this->access(), 0))->export_for_template($this->renderer());
        $this->assertCount(2, $data['list']['questions']);
        $this->assertEqualsWithDelta(52, $data['list']['questions'][1]['average'], 0.1);
        $typed = correction_service::check((object) ['kind' => 'points', 'answers' => [], 'points' => 0.5, 'reason' => 'Unclear.']);
        $plan = correction_service::plan($this->access(), $this->entryid, $typed);
        $page = new \local_examreview\output\correct_page($this->access(), $this->entryid, $typed, $plan);
        $form = $page->export_for_template($this->renderer())['form'];
        $this->assertSame('4 of 5', $form['plan']['changes']);
        $this->assertSame('0.5', $form['points']);
    }
}
