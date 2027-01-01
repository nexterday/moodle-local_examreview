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
 * Tests of what a student sees, and when.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Tests of rights, dates and the display of an exam.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_examreview\local\access
 * @covers     \local_examreview\local\window
 * @covers     \local_examreview\local\window_service
 * @covers     \local_examreview\local\exam_view
 * @covers     \local_examreview\local\visit
 */
#[\PHPUnit\Framework\Attributes\CoversClass(access::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(window::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(window_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(exam_view::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(visit::class)]
final class see_test extends \advanced_testcase {
    /** @var \local_examreview_generator test data generator of the plugin */
    private \local_examreview_generator $generator;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_examreview');
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_examreview');
    }

    /**
     * Each reason against a look at the exam.
     */
    public function test_status(): void {
        global $DB;
        $exam = $this->generator->create_exam();
        $student = $this->getDataGenerator()->create_and_enrol($exam->course);
        $absent = $this->getDataGenerator()->create_and_enrol($exam->course);
        $attempt = $this->generator->create_attempt($exam, (int) $student->id);
        $code = fn(int $userid): string => access::from_cm((int) $exam->cm->id)->get_status($userid)->code;
        $this->assertSame('notpublished', $code((int) $student->id));

        $review = $this->generator->create_review(['quizid' => $exam->quiz->id]);
        $this->assertSame('ok', $code((int) $student->id));
        $this->assertSame('noattempt', $code((int) $absent->id));

        $now = util::now();
        review_repository::set($review, ['timeopen' => $now + 100]);
        $this->assertSame('early', $code((int) $student->id));
        review_repository::set($review, ['timeopen' => $now - 200, 'timeclose' => $now - 100]);
        $this->assertSame('late', $code((int) $student->id));
        review_repository::set($review, ['timeclose' => $now + 1000]);

        $DB->set_field('quiz_attempts', 'sumgrades', null, ['id' => $attempt->get_attemptid()]);
        $this->assertSame('notready', $code((int) $student->id));
        $DB->set_field('quiz_attempts', 'sumgrades', 1, ['id' => $attempt->get_attemptid()]);

        $listener = fn($hook) => $hook->add_reason('Answers are still on the way.');
        $this->redirectHook(\local_examreview\hook\attempt_ready::class, $listener);
        $status = access::from_cm((int) $exam->cm->id)->get_status((int) $student->id);
        $this->assertSame('missing', $status->code);
        $this->assertStringContainsString('Answers are still on the way.', $status->get_next());
        $this->stopHookRedirections();

        $this->getDataGenerator()->enrol_user($student->id, $exam->course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $this->assertSame('notallowed', $code((int) $student->id));
        set_config('enabled', 0, 'local_examreview');
        $this->assertSame('notpublished', $code((int) $student->id));
    }

    /**
     * Own dates win over those of a group, and somebody in two groups gets the longer time.
     */
    public function test_own_dates(): void {
        $exam = $this->generator->create_exam();
        $now = util::now();
        $this->generator->create_review(['quizid' => $exam->quiz->id, 'timeopen' => $now + 1000, 'timeclose' => $now + 2000]);
        $data = $this->getDataGenerator();
        [$both, $single, $plain] = [
            $data->create_and_enrol($exam->course), $data->create_and_enrol($exam->course), $data->create_and_enrol($exam->course),
        ];
        $groups = [$data->create_group(['courseid' => $exam->course->id]), $data->create_group(['courseid' => $exam->course->id])];
        foreach ($groups as $number => $group) {
            groups_add_member($group, $both);
            $access = access::from_cm((int) $exam->cm->id);
            window_service::save($access, (object) [
                'groupid' => $group->id, 'timeopen' => $now - 100 * $number, 'timeclose' => $now + 500 - 100 * $number,
            ]);
        }
        groups_add_member($groups[0], $single);
        window_service::save($access, (object) ['userid' => $single->id, 'timeopen' => $now + 5, 'timeclose' => $now + 6]);

        $window = $access->get_window((int) $both->id);
        $this->assertSame([$now - 100, $now + 500, 'group'], [$window->timeopen, $window->timeclose, $window->source]);
        $window = $access->get_window((int) $single->id);
        $this->assertSame([$now + 5, $now + 6, 'user'], [$window->timeopen, $window->timeclose, $window->source]);
        $this->assertSame('general', $access->get_window((int) $plain->id)->source);

        $all = window::for_users($access->get_review(), [(int) $both->id, (int) $single->id, (int) $plain->id]);
        foreach ($all as $userid => $one) {
            $this->assertEquals($access->get_window($userid), $one);
        }
        $this->assertCount(3, window_service::get_list($access));
    }

    /**
     * A tutor with separate groups sees the own group only, and nobody without a group.
     */
    public function test_separate_groups(): void {
        global $DB;
        $exam = $this->generator->create_exam();
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $exam->cm->id]);
        rebuild_course_cache($exam->course->id, true);
        $this->generator->create_review(['quizid' => $exam->quiz->id]);
        $data = $this->getDataGenerator();
        [$mine, $other] = [$data->create_and_enrol($exam->course), $data->create_and_enrol($exam->course)];
        $tutor = $data->create_and_enrol($exam->course, 'editingteacher');
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $exam->context->id, true);
        $now = util::now();
        $access = access::from_cm((int) $exam->cm->id);
        foreach ([$mine, $other] as $student) {
            window_service::save($access, (object) ['userid' => $student->id, 'timeopen' => $now, 'timeclose' => $now + 9]);
        }

        $this->setUser($tutor);
        $access = access::from_cm((int) $exam->cm->id);
        $this->assertSame([], $access->get_groups());
        $this->assertFalse($access->can_see_person((int) $mine->id));
        $this->assertSame([], window_service::get_list($access));
        $this->assertSame([], window_service::get_people($access));

        $group = $data->create_group(['courseid' => $exam->course->id]);
        groups_add_member($group, $tutor);
        groups_add_member($group, $mine);
        $access = access::from_cm((int) $exam->cm->id);
        $this->assertTrue($access->can_see_person((int) $mine->id));
        $this->assertFalse($access->can_see_person((int) $other->id));
        $this->assertSame([(int) $mine->id], array_map('intval', array_column(window_service::get_list($access), 'userid')));
        $foreign = $DB->get_field('local_examreview_window', 'id', ['userid' => $other->id]);
        $this->expectExceptionMessage(get_string('error_othergroup', 'local_examreview'));
        window_service::delete($access, (int) $foreign);
    }

    /**
     * Somebody suspended keeps the role of a teacher but not the rights here.
     */
    public function test_suspended_staff(): void {
        $exam = $this->generator->create_exam();
        $teacher = $this->getDataGenerator()->create_and_enrol($exam->course, 'editingteacher');
        $access = access::from_cm((int) $exam->cm->id);
        $this->assertTrue($access->can('manage', (int) $teacher->id));
        $this->getDataGenerator()->enrol_user($teacher->id, $exam->course->id, null, 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $this->assertFalse($access->can('manage', (int) $teacher->id));
        $this->assertTrue($access->can('manage', (int) get_admin()->id));
    }

    /**
     * An attempt of another quiz, or one that is still running, cannot be opened through this review.
     */
    public function test_foreign_attempt(): void {
        $exam = $this->generator->create_exam();
        $other = $this->generator->create_exam([], [], $exam->course);
        $student = $this->getDataGenerator()->create_and_enrol($exam->course);
        $attempt = $this->generator->create_attempt($other, (int) $student->id);
        $this->expectExceptionMessage(get_string('error_noattempt', 'local_examreview'));
        access::from_cm((int) $exam->cm->id)->get_attempt((int) $attempt->get_attemptid());
    }

    /**
     * An attempt with a comment of the marker, as the student sees it.
     *
     * @param array $settings settings of the review
     * @return array view, attempt, exam
     */
    private function marked_exam(array $settings): array {
        global $DB;
        $exam = $this->generator->create_exam();
        $DB->set_field('question', 'generalfeedback', 'GENERALTEXT', ['id' => $exam->questions[1]->id]);
        \question_bank::notify_question_edited($exam->questions[1]->id);
        $student = $this->getDataGenerator()->create_and_enrol($exam->course);
        $attempt = $this->generator->create_attempt($exam, (int) $student->id);
        $quba = \question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $quba->manual_grade(1, 'COMMENTTEXT', 0.25, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($quba);
        $this->generator->create_review($settings + ['quizid' => $exam->quiz->id]);
        $this->setUser($student);
        $access = access::from_cm((int) $exam->cm->id);
        return [new exam_view($access, $access->get_attempt((int) $attempt->get_attemptid())), $attempt, $exam];
    }

    /**
     * What the review hides is not in the HTML either. The list of steps would repeat mark and comment.
     */
    public function test_hidden_parts(): void {
        global $PAGE;
        $PAGE->set_url('/');
        [$view] = $this->marked_exam(['showhistory' => 1]);
        $html = $view->render(1);
        $this->assertStringContainsString('COMMENTTEXT', $html);
        $this->assertStringContainsString('GENERALTEXT', $html);
        $this->assertStringContainsString('responsehistoryheader', $html);
        $this->assertTrue($view->get_questions()[1]->lost);

        [$view] = $this->marked_exam(['showhistory' => 1, 'showcomment' => 0, 'showgeneral' => 0]);
        $html = $view->render(1);
        $this->assertStringNotContainsString('COMMENTTEXT', $html);
        $this->assertStringNotContainsString('GENERALTEXT', $html);

        [$view] = $this->marked_exam(['showmarks' => 0, 'showcorrectness' => 0, 'showrightanswer' => 0, 'showfeedback' => 0,
            'showhistory' => 1, ]);
        $html = $view->render(1);
        $this->assertStringNotContainsString('0.25', $html);
        $this->assertDoesNotMatchRegularExpression('/class="[^"]*\b(incorrect|partiallycorrect)\b/', $html);
        $this->assertNull($view->get_questions()[1]->mark);
        $this->assertFalse($view->get_questions()[1]->lost);
    }

    /**
     * While the gradebook hides the grade, nothing says how the exam went.
     */
    public function test_hidden_grade(): void {
        global $CFG, $PAGE;
        $PAGE->set_url('/');
        require_once($CFG->libdir . '/gradelib.php');
        [$view, , $exam] = $this->marked_exam([]);
        $this->assertTrue($view->shows_total());
        \grade_item::fetch(['itemmodule' => 'quiz', 'iteminstance' => $exam->quiz->id])->set_hidden(1, true);
        $access = access::from_cm((int) $exam->cm->id);
        $view = new exam_view($access, $view->attempt);
        $this->assertFalse($view->shows_total());
        $this->assertFalse($view->shows_marks());
        $html = $view->render(1);
        foreach (['COMMENTTEXT', 'GENERALTEXT', '0.25', 'correct answer'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
    }

    /**
     * Addresses of files lead to this plugin, in HTML, in JSON and without slash arguments. Others stay.
     */
    public function test_rewrite_addresses(): void {
        [$view, $attempt, $exam] = $this->marked_exam([]);
        $usage = $attempt->get_uniqueid();
        $own = $exam->context->id . '/local_examreview/question';
        $name = "9/a%20(1)'.png";
        $this->assertSame(
            "x/pluginfile.php/$own/5/question/questiontext/$usage/1/$name",
            $view->rewrite_addresses("x/pluginfile.php/5/question/questiontext/$usage/1/$name", 1)
        );
        $json = json_encode("x/pluginfile.php/5/qtype_ddmarker/bgimage/$usage/1/9/b.png");
        $this->assertSame(
            "x/pluginfile.php/$own/5/qtype_ddmarker/bgimage/$usage/1/9/b.png",
            json_decode($view->rewrite_addresses($json, 1))
        );
        $encoded = 'pluginfile.php?file=' . rawurlencode("/5/question/answer/$usage/1/9/b.png");
        $this->assertSame(
            'pluginfile.php?file=' . rawurlencode("/$own/5/question/answer/$usage/1/9/b.png"),
            $view->rewrite_addresses($encoded, 1)
        );
        foreach (["pluginfile.php/5/question/answer/$usage/2/9/b.png", 'pluginfile.php/5/course/summary/b.png'] as $other) {
            $this->assertSame($other, $view->rewrite_addresses($other, 1));
        }
    }

    /**
     * Files follow the display options, and the gaps of the question engine are closed.
     */
    public function test_files(): void {
        global $DB;
        [$view, $attempt, $exam] = $this->marked_exam(['showcomment' => 0, 'showgeneral' => 0]);
        $question = $exam->questions[1];
        $contextid = (int) $DB->get_field('question_categories', 'contextid', ['id' => $question->category]);
        $quba = $attempt->get_question_usage();
        $quba = \question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $step = (int) $quba->get_question_attempt(1)->get_last_step()->get_id();
        $make = fn(int $context, string $area, int $item) => get_file_storage()->create_file_from_string([
            'contextid' => $context, 'component' => 'question', 'filearea' => $area, 'itemid' => $item, 'filepath' => '/',
            'filename' => 'a.png',
        ], 'x');
        $make($contextid, 'questiontext', (int) $question->id);
        $make($contextid, 'generalfeedback', (int) $question->id);
        $make((int) $exam->context->id, 'response_bf_comment', $step);
        $item = [(string) $question->id, 'a.png'];

        $this->assertNotNull($view->get_file($contextid, 'question', 'questiontext', 1, $item));
        $this->assertNull($view->get_file($contextid, 'question', 'generalfeedback', 1, $item));
        $this->assertNull($view->get_file($contextid, 'question', 'questiontext', 99, $item));
        $this->assertNull($view->get_file(SYSCONTEXTID, 'question', 'questiontext', 1, $item));
        $comment = [(string) $step, 'a.png'];
        $this->assertNull($view->get_file((int) $exam->context->id, 'question', 'response_bf_comment', 1, $comment));

        $this->setAdminUser();
        $access = access::from_cm((int) $exam->cm->id);
        $staff = new exam_view($access, $access->get_attempt((int) $attempt->get_attemptid()), true);
        $this->assertNotNull($staff->get_file((int) $exam->context->id, 'question', 'response_bf_comment', 1, $comment));
        $foreign = $make((int) $exam->context->id, 'response_bf_comment', $step + 1000);
        $this->assertNull($staff->get_file((int) $exam->context->id, 'question', 'response_bf_comment', 1, [
            (string) $foreign->get_itemid(), 'a.png',
        ]));
    }

    /**
     * The first look is recorded once, and long pauses do not count as reading.
     */
    public function test_visit(): void {
        global $DB;
        $clock = $this->mock_clock_with_frozen();
        $exam = $this->generator->create_exam();
        $student = $this->getDataGenerator()->create_and_enrol($exam->course);
        $attempt = $this->generator->create_attempt($exam, (int) $student->id);
        $review = $this->generator->create_review(['quizid' => $exam->quiz->id]);
        $this->setUser($student);
        $access = access::from_cm((int) $exam->cm->id);
        $sink = $this->redirectEvents();
        foreach ([0, 60, 4000, 10] as $pause) {
            $clock->bump($pause);
            visit::note($access, (int) $attempt->get_attemptid(), (int) $student->id);
        }
        $row = $DB->get_record('local_examreview_visit', ['userid' => $student->id]);
        $this->assertEquals([70, 4], [$row->seconds, $row->views]);
        $this->assertSame(1, $DB->count_records('local_examreview_log', ['reviewid' => $review->get_id(), 'action' => 'viewed']));
        $seen = array_filter($sink->get_events(), fn($event) => $event instanceof \local_examreview\event\exam_viewed);
        $this->assertCount(1, $seen);
    }
}
