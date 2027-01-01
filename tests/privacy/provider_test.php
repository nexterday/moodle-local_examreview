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
 * Tests of the privacy provider.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_examreview\local\access;
use local_examreview\local\desk_service;
use local_examreview\local\record;

/**
 * Tests of finding, exporting and erasing people.
 *
 * @covers     \local_examreview\privacy\provider
 */
#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var string[] Columns that say nothing about a person. */
    private const TECHNICAL = [
        'id', 'reviewid', 'quizid', 'caseid', 'correctionid', 'replacesid', 'entryid', 'revision', 'lockuntil', 'overduesent',
        'previoushash', 'hash', 'total', 'done', 'refused', 'state',
    ];

    /** @var \stdClass the exam */
    private \stdClass $exam;

    /** @var \stdClass the student */
    private \stdClass $student;

    /** @var \stdClass the teacher who has decided */
    private \stdClass $teacher;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_examreview');
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_examreview');
        $this->exam = $generator->create_exam();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $this->teacher = $this->getDataGenerator()->create_and_enrol(
            $this->exam->course,
            'editingteacher',
            ['lastname' => 'Winterbottom']
        );
        $generator->create_review(['quizid' => $this->exam->quiz->id, 'holdrelease' => 1]);
        $generator->create_attempt($this->exam, (int) $this->student->id);
        $case = $generator->create_objection([
            'quizid' => $this->exam->quiz->id, 'userid' => $this->student->id, 'slot' => 2, 'text' => 'My own words',
        ]);
        $this->setUser($this->teacher);
        $access = access::from_cm((int) $this->exam->cm->id);
        $before = $access->get_attempt((int) $case->attemptid)->get_question_attempt(2)->get_mark();
        desk_service::save($access, (int) $case->id, (object) [
            'outcome' => 'uphold', 'mark' => 1.0, 'markbefore' => $before, 'reason' => 'Words of the teacher',
            'note' => 'Only for us',
            'revision' => (int) desk_service::hold($access, (int) $case->id)->revision,
        ]);
    }

    /**
     * Every column is declared or technical, and every text exists.
     */
    public function test_metadata(): void {
        global $DB;
        $declared = [];
        foreach (provider::get_metadata(new collection('local_examreview'))->get_collection() as $item) {
            $this->assertTrue(get_string_manager()->string_exists($item->get_summary(), 'local_examreview'), $item->get_summary());
            $declared[$item->get_name()] = $item->get_privacy_fields() ?: [];
            foreach ($declared[$item->get_name()] as $text) {
                $this->assertTrue(get_string_manager()->string_exists($text, 'local_examreview'), $text);
            }
        }
        foreach ($DB->get_tables(false) as $table) {
            if (str_starts_with($table, 'local_examreview_') && $table !== 'local_examreview_slot') {
                $this->assertArrayHasKey($table, $declared);
                $missing = array_diff(array_keys($DB->get_columns($table)), array_keys($declared[$table]), self::TECHNICAL);
                $this->assertSame([], array_values($missing), $table);
            }
        }
    }

    /**
     * Student and teacher are found in the quiz.
     */
    public function test_find(): void {
        foreach ([$this->student, $this->teacher] as $user) {
            $contexts = provider::get_contexts_for_userid((int) $user->id)->get_contextids();
            $this->assertEquals([$this->exam->context->id], array_values($contexts));
        }
        $list = new userlist($this->exam->context, 'local_examreview');
        provider::get_users_in_context($list);
        $this->assertContains((int) $this->student->id, array_map('intval', $list->get_userids()));
        $this->assertContains((int) $this->teacher->id, array_map('intval', $list->get_userids()));
    }

    /**
     * What was exported, as text.
     *
     * @param \stdClass $user the person
     * @param string $part text key of the part
     * @return string
     */
    private function export(\stdClass $user, string $part): string {
        writer::reset();
        $this->setUser($user);
        provider::export_user_data(new approved_contextlist($user, 'local_examreview', [$this->exam->context->id]));
        return json_encode(writer::with_context($this->exam->context)->get_data([
            get_string('pluginname', 'local_examreview'), get_string($part, 'local_examreview'),
        ]));
    }

    /**
     * A student gets the decision only once it is released, and nobody gets names of others.
     */
    public function test_export(): void {
        $text = $this->export($this->student, 'privacy:asstudent');
        $this->assertStringContainsString('My own words', $text);
        $this->assertStringNotContainsString('Words of the teacher', $text);
        $this->assertStringNotContainsString('decided', $text);
        $this->setUser($this->teacher);
        desk_service::release_all(access::from_cm((int) $this->exam->cm->id));
        $this->runAdhocTasks(\local_examreview\task\release::class);
        $text = $this->export($this->student, 'privacy:asstudent');
        $this->assertStringContainsString('Words of the teacher', $text);
        $this->assertStringNotContainsString('Only for us', $text);
        $this->assertStringNotContainsString('Winterbottom', $text);
        $text = $this->export($this->teacher, 'privacy:asstaff');
        $this->assertStringContainsString('Only for us', $text);
        $this->assertStringNotContainsString('My own words', $text);
        $this->assertStringNotContainsString('"userid"', $text);
    }

    /**
     * A teacher is erased: the decision stays without the name, and the chain of the record is still accepted.
     */
    public function test_delete_teacher(): void {
        global $DB;
        provider::delete_data_for_user(new approved_contextlist($this->teacher, 'local_examreview', [$this->exam->context->id]));
        $decision = $DB->get_record('local_examreview_decision', []);
        $this->assertSame(['Words of the teacher', '0'], [$decision->reason, (string) $decision->decidedby]);
        $this->assertSame([], provider::get_contexts_for_userid((int) $this->teacher->id)->get_contextids());
        $check = record::verify(access::from_cm((int) $this->exam->cm->id)->get_review()->get_id());
        $this->assertTrue($check->ok);
        $this->assertGreaterThan(0, $check->erased);
    }

    /**
     * A student is erased with all texts, and everybody at once.
     */
    public function test_delete_student_and_all(): void {
        global $DB;
        provider::delete_data_for_users(new approved_userlist($this->exam->context, 'local_examreview', [$this->student->id]));
        $this->assertSame([], provider::get_contexts_for_userid((int) $this->student->id)->get_contextids());
        foreach (['case', 'entry', 'decision'] as $table) {
            $this->assertSame(0, $DB->count_records('local_examreview_' . $table));
        }
        provider::delete_data_for_all_users_in_context($this->exam->context);
        $list = new userlist($this->exam->context, 'local_examreview');
        provider::get_users_in_context($list);
        $this->assertSame([], $list->get_userids());
        $this->assertSame(1, $DB->count_records('local_examreview'));
    }
}
