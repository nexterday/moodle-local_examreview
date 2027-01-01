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
 * What all pages of the plugin have in common.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Prepares a page after the login was checked.
 */
final class page {
    /**
     * Sets address and title, and stops when the plugin is switched off.
     *
     * @param string $script name of the file without ".php"
     * @param int $cmid course module of the quiz
     * @param string $title string for the title of the page
     * @param array $params more parameters of the address
     * @return access
     */
    public static function open(string $script, int $cmid, string $title, array $params = []): access {
        global $PAGE;
        $access = access::from_cm($cmid);
        $PAGE->set_url(new \moodle_url("/local/examreview/$script.php", ['id' => $cmid] + $params));
        $PAGE->set_pagelayout('incourse');
        $name = util::name($access->quiz->name, $access->context());
        $PAGE->set_title(get_string($title, 'local_examreview') . ': ' . $name);
        $PAGE->set_heading($access->course->fullname);
        $PAGE->activityheader->disable();
        $PAGE->add_body_class('examreview-page');
        if (!in_array($script, ['view', 'practice'])) {
            $PAGE->set_secondary_active_tab('local_examreview');
        }
        if (!access::is_enabled()) {
            throw new \moodle_exception('error_disabled', 'local_examreview');
        }
        return $access;
    }

    /**
     * Address of a page of a review.
     *
     * @param access $access the quiz
     * @param string $script name of the file without ".php"
     * @param array $params more parameters
     * @return \moodle_url
     */
    public static function url(access $access, string $script, array $params = []): \moodle_url {
        return new \moodle_url("/local/examreview/$script.php", ['id' => $access->cm->id] + $params);
    }
}
