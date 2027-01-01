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
 * Web services of the plugin.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_examreview_hold_case' => [
        'classname' => \local_examreview\external\hold_case::class,
        'description' => 'Keeps a case free from others while somebody works on it.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/examreview:viewcases',
    ],
    'local_examreview_save_draft' => [
        'classname' => \local_examreview\external\save_draft::class,
        'description' => 'Keeps an objection that is not sent yet.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/examreview:review',
    ],
];
