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
 * Events of Moodle this plugin follows.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    ['eventname' => '\core\event\course_module_deleted', 'callback' => '\local_examreview\observer::module_deleted'],
    ['eventname' => '\core\event\course_deleted', 'callback' => '\local_examreview\observer::course_deleted'],
    ['eventname' => '\mod_quiz\event\attempt_deleted', 'callback' => '\local_examreview\observer::attempt_deleted'],
    ['eventname' => '\core\event\course_reset_ended', 'callback' => '\local_examreview\observer::course_reset'],
    ['eventname' => '\core\event\group_deleted', 'callback' => '\local_examreview\observer::group_deleted'],
    ['eventname' => '\core\event\user_deleted', 'callback' => '\local_examreview\observer::user_deleted'],
];
