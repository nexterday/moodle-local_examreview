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
 * Callbacks for hooks of Moodle.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview;

use local_examreview\local\access;

/**
 * Adds the card to the page of the quiz.
 */
final class hook_callbacks {
    /**
     * Puts the card under the description of the quiz. A fault here must never keep anybody from an exam.
     *
     * @param \core\hook\output\before_http_headers $hook the hook
     */
    public static function add_quiz_card(\core\hook\output\before_http_headers $hook): void {
        global $PAGE;
        if (during_initial_install() || $PAGE->pagetype !== 'mod-quiz-view' || !$PAGE->cm || !access::is_enabled()) {
            return;
        }
        try {
            $access = access::from_cm((int) $PAGE->cm->id);
            if (!$access->review) {
                return;
            }
            $card = (new output\quiz_card($access))->export_for_template($hook->renderer);
            if ($card) {
                $intro = html_is_blank((string) $access->quiz->intro)
                    ? '' : format_module_intro('quiz', $access->quiz, $access->cm->id);
                $html = $hook->renderer->render_from_template('local_examreview/quiz_card', $card);
                $PAGE->activityheader->set_description($intro . $html);
            }
        } catch (\Throwable $e) {
            debugging('Exam review: the card on the quiz page failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
