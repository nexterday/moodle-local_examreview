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
 * Content of the page where a review is set up.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\check;
use local_examreview\local\publisher;
use local_examreview\local\readiness;
use local_examreview\local\review;
use local_examreview\local\review_repository;
use local_examreview\local\util;

/**
 * Presets, form, preview of the page of a student, and the check before publishing.
 */
final class setup_page implements \core\output\renderable, \core\output\templatable {
    /** @var string[] Ready-made settings and their icons. */
    private const PRESETS = ['open' => 'fa-book-open', 'room' => 'fa-door-closed', 'view' => 'fa-eye'];

    /** @var string[] Icons of the results. */
    private const ICONS = [
        check::BLOCK => 'fa-circle-xmark', check::WARN => 'fa-triangle-exclamation', check::OK => 'fa-circle-check',
    ];

    /**
     * Creates the content.
     *
     * @param access $access the quiz
     * @param review $review the review, perhaps not saved yet
     * @param check[]|null $checks results of the check, null before the first save
     * @param string $form the form as HTML
     */
    public function __construct(
        /** @var access the quiz */
        private readonly access $access,
        /** @var review the review */
        private readonly review $review,
        /** @var check[]|null results of the check */
        private readonly ?array $checks,
        /** @var string the form as HTML */
        private readonly string $form
    ) {
    }

    /**
     * Asks before something that students notice or that cannot be taken back.
     *
     * @param access $access the quiz and its review
     * @param string $action publish, withdraw or delete
     * @return string HTML
     */
    public static function get_question(access $access, string $action): string {
        global $DB;
        if (!$access->get_review()->is_formal() && $action !== 'delete') {
            return s(get_string('ask_' . $action . '_learning', 'local_examreview'));
        }
        $count = $DB->count_records_sql(
            'SELECT COUNT(DISTINCT userid) FROM {quiz_attempts} WHERE quiz = ? AND preview = 0 AND state = ?',
            [$access->quiz->id, \mod_quiz\quiz_attempt::FINISHED]
        );
        $window = \local_examreview\local\window::general($access->get_review());
        $dates = util::span($window->timeopen, $window->timeclose);
        return s(get_string('ask_' . $action, 'local_examreview', (object) ['dates' => $dates, 'count' => $count]));
    }

    /**
     * Carries out an action of the page.
     *
     * @param access $access the quiz and its review
     * @param string $action name of the action
     */
    public static function run(access $access, string $action): void {
        match ($action) {
            'publish' => publisher::publish($access),
            'withdraw' => publisher::withdraw($access),
            'closedoor' => readiness::close_door($access),
            'delete' => self::delete($access),
            default => throw new \moodle_exception('invalidaction', 'error'),
        };
    }

    /**
     * Deletes a draft nobody has used.
     *
     * @param access $access the quiz and its review
     */
    private static function delete(access $access): void {
        if ($access->get_review()->is_published() || publisher::is_used($access->get_review())) {
            throw new \moodle_exception('error_used', 'local_examreview');
        }
        review_repository::delete([$access->get_review()->get_id()]);
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $review = $this->review;
        $blocks = readiness::count_blocks($this->checks ?? []);
        $draft = !$review->is_published();
        $saved = $review->get_id() > 0;
        return [
            'cmid' => $this->access->cm->id,
            'sesskey' => sesskey(),
            'form' => $this->form,
            'presets' => $draft ? $this->export_presets() : [],
            'haspresets' => $draft,
            'saved' => $saved,
            'checks' => array_map(fn($check) => $this->export_check($check), $this->checks ?? []),
            'canpublish' => $saved && $draft && !$blocks,
            'blocked' => $saved && $draft && $blocks,
            'published' => $review->is_published() && !$review->is_final(),
            'dates' => $review->is_formal(), 'mode' => $review->record->mode,
            'canwithdraw' => $review->record->state === review::PUBLISHED && !publisher::is_used($review),
            'candelete' => $saved && $draft && !publisher::is_used($review),
            'final' => $review->is_final(),
            'preview' => $review->is_formal() || $draft ? $this->export_preview() : null,
        ];
    }

    /**
     * Ready-made settings as cards.
     *
     * @return array[]
     */
    private function export_presets(): array {
        $result = [];
        foreach (self::PRESETS as $name => $icon) {
            $result[] = [
                'name' => get_string('preset_' . $name, 'local_examreview'),
                'text' => get_string('preset_' . $name . '_desc', 'local_examreview'),
                'icon' => $icon,
                'values' => json_encode(review_repository::preset($name)),
                'url' => \local_examreview\local\page::url($this->access, 'setup', ['preset' => $name])->out(false),
            ];
        }
        return $result;
    }

    /**
     * One result of the check.
     *
     * @param check $check the result
     * @return array
     */
    private function export_check(check $check): array {
        return [
            'text' => $check->get_text(),
            'level' => $check->level,
            'levelname' => get_string('level_' . $check->level, 'local_examreview'),
            'icon' => self::ICONS[$check->level],
            'url' => $check->link ? $check->link->out(false) : '',
            'action' => $check->action,
            'button' => $check->action ? get_string('action_' . $check->action, 'local_examreview') : '',
            'cmid' => $this->access->cm->id,
            'sesskey' => sesskey(),
        ];
    }

    /**
     * What the preview shows before the first change in the form.
     *
     * @return array
     */
    private function export_preview(): array {
        $data = ['marks' => $this->review->get_int('showmarks') === \question_display_options::MARK_AND_MAX];
        $data['maxonly'] = $this->review->get_int('showmarks') === \question_display_options::MAX_ONLY;
        foreach (array_merge(review::DISPLAY, ['allowobject']) as $name) {
            $data[$name] = $this->review->is_on($name);
        }
        return $data + ['quiz' => util::name($this->access->quiz->name, $this->access->context())];
    }
}
