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
 * Publishes a review and tells students about its dates.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Steps between draft, published and back.
 */
final class publisher {
    /**
     * Publishes a review.
     *
     * @param access $access the quiz and its review
     * @return review
     */
    public static function publish(access $access): review {
        global $USER;
        $access->require('manage');
        $review = util::locked('quiz' . $access->quiz->id, function () use ($access, $USER) {
            $fresh = review_repository::from_id($access->get_review()->get_id());
            if ($fresh->is_published()) {
                return null;
            }
            if (readiness::count_blocks((new readiness(access::from_cm((int) $access->cm->id)))->get_checks())) {
                throw new \moodle_exception('error_notready', 'local_examreview');
            }
            return review_repository::set($fresh, [
                'state' => review::PUBLISHED, 'timepublished' => util::now(), 'publishedby' => (int) $USER->id,
                'remindersent' => 0, 'dooralert' => 0,
            ]);
        });
        if (!$review) {
            // A double click, or a colleague was faster. Students get one message, not two.
            return review_repository::from_id($access->get_review()->get_id());
        }
        record::add($review, 'published', ['detail' => self::describe_dates($review)]);
        self::trigger($access, $review, \local_examreview\event\review_published::class);
        if ($review->is_formal()) {
            notifier::queue($review, 'published');
        }
        return $review;
    }

    /**
     * Takes a published review back to a draft. Possible only while nobody has looked at an exam.
     *
     * @param access $access the quiz and its review
     */
    public static function withdraw(access $access): void {
        $access->require('manage');
        $review = util::locked('quiz' . $access->quiz->id, function () use ($access) {
            $fresh = review_repository::from_id($access->get_review()->get_id());
            if ($fresh->record->state !== review::PUBLISHED || self::is_used($fresh)) {
                throw new \moodle_exception('error_used', 'local_examreview');
            }
            return review_repository::set($fresh, ['state' => review::DRAFT, 'timepublished' => 0]);
        });
        record::add($review, 'withdrawn');
        if ($review->is_formal()) {
            notifier::queue($review, 'withdrawn');
        }
    }

    /**
     * Saves new settings, and tells students when dates they know have changed.
     *
     * @param access $access the quiz and its review
     * @param array $changes setting => value
     * @param int|null $revision revision the form was based on
     * @return review
     */
    public static function save(access $access, array $changes, ?int $revision): review {
        $access->require('manage');
        $before = $access->review ?? review_repository::blank($access->quiz, $changes['mode'] ?? review::MODE_FORMAL);
        if ($before->is_published()) {
            unset($changes['mode']);
        }
        $after = room::ensure_code(review_repository::save($before, $changes, $revision));
        if (!$before->get_id()) {
            record::add($after, 'created');
            return $after;
        }
        $olddates = self::get_dates($before);
        if ($olddates !== self::get_dates($after)) {
            record::add($after, 'rescheduled', ['detail' => self::describe_dates($after)]);
            if ($after->is_published() && $after->is_formal()) {
                notifier::queue($after, 'changed', ['old' => $olddates]);
            }
        } else {
            record::add($after, 'changed');
        }
        return $after;
    }

    /**
     * Whether somebody has looked at an exam or sent an objection.
     *
     * @param review $review the review
     * @return bool
     */
    public static function is_used(review $review): bool {
        global $DB;
        return $DB->record_exists('local_examreview_visit', ['reviewid' => $review->get_id()])
            || $DB->record_exists('local_examreview_case', ['reviewid' => $review->get_id()])
            || $DB->record_exists('local_examreview_practice', ['reviewid' => $review->get_id()])
            || $DB->record_exists('local_examreview_question', ['reviewid' => $review->get_id()]);
    }

    /**
     * What students have been told: dates and place.
     *
     * @param review $review the review
     * @return array
     */
    private static function get_dates(review $review): array {
        return [
            'timeopen' => $review->get_int('timeopen'), 'timeclose' => $review->get_int('timeclose'),
            'timeobject' => $review->is_on('allowobject') ? $review->get_object_deadline() : 0,
            'place' => (string) $review->record->place,
        ];
    }

    /**
     * The dates in a form that means the same in every language and time zone.
     *
     * @param review $review the review
     * @return string
     */
    private static function describe_dates(review $review): string {
        $times = array_slice(self::get_dates($review), 0, 3);
        return implode(' ', array_map(fn($time) => $time ? gmdate('Y-m-d\TH:i\Z', $time) : '-', $times));
    }

    /**
     * Writes an event about a review.
     *
     * @param access $access the quiz
     * @param review $review the review
     * @param string $class class of the event
     * @param array $more relateduserid
     */
    public static function trigger(access $access, review $review, string $class, array $more = []): void {
        $class::create(['context' => $access->context(), 'objectid' => $review->get_id()] + $more)->trigger();
    }
}
