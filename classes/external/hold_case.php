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
 * Web service: somebody works on a case.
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
use local_examreview\local\desk_service;

/**
 * Called by the page of a case when it opens, and again while it stays open.
 */
class hold_case extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module of the quiz'),
            'caseid' => new external_value(PARAM_INT, 'The case'),
        ]);
    }

    /**
     * Takes the case, or says who has it.
     *
     * @param int $cmid course module of the quiz
     * @param int $caseid the case
     * @return array
     */
    public static function execute(int $cmid, int $caseid): array {
        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid, 'caseid' => $caseid]);
        $access = access::from_cm($params['cmid']);
        self::validate_context($access->context());
        $case = desk_service::hold($access, $params['caseid']);
        $holder = desk_service::get_holder($case);
        return [
            'holder' => $holder ? fullname(\core_user::get_user($holder)) : '', 'revision' => (int) $case->revision,
        ];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'holder' => new external_value(PARAM_RAW, 'Name of somebody else who has the case, as plain text'),
            'revision' => new external_value(PARAM_INT, 'Present revision of the case'),
        ]);
    }
}
