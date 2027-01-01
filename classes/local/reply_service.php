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
 * Saved texts for answers.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Texts staff use again and again, kept for each review.
 */
final class reply_service {
    /** @var int Most texts of one review. */
    private const MOST = 50;

    /**
     * All texts of a review.
     *
     * @param review $review the review
     * @return \stdClass[] rows with id, name, text
     */
    public static function get_all(review $review): array {
        global $DB;
        return $DB->get_records('local_examreview_reply', ['reviewid' => $review->get_id()], 'name, id', 'id, name, text');
    }

    /**
     * Keeps a text. Its first words are its name.
     *
     * @param access $access the quiz and its review
     * @param string $text the text
     */
    public static function add(access $access, string $text): void {
        global $DB, $USER;
        $access->require('answer');
        $text = util::clean_text($text);
        $known = self::get_all($access->get_review());
        if (count($known) >= self::MOST || in_array($text, array_column($known, 'text'), true)) {
            return;
        }
        $DB->insert_record('local_examreview_reply', (object) [
            'reviewid' => $access->get_review()->get_id(), 'name' => shorten_text(strtok($text, "\n"), 60), 'text' => $text,
            'usermodified' => (int) $USER->id, 'timemodified' => util::now(),
        ]);
    }

    /**
     * Deletes a text.
     *
     * @param access $access the quiz and its review
     * @param int $id the text
     */
    public static function delete(access $access, int $id): void {
        global $DB;
        $access->require('answer');
        $DB->delete_records('local_examreview_reply', ['id' => $id, 'reviewid' => $access->get_review()->get_id()]);
    }
}
