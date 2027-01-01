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
 * One exam review, as the other classes use it.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Settings and state of the review of one quiz.
 *
 * "Open" and "deciding" are worked out from the dates and never stored, so a late cron changes nothing for a student.
 */
final class review {
    /** @var string Students see the marked exam and can object. */
    public const MODE_FORMAL = 'formal';

    /** @var string Students try their wrong answers again. */
    public const MODE_LEARNING = 'learning';

    /** @var string[] Kinds of review that can be chosen. */
    public const MODES = [self::MODE_FORMAL, self::MODE_LEARNING];

    /** @var string Being set up, nobody but staff sees it. */
    public const DRAFT = 'draft';

    /** @var string Announced, the dates decide what is possible. */
    public const PUBLISHED = 'published';

    /** @var string Students can look at their exam now. Never stored. */
    public const OPEN = 'open';

    /** @var string The window has closed and staff work on the cases. Never stored. */
    public const DECIDING = 'deciding';

    /** @var string Finished and sealed. */
    public const FINAL = 'final';

    /** @var string[] Settings that say what of an answer a student sees. */
    public const DISPLAY = [
        'showmarks', 'showcorrectness', 'showrightanswer', 'showfeedback', 'showgeneral', 'showcomment', 'showhistory',
        'showtotal',
    ];

    /**
     * Wraps a row of the table local_examreview.
     *
     * @param \stdClass $record the row
     */
    public function __construct(
        /** @var \stdClass the row of the database */
        public readonly \stdClass $record
    ) {
    }

    /**
     * Number of the review.
     *
     * @return int
     */
    public function get_id(): int {
        return (int) ($this->record->id ?? 0);
    }

    /**
     * Number of the quiz.
     *
     * @return int
     */
    public function get_quizid(): int {
        return (int) $this->record->quizid;
    }

    /**
     * Reads a setting that holds a number.
     *
     * @param string $name name of the column
     * @return int
     */
    public function get_int(string $name): int {
        return (int) ($this->record->$name ?? 0);
    }

    /**
     * Whether a switch is on.
     *
     * @param string $name name of the column
     * @return bool
     */
    public function is_on(string $name): bool {
        return !empty($this->record->$name);
    }

    /**
     * Whether this is the formal mode.
     *
     * @return bool
     */
    public function is_formal(): bool {
        return $this->record->mode === self::MODE_FORMAL;
    }

    /**
     * Whether students have been told about the review.
     *
     * @return bool
     */
    public function is_published(): bool {
        return $this->record->state !== self::DRAFT;
    }

    /**
     * Whether the review is sealed.
     *
     * @return bool
     */
    public function is_final(): bool {
        return $this->record->state === self::FINAL;
    }

    /**
     * Last moment for an objection in the general dates.
     *
     * @return int
     */
    public function get_object_deadline(): int {
        return $this->get_int('timeobject') ?: $this->get_int('timeclose');
    }

    /**
     * The state as of now.
     *
     * @param int|null $now the time to judge by, the present if left out
     * @return string one of the constants
     */
    public function get_state(?int $now = null): string {
        if ($this->record->state !== self::PUBLISHED) {
            return $this->record->state;
        }
        $now ??= util::now();
        if ($now < $this->get_int('timeopen')) {
            return self::PUBLISHED;
        }
        $end = max($this->get_int('timeclose'), $this->is_on('allowobject') ? $this->get_object_deadline() : 0);
        return ($end && $now > $end) ? self::DECIDING : self::OPEN;
    }
}
