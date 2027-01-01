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
 * Facts of Moodle that the plugin is built on.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview;

use mod_quiz\grade_calculator;
use mod_quiz\quiz_attempt;
use question_display_options;
use question_engine;

/**
 * Fails when a new Moodle version changes something the plugin relies on.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class proof_test extends \advanced_testcase {
    /**
     * Test data generator of the plugin.
     *
     * @return \local_examreview_generator
     */
    private function generator(): \local_examreview_generator {
        return $this->getDataGenerator()->get_plugin_generator('local_examreview');
    }

    /**
     * Files of a question carry usage and slot in their address, and the engine hides files of hidden feedback.
     */
    public function test_question_file_addresses(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $exam = $this->generator()->create_exam([['multichoice', 'two_of_four']]);
        $question = $exam->questions[1];
        $contextid = (int) $DB->get_field('question_categories', 'contextid', ['id' => $question->category]);
        $name = "a (1) 'b' & \u{fc}].png";
        $html = '<p><img src="@@PLUGINFILE@@/' . rawurlencode($name) . '" alt=""></p>';
        $DB->update_record('question', (object) [
            'id' => $question->id, 'questiontext' => $html, 'questiontextformat' => FORMAT_HTML, 'generalfeedback' => $html,
            'generalfeedbackformat' => FORMAT_HTML,
        ]);
        foreach (['questiontext', 'generalfeedback'] as $area) {
            get_file_storage()->create_file_from_string([
                'contextid' => $contextid, 'component' => 'question', 'filearea' => $area, 'itemid' => $question->id,
                'filepath' => '/', 'filename' => $name,
            ], 'picture');
        }
        \question_bank::notify_question_edited($question->id);
        $student = $this->getDataGenerator()->create_and_enrol($exam->course);
        $attempt = $this->generator()->create_attempt($exam, (int) $student->id, [1 => 'One']);

        $quba = question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $options = new question_display_options();
        $options->readonly = true;
        $rendered = $quba->render_question(1, $options, '1');
        $start = "/pluginfile.php/$contextid/question/questiontext/{$attempt->get_uniqueid()}/1/{$question->id}/";
        $this->assertStringContainsString($start, $rendered);
        $this->assertStringContainsString(str_replace('questiontext', 'generalfeedback', $start), $rendered);

        $args = [(string) $question->id, $name];
        $this->assertTrue($quba->check_file_access(1, $options, 'question', 'generalfeedback', $args, false));
        $options->generalfeedback = question_display_options::HIDDEN;
        $this->assertFalse($quba->check_file_access(1, $options, 'question', 'generalfeedback', $args, false));
    }

    /**
     * A mark given through the engine reaches total, grade and gradebook, and a regrade keeps it.
     */
    public function test_mark_survives_regrade(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        require_once($CFG->libdir . '/gradelib.php');
        $this->setAdminUser();
        $exam = $this->generator()->create_exam();
        $student = $this->getDataGenerator()->create_and_enrol($exam->course);
        $attempt = $this->generator()->create_attempt($exam, (int) $student->id);

        $quba = question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $before = (float) $quba->get_total_mark();
        $quba->manual_grade(1, '', 0.75, FORMAT_HTML);
        question_engine::save_questions_usage_by_activity($quba);
        $DB->set_field('quiz_attempts', 'sumgrades', $quba->get_total_mark(), ['id' => $attempt->get_attemptid()]);
        grade_calculator::create($attempt->get_quizobj())->recompute_final_grade((int) $student->id);

        $expected = ($before + 0.75) / 2 * 10;
        $grades = grade_get_grades($exam->course->id, 'mod', 'quiz', $exam->quiz->id, $student->id);
        $this->assertEqualsWithDelta($expected, (float) $grades->items[0]->grades[$student->id]->grade, 0.0001);

        $quba = question_engine::load_questions_usage_by_activity($attempt->get_uniqueid());
        $quba->regrade_all_questions(true);
        question_engine::save_questions_usage_by_activity($quba);
        $again = quiz_attempt::create($attempt->get_attemptid())->get_question_usage();
        $this->assertEqualsWithDelta(0.75, $again->get_question_mark(1), 0.0001);
    }
}
