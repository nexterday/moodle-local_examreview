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
 * Reads and writes the settings of reviews.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * The only place that writes the table local_examreview.
 */
final class review_repository {
    /** @var string[] What staff can change. Everything else is set by the plugin itself. */
    private const EDITABLE = [
        'mode', 'timeopen', 'timeclose', 'timeobject', 'showmarks', 'showcorrectness', 'showrightanswer', 'showfeedback',
        'showgeneral', 'showcomment', 'showhistory', 'showtotal', 'allowobject', 'allowwhole', 'showmarkers', 'blind',
        'holdrelease', 'twoperson', 'allowlower', 'networks', 'usecode', 'maxminutes', 'usebooking', 'place', 'instructions',
        'startwhen', 'tries', 'askquestions', 'mingroup',
    ];

    /**
     * The review of a quiz.
     *
     * @param int $quizid the quiz
     * @return review|null null when none was set up
     */
    public static function from_quiz(int $quizid): ?review {
        global $DB;
        $record = $DB->get_record('local_examreview', ['quizid' => $quizid]);
        return $record ? new review($record) : null;
    }

    /**
     * A review by its number.
     *
     * @param int $id the number
     * @return review
     */
    public static function from_id(int $id): review {
        global $DB;
        return new review($DB->get_record('local_examreview', ['id' => $id], '*', MUST_EXIST));
    }

    /**
     * A review that has not been saved yet.
     *
     * @param \stdClass $quiz row of the quiz
     * @param string $mode formal or learning
     * @return review
     */
    public static function blank(\stdClass $quiz, string $mode = review::MODE_FORMAL): review {
        $record = (object) ([
            'quizid' => (int) $quiz->id, 'courseid' => (int) $quiz->course, 'mode' => $mode, 'state' => review::DRAFT,
            'timeopen' => 0, 'timeclose' => 0, 'timeobject' => 0, 'networks' => '', 'roomcode' => null, 'place' => '',
            'instructions' => '', 'startwhen' => 0, 'tries' => 2, 'askquestions' => 1,
            'mingroup' => max(2, (int) get_config('local_examreview', 'mingroup') ?: 5), 'revision' => 1,
        ] + self::preset('open'));
        return new review($record);
    }

    /**
     * Ready-made settings for the usual kinds of review.
     *
     * @param string $name open, room or view
     * @return array setting => value
     */
    public static function preset(string $name): array {
        $all = [
            'showmarks' => \question_display_options::MARK_AND_MAX, 'showcorrectness' => 1, 'showrightanswer' => 1,
            'showfeedback' => 1, 'showgeneral' => 1, 'showcomment' => 1, 'showhistory' => 0, 'showtotal' => 1,
            'allowobject' => 1, 'allowwhole' => 0, 'showmarkers' => 0, 'blind' => 0, 'holdrelease' => 0, 'twoperson' => 0,
            'allowlower' => 0, 'usecode' => 0, 'maxminutes' => 0, 'usebooking' => 0,
        ];
        return match ($name) {
            'room' => ['usecode' => 1, 'maxminutes' => 60, 'usebooking' => 1, 'holdrelease' => 1] + $all,
            'view' => ['allowobject' => 0] + $all,
            default => $all,
        };
    }

    /**
     * Saves what staff have entered.
     *
     * @param review $review the review as it was read
     * @param array $changes setting => new value, other keys are ignored
     * @param int|null $revision revision the page was based on, null for code that has just read the row
     * @return review the review as it is stored now
     */
    public static function save(review $review, array $changes, ?int $revision = null): review {
        $changes = array_intersect_key($changes, array_flip(self::EDITABLE));
        return util::locked('quiz' . $review->get_quizid(), function () use ($review, $changes, $revision) {
            global $DB, $USER;
            $stored = self::from_quiz($review->get_quizid());
            if ($stored && $stored->is_final()) {
                throw new \moodle_exception('error_final', 'local_examreview');
            }
            // A page left open overnight must not put back what a colleague has changed since.
            if ($stored && $revision !== null && $stored->get_int('revision') !== $revision) {
                throw new \moodle_exception('error_changed', 'local_examreview');
            }
            $now = util::now();
            $record = (object) array_merge((array) ($stored->record ?? $review->record), $changes);
            $record->timemodified = $now;
            $record->usermodified = (int) $USER->id;
            if ($stored) {
                $record->revision = $stored->get_int('revision') + 1;
                $DB->update_record('local_examreview', $record);
            } else {
                $record->timecreated = $now;
                $record->id = $DB->insert_record('local_examreview', $record);
            }
            return self::from_id((int) $record->id);
        });
    }

    /**
     * Sets columns that only the plugin itself changes.
     *
     * @param review $review the review
     * @param array $values column => value
     * @return review the review as it is stored now
     */
    public static function set(review $review, array $values): review {
        global $DB;
        $DB->update_record('local_examreview', (object) (['id' => $review->get_id()] + $values));
        return self::from_id($review->get_id());
    }

    /**
     * Deletes reviews with everything that belongs to them.
     *
     * @param int[] $reviewids the reviews
     */
    public static function delete(array $reviewids): void {
        foreach ($reviewids as $id) {
            life::delete_review((int) $id);
        }
    }
}
