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
 * Tests of settings, texts and the record.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Tests of the base classes.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_examreview\local\review
 * @covers     \local_examreview\local\review_repository
 * @covers     \local_examreview\local\record
 * @covers     \local_examreview\local\util
 * @covers     \local_examreview\local\life
 */
#[\PHPUnit\Framework\Attributes\CoversClass(review::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(review_repository::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(record::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(util::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(life::class)]
final class base_test extends \advanced_testcase {
    /**
     * A published review for a new quiz.
     *
     * @param array $settings settings that differ
     * @return review
     */
    private function review(array $settings = []): review {
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->getDataGenerator()->create_course()->id]);
        return $this->getDataGenerator()->get_plugin_generator('local_examreview')
            ->create_review($settings + ['quizid' => $quiz->id]);
    }

    /**
     * The state follows the dates without any task.
     */
    public function test_state_follows_dates(): void {
        $this->resetAfterTest();
        $review = $this->review(['timeopen' => 1000, 'timeclose' => 2000, 'timeobject' => 3000]);
        $this->assertSame(review::PUBLISHED, $review->get_state(999));
        $this->assertSame(review::OPEN, $review->get_state(1000));
        $this->assertSame(review::OPEN, $review->get_state(3000));
        $this->assertSame(review::DECIDING, $review->get_state(3001));
        $closed = review_repository::set($review, ['state' => review::FINAL]);
        $this->assertSame(review::FINAL, $closed->get_state(1500));
    }

    /**
     * A page that was opened before somebody else has saved cannot overwrite the newer settings.
     */
    public function test_old_page_cannot_overwrite(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $review = $this->review();
        $saved = review_repository::save($review, ['place' => 'Room A', 'state' => 'final'], 1);
        $this->assertSame('Room A', $saved->record->place);
        $this->assertSame(review::PUBLISHED, $saved->record->state, 'The state cannot be set through the form.');
        $this->expectExceptionMessage(get_string('error_changed', 'local_examreview'));
        review_repository::save($review, ['place' => 'Room B'], 1);
    }

    /**
     * The chain of the record shows a changed and a removed row.
     */
    public function test_record_shows_changes(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $review = $this->review();
        foreach (['published', 'viewed', 'final'] as $action) {
            record::add($review, $action, ['detail' => 'p<0.05 & more']);
        }
        $good = record::verify($review->get_id());
        $this->assertTrue($good->ok);
        $this->assertSame(3, $good->rows);

        $rows = array_values($DB->get_records('local_examreview_log', ['reviewid' => $review->get_id()], 'id'));
        $DB->set_field('local_examreview_log', 'detail', 'other', ['id' => $rows[1]->id]);
        $this->assertSame((int) $rows[1]->id, record::verify($review->get_id())->broken);
        $DB->delete_records('local_examreview_log', ['id' => $rows[1]->id]);
        $this->assertSame((int) $rows[2]->id, record::verify($review->get_id())->broken);
    }

    /**
     * Texts stay as they were written, without control characters, and not longer than the limit.
     */
    public function test_texts(): void {
        $this->assertSame("p<0.05\nA & B", util::clean_text(" p<0.05\r\nA &\x07 B "));
        $this->assertSame('&lt;b&gt;Ann&lt;/b&gt;<br>' . "\n" . 'x', util::text_html("<b>Ann</b>\nx"));
        $this->assertSame(util::MAX_TEXT, \core_text::strlen(util::clean_text(str_repeat("\u{fc}", util::MAX_TEXT))));
        $this->expectException(\moodle_exception::class);
        util::clean_text(str_repeat('a', util::MAX_TEXT + 1));
    }

    /**
     * Deleting a review leaves nothing in any table of the plugin.
     */
    public function test_delete_leaves_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $review = $this->review();
        $id = $review->get_id();
        record::add($review, 'published');
        $DB->insert_record('local_examreview_slot', (object) [
            'reviewid' => $id, 'timestart' => 1, 'timeend' => 2, 'places' => 3, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        review_repository::delete([$id]);
        foreach ($DB->get_manager()->get_install_xml_schema()->getTables() as $table) {
            if (str_starts_with($table->getName(), 'local_examreview')) {
                $this->assertSame(0, $DB->count_records($table->getName()), $table->getName());
            }
        }
    }
}
