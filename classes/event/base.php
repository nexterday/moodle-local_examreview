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
 * Common parts of the events of this plugin.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\event;

/**
 * Base of all events: same link, name and description pattern.
 */
abstract class base extends \core\event\base {
    /**
     * Short name of the event class, used for the language strings.
     *
     * @return string
     */
    protected static function short_name(): string {
        $parts = explode('\\', static::class);
        return end($parts);
    }

    #[\Override]
    public static function get_name() {
        return get_string('event_' . static::short_name(), 'local_examreview');
    }

    #[\Override]
    public function get_description() {
        $text = "The user with id '$this->userid' caused '" . static::short_name() . "' with id '$this->objectid'";
        if ($this->relateduserid) {
            $text .= " for the user with id '$this->relateduserid'";
        }
        return $text . " in the exam review of the course module with id '$this->contextinstanceid'.";
    }

    #[\Override]
    public function get_url() {
        return new \moodle_url('/local/examreview/index.php', ['id' => $this->courseid]);
    }

    #[\Override]
    public static function get_objectid_mapping() {
        // Reviews of a copied quiz start from the beginning, so old log rows have nothing to point to.
        return self::NOT_MAPPED;
    }

    #[\Override]
    public static function get_other_mapping() {
        return false;
    }
}
