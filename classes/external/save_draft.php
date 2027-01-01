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
 * Web service: keeps an objection that is not sent yet.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_examreview\local\access;
use local_examreview\local\case_service;
use local_examreview\local\util;

/**
 * Called by the page while a student types.
 */
class save_draft extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module of the quiz'),
            'attemptid' => new external_value(PARAM_INT, 'The attempt'),
            'slot' => new external_value(PARAM_INT, 'The question, 0 for the whole exam'),
            'reason' => new external_value(PARAM_ALPHA, 'Short name of the reason, or empty'),
            'text' => new external_value(PARAM_RAW, 'The text so far'),
            'revision' => new external_value(PARAM_INT, 'Revision the page knows'),
        ]);
    }

    /**
     * Keeps the text.
     *
     * @param int $cmid course module of the quiz
     * @param int $attemptid the attempt
     * @param int $slot the question, 0 for the whole exam
     * @param string $reason short name of the reason, or empty
     * @param string $text the text so far
     * @param int $revision revision the page knows
     * @return array
     */
    public static function execute(
        int $cmid,
        int $attemptid,
        int $slot,
        string $reason,
        string $text,
        int $revision
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid, 'attemptid' => $attemptid, 'slot' => $slot, 'reason' => $reason, 'text' => $text,
            'revision' => $revision,
        ]);
        $access = access::from_cm($params['cmid']);
        self::validate_context($access->context());
        require_capability('local/examreview:review', $access->context(), null, false);
        $new = case_service::save_draft(
            $access,
            $params['attemptid'],
            $params['slot'],
            $params['reason'],
            $params['text'],
            $params['revision']
        );
        return ['revision' => $new, 'time' => userdate(util::now(), get_string('strftimetime', 'langconfig'))];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'revision' => new external_value(PARAM_INT, 'The new revision, 0 when nothing is stored'),
            'time' => new external_value(PARAM_TEXT, 'Time of the server, for the reader'),
        ]);
    }
}
