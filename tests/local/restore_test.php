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
 * Tests of backup, restore and copies.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Tests of a review that travels with its quiz.
 *
 * @covers     \local_examreview\local\restorer
 * @covers     \backup_local_examreview_plugin
 * @covers     \restore_local_examreview_plugin
 */
#[\PHPUnit\Framework\Attributes\CoversClass(restorer::class)]
final class restore_test extends \advanced_testcase {
    /** @var \stdClass the exam */
    private \stdClass $exam;

    /** @var \stdClass a student with a decided objection */
    private \stdClass $student;

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        set_config('enabled', 1, 'local_examreview');
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_examreview');
        $this->exam = $generator->create_exam();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $generator->create_review([
            'quizid' => $this->exam->quiz->id, 'usecode' => 1, 'roomcode' => 'ABCDEF', 'networks' => '192.0.2.0/24',
            'twoperson' => 0,
        ]);
        $generator->create_attempt($this->exam, (int) $this->student->id);
        $case = $generator->create_objection([
            'quizid' => $this->exam->quiz->id, 'userid' => $this->student->id, 'slot' => 2, 'text' => 'p<0.05 & more',
        ]);
        $access = access::from_cm((int) $this->exam->cm->id);
        $before = $access->get_attempt((int) $case->attemptid)->get_question_attempt(2)->get_mark();
        desk_service::save($access, (int) $case->id, (object) [
            'outcome' => 'uphold', 'mark' => 1.0, 'markbefore' => $before, 'reason' => 'You are right.', 'note' => '',
            'revision' => (int) desk_service::hold($access, (int) $case->id)->revision,
        ]);
    }

    /**
     * Saves the course and restores it as a new one.
     *
     * @param bool $people whether people come along
     * @param callable|null $change gets the path of the unpacked backup
     * @return access the restored quiz
     */
    private function travel(bool $people, ?callable $change = null): access {
        global $DB, $USER, $CFG;
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $backup = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->exam->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            $people ? \backup::MODE_SAMESITE : \backup::MODE_IMPORT,
            $USER->id
        );
        if ($people) {
            $backup->get_plan()->get_setting('users')->set_value(true);
        }
        $backup->execute_plan();
        $file = $backup->get_results()['backup_destination'] ?? null;
        $folder = $backup->get_backupid();
        $backup->destroy();
        if ($file) {
            $folder = 'examreview' . random_string(6);
            $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), make_backup_temp_directory($folder));
        }
        if ($change) {
            $change(make_backup_temp_directory($folder));
        }
        $courseid = \restore_dbops::create_new_course('Copy', 'copy' . random_string(5), $this->exam->course->category);
        $restore = new \restore_controller(
            $folder,
            $courseid,
            \backup::INTERACTIVE_NO,
            $people ? \backup::MODE_SAMESITE : \backup::MODE_IMPORT,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $this->assertTrue($restore->execute_precheck());
        $restore->execute_plan();
        $restore->destroy();
        $quizid = $DB->get_field('quiz', 'id', ['course' => $courseid], MUST_EXIST);
        return access::from_cm((int) get_coursemodule_from_instance('quiz', $quizid)->id);
    }

    /**
     * With people: objection, decision and record arrive with new numbers, and the chain is complete.
     */
    public function test_with_people(): void {
        global $DB;
        $access = $this->travel(true);
        $review = $access->get_review();
        $this->assertSame(review::PUBLISHED, $review->record->state);
        $this->assertNotSame('ABCDEF', $review->record->roomcode);
        $case = $DB->get_record('local_examreview_case', ['reviewid' => $review->get_id()], '*', MUST_EXIST);
        $attempt = $DB->get_record('quiz_attempts', ['id' => $case->attemptid], '*', MUST_EXIST);
        $this->assertEquals([$access->quiz->id, $this->student->id], [$attempt->quiz, $attempt->userid]);
        $this->assertSame('p<0.05 & more', $DB->get_field('local_examreview_entry', 'text', ['caseid' => $case->id]));
        $this->assertSame('You are right.', desk_service::get_last($case)->reason);
        $this->assertSame($review->get_id() . '-' . $case->id, $case->receipt);
        $check = record::verify($review->get_id());
        $this->assertTrue($check->ok);
        $this->assertGreaterThan(3, $check->rows);
        $this->assertStringContainsString('You are right.', (new record_export($access))->to_csv());
    }

    /**
     * Without people: only the settings, as a draft.
     */
    public function test_without_people(): void {
        global $DB;
        $access = $this->travel(false);
        $review = $access->get_review();
        $this->assertSame(review::DRAFT, $review->record->state);
        $this->assertSame('192.0.2.0/24', $review->record->networks);
        $this->assertSame(0, $DB->count_records('local_examreview_case', ['reviewid' => $review->get_id()]));
    }

    /**
     * A copy inside of the course.
     */
    public function test_duplicate(): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $actions = \core_courseformat\formatactions::cm($this->exam->course);
        if (method_exists($actions, 'duplicate')) {
            $copy = $actions->duplicate((int) $this->exam->cm->id);
        } else {
            // Moodle 5.0 and 5.1.
            $copy = duplicate_module($this->exam->course, get_fast_modinfo($this->exam->course)->get_cm($this->exam->cm->id));
        }
        $this->assertSame(review::DRAFT, access::from_cm((int) $copy->id)->get_review()->record->state);
    }

    /**
     * An edited file: unknown values are replaced, rows that do not fit are left out.
     */
    public function test_edited_file(): void {
        global $DB;
        $change = function (string $path): void {
            $file = glob("$path/activities/quiz_*/module.xml")[0];
            $text = file_get_contents($file);
            $changes = [
                '<networks>192.0.2.0/24</networks>' => '<networks>javascript:alert(1)</networks>',
                '<showmarks>2</showmarks>' => '<showmarks>99</showmarks>', '<mode>formal</mode>' => '<mode>../evil</mode>',
                '<outcome>uphold</outcome>' => '<outcome>pluginname</outcome>',
                '<action>objected</action>' => '<action>nothing</action>',
                "<userid>{$this->student->id}</userid>" => '<userid>999999</userid>',
            ];
            foreach ($changes as $from => $to) {
                $this->assertStringContainsString($from, $text);
                $text = str_replace($from, $to, $text);
            }
            file_put_contents($file, $text);
        };
        $review = $this->travel(true, $change)->get_review();
        $this->assertSame(['', 2, 'formal'], [
            (string) $review->record->networks, $review->get_int('showmarks'), $review->record->mode,
        ]);
        $find = ['reviewid' => $review->get_id()];
        $this->assertSame(0, $DB->count_records('local_examreview_case', $find));
        $this->assertSame(0, $DB->count_records('local_examreview_log', $find + ['action' => 'nothing']));
        $this->assertTrue(record::verify($review->get_id())->ok);
    }
}
