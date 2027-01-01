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
 * Tests of the record, the office and the life of the data.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Tests of what is kept, shown to the exam office, and deleted.
 *
 * @covers     \local_examreview\local\record_export
 * @covers     \local_examreview\local\record
 * @covers     \local_examreview\local\office_list
 * @covers     \local_examreview\local\life
 * @covers     \local_examreview\local\retention
 * @covers     \local_examreview\observer
 */
#[\PHPUnit\Framework\Attributes\CoversClass(record_export::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(record::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(office_list::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(life::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(retention::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_examreview\observer::class)]
final class record_test extends \advanced_testcase {
    /** @var string[] Tables below a review. */
    private const TABLES = ['window', 'visit', 'case', 'entry', 'decision', 'practice', 'question', 'log'];

    /** @var \stdClass the exam */
    private \stdClass $exam;

    /** @var \local_examreview_generator test data generator of the plugin */
    private \local_examreview_generator $generator;

    /** @var \stdClass[] students */
    private array $students = [];

    /** @var \stdClass a manager, who may read the record */
    private \stdClass $manager;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_examreview');
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_examreview');
        $this->exam = $this->generator->create_exam();
        $this->manager = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'manager');
    }

    /**
     * Sets up a review with two objections; the first is decided and the mark is raised.
     *
     * @param array $settings settings of the review
     * @return \stdClass[] the two cases
     */
    private function fill(array $settings = []): array {
        $this->generator->create_review($settings + ['quizid' => $this->exam->quiz->id]);
        $cases = [];
        foreach (['=1+1 "Is" my answer', 'p<0.05 & <b>Ann</b>'] as $number => $text) {
            $names = ['firstname' => ['Mia', 'Ben'][$number], 'lastname' => ['O\'Neil & Co', 'Vogt'][$number]];
            $student = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'student', $names);
            $this->students[] = $student;
            $attempt = $this->generator->create_attempt($this->exam, (int) $student->id);
            $cases[] = $this->generator->create_objection([
                'quizid' => $this->exam->quiz->id, 'userid' => $student->id, 'slot' => 2, 'text' => $text,
            ]);
            $this->setUser($student);
            visit::note($this->access(), (int) $attempt->get_attemptid(), (int) $student->id);
        }
        $this->setUser($this->manager);
        $before = $this->access()->get_attempt((int) $cases[0]->attemptid)->get_question_attempt(2)->get_mark();
        desk_service::save($this->access(), (int) $cases[0]->id, (object) [
            'outcome' => 'uphold', 'mark' => 1.0, 'markbefore' => $before, 'reason' => 'You are right.',
            'note' => 'Internal: check the book.',
            'revision' => (int) desk_service::hold($this->access(), (int) $cases[0]->id)->revision,
        ]);
        return $cases;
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
     * Number of rows in all tables below a review.
     *
     * @return int[] by table
     */
    private function count_rows(): array {
        global $DB;
        return array_combine(self::TABLES, array_map(fn($name) => $DB->count_records("local_examreview_$name"), self::TABLES));
    }

    /**
     * Content of the files: texts, names, marks, no formula, no internal note, the same checksum twice.
     */
    public function test_files(): void {
        global $DB;
        $cases = $this->fill();
        $export = new record_export($this->access());
        $csv = $export->to_csv();
        foreach (['"\'=1+1 ""Is"" my answer"', 'p<0.05 & <b>Ann</b>', "Mia O'Neil & Co", 'You are right.', '0.8,1'] as $part) {
            $this->assertStringContainsString($part, $csv);
        }
        $this->assertStringNotContainsString('check the book', $csv);
        $sum = record_export::get_checksum($export->get_parts());
        $this->assertStringContainsString($sum, $csv);
        $this->assertSame($sum, record_export::get_checksum((new record_export($this->access()))->get_parts()));

        $one = (new record_export($this->access(), (int) $this->students[1]->id))->to_csv();
        $this->assertStringContainsString('p<0.05', $one);
        $this->assertStringNotContainsString('Mia', $one);
        $this->assertSame("'-x", record_export::cell('-x'));
        $this->assertSame('-1.5', record_export::cell('-1.5'));

        // An emoji and letters the font of the PDF does not have must not print warnings into the file.
        $DB->set_field('local_examreview_entry', 'text', "Right! \u{1F600} \u{4E2D}\u{6587} \u{0645}", ['caseid' => $cases[1]->id]);
        $this->assertStringStartsWith('%PDF-', (new record_export($this->access()))->to_pdf());
    }

    /**
     * A change in the database breaks the chain.
     */
    public function test_chain(): void {
        global $DB;
        $this->fill();
        $id = $this->access()->get_review()->get_id();
        $this->assertTrue(record::verify($id)->ok);
        $row = $DB->get_record('local_examreview_log', ['reviewid' => $id, 'action' => 'decided']);
        $DB->set_field('local_examreview_log', 'timecreated', $row->timecreated - 60, ['id' => $row->id]);
        $this->assertSame((int) $row->id, record::verify($id)->broken);
        $this->assertStringContainsString('broken', (new record_export($this->access()))->to_csv());
    }

    /**
     * Who may read it: not a teacher; in a blind review nobody sees names before the end.
     */
    public function test_rights(): void {
        $this->fill(['blind' => 1]);
        $csv = (new record_export($this->access()))->to_csv();
        $this->assertStringNotContainsString('Mia', $csv);
        $this->assertStringContainsString('Student 2', $csv);
        $this->assertSame([], (new record_export($this->access()))->get_people());
        try {
            new record_export($this->access(), (int) $this->students[0]->id);
            $this->fail('No record of one student in a blind review');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_blindrecord', $e->errorcode);
        }
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->exam->course, 'editingteacher'));
        $this->expectException(\required_capability_exception::class);
        new record_export($this->access());
    }

    /**
     * Every step that is written has a name.
     */
    public function test_step_names(): void {
        global $CFG;
        $found = 0;
        foreach (glob($CFG->dirroot . '/local/examreview/classes/local/*.php') as $file) {
            $pattern = "/(?:record::add\(\\$?[^,;]+, |self::note\([^,]+, [^,]+, )'([a-z]+)'/";
            preg_match_all($pattern, file_get_contents($file), $matches);
            foreach ($matches[1] as $name) {
                $found++;
                $this->assertTrue(get_string_manager()->string_exists("log_$name", 'local_examreview'), $name);
            }
        }
        $this->assertGreaterThan(15, $found);
    }

    /**
     * The office sees figures of its own category only.
     */
    public function test_office(): void {
        global $DB;
        $cases = $this->fill();
        $DB->set_field('local_examreview_case', 'timesubmitted', time() - 9 * DAYSECS, ['id' => $cases[1]->id]);
        $other = $this->getDataGenerator()->create_category();
        $officer = $this->getDataGenerator()->create_user();
        $own = \context_coursecat::instance($this->exam->course->category);
        role_assign($DB->get_field('role', 'id', ['shortname' => 'manager']), $officer->id, $own->id);
        $this->setUser($officer);
        foreach (office_list::FILTERS as $filter) {
            $list = new office_list($own, $filter);
            $this->assertSame(1, $list->count(), $filter);
            $row = current($list->get(0, 50));
            $this->assertEquals([2, 1], [$row->total, $row->waiting]);
        }
        $this->expectException(\required_capability_exception::class);
        new office_list(\context_coursecat::instance($other->id), 'all');
    }

    /**
     * Deleting an attempt, a quiz and a course.
     */
    public function test_deletion(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->dirroot . '/course/lib.php');
        $cases = $this->fill();
        quiz_delete_attempt($DB->get_record('quiz_attempts', ['id' => $cases[0]->attemptid]), $this->exam->quiz);
        $counts = $this->count_rows();
        $this->assertSame([1, 1, 1, 0], [$counts['visit'], $counts['case'], $counts['entry'], $counts['decision']]);
        $this->assertTrue($DB->record_exists('local_examreview_log', ['action' => 'attemptdeleted']));
        $this->assertTrue(record::verify($this->access()->get_review()->get_id())->ok);
        $this->setAdminUser();
        $actions = \core_courseformat\formatactions::cm($this->exam->course);
        if (method_exists($actions, 'delete')) {
            $actions->delete((int) $this->exam->cm->id);
        } else {
            // Moodle 5.0 and 5.1.
            course_delete_module($this->exam->cm->id);
        }
        $this->assertSame(0, array_sum($this->count_rows()));
        $this->assertSame(0, $DB->count_records('local_examreview'));

        $second = $this->generator->create_exam();
        $this->generator->create_review(['quizid' => $second->quiz->id]);
        delete_course($second->course, false);
        $this->assertSame(0, $DB->count_records('local_examreview'));
    }

    /**
     * A regrade of the whole quiz after a decision keeps the mark of the decision.
     */
    public function test_regrade(): void {
        $cases = $this->fill();
        $this->setAdminUser();
        $attempt = \mod_quiz\quiz_attempt::create((int) $cases[0]->attemptid);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $usage->regrade_all_questions(true);
        \question_engine::save_questions_usage_by_activity($usage);
        $attempt = \mod_quiz\quiz_attempt::create((int) $cases[0]->attemptid);
        $this->assertEqualsWithDelta(1.0, $attempt->get_question_attempt(2)->get_mark(), 0.0001);
    }

    /**
     * A course reset leaves the settings, as a draft with moved dates.
     */
    public function test_reset(): void {
        global $DB;
        $this->fill();
        $this->setAdminUser();
        $before = $this->access()->get_review();
        reset_course_userdata((object) [
            'id' => $this->exam->course->id, 'courseid' => $this->exam->course->id, 'reset_quiz_attempts' => 1,
            'reset_start_date' => $this->exam->course->startdate + WEEKSECS,
            'reset_start_date_old' => $this->exam->course->startdate, 'reset_end_date_old' => 0,
        ]);
        $after = $this->access()->get_review();
        $this->assertSame(review::DRAFT, $after->record->state);
        $this->assertSame($before->get_int('timeopen') + WEEKSECS, $after->get_int('timeopen'));
        $counts = $this->count_rows();
        $this->assertSame(1, $counts['log']);
        $this->assertSame(1, array_sum($counts));
        $this->assertSame(1, $DB->count_records('local_examreview_log', ['action' => 'reset']));
    }

    /**
     * Formal reviews: a message first, then the deletion, and none of both when the time was extended.
     */
    public function test_retention(): void {
        global $DB;
        $clock = $this->mock_clock_with_frozen(time());
        $this->fill();
        $clock->bump(23 * 30 * DAYSECS);
        retention::run();
        $this->assertSame(0, $this->access()->get_review()->get_int('timedelete'));
        $clock->bump(60 * DAYSECS);
        $sink = $this->redirectMessages();
        retention::run();
        retention::run();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $kinds = array_filter($sink->get_messages(), fn($message) => str_contains($message->subject, 'will be deleted'));
        $this->assertCount(1, $kinds);
        set_config('retentionformal', 48, 'local_examreview');
        retention::run();
        $this->assertSame(0, $this->access()->get_review()->get_int('timedelete'));
        set_config('retentionformal', 12, 'local_examreview');
        retention::run();
        $clock->bump(retention::NOTICE - 10);
        retention::run();
        $this->assertSame(1, $DB->count_records('local_examreview'));
        $clock->bump(20);
        retention::run();
        $this->assertSame(0, $DB->count_records('local_examreview'));
        $this->assertSame(0, array_sum($this->count_rows()));
    }

    /**
     * Learning reviews: everything of an attempt goes some months after the last change.
     */
    public function test_retention_learning(): void {
        global $DB;
        $clock = $this->mock_clock_with_frozen(time());
        $review = $this->generator->create_review(['quizid' => $this->exam->quiz->id, 'mode' => 'learning']);
        $row = ['reviewid' => $review->get_id(), 'slot' => 2, 'questionid' => 1, 'userid' => 5, 'timecreated' => time()];
        $DB->insert_record('local_examreview_practice', (object) ($row + ['attemptid' => 1, 'timemodified' => time()]));
        $DB->insert_record('local_examreview_practice', (object) ($row + ['attemptid' => 2, 'timemodified' => time()]));
        $later = ['timecreated' => time() + 100 * DAYSECS, 'text' => 'Why?', 'attemptid' => 2];
        $DB->insert_record('local_examreview_question', (object) ($later + $row));
        $clock->bump(200 * DAYSECS);
        retention::run();
        $this->assertSame(['2'], array_values($DB->get_fieldset('local_examreview_practice', 'attemptid')));
        $clock->bump(100 * DAYSECS);
        retention::run();
        $this->assertSame(0, array_sum($this->count_rows()));
    }

    /**
     * A text that was taken back and is being changed was not sent, so staff do not find it in the record.
     */
    public function test_unsent_text(): void {
        $this->fill();
        $student = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $attemptid = (int) $this->generator->create_attempt($this->exam, (int) $student->id)->get_attemptid();
        $this->setUser($student);
        $case = case_service::submit($this->access(), $attemptid, 1, 'unclear', 'This was sent.');
        case_service::withdraw($this->access(), $attemptid, 1);
        case_service::save_draft($this->access(), $attemptid, 1, 'unclear', 'Nobody reads this yet.', $case->revision + 1);
        $this->setAdminUser();
        $content = json_encode((new record_export($this->access()))->get_parts());
        $this->assertStringNotContainsString('Nobody reads this yet.', $content);
    }
}
