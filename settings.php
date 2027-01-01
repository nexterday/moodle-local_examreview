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
 * Settings for the whole site.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$ADMIN->add('reports', new admin_externalpage(
    'local_examreview_office',
    new lang_string('office', 'local_examreview'),
    new moodle_url('/local/examreview/office.php'),
    'local/examreview:overview'
));

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_examreview', new lang_string('pluginname', 'local_examreview'));
    $ADMIN->add('localplugins', $settings);

    if ($ADMIN->fulltree) {
        $settings->add(new admin_setting_configcheckbox(
            'local_examreview/enabled',
            new lang_string('setting_enabled', 'local_examreview'),
            new lang_string('setting_enabled_desc', 'local_examreview'),
            0
        ));
        $settings->add(new admin_setting_configcheckbox(
            'local_examreview/allowlower',
            new lang_string('setting_allowlower', 'local_examreview'),
            new lang_string('setting_allowlower_desc', 'local_examreview'),
            0
        ));
        $numbers = ['maxcases' => 50, 'overduedays' => 7, 'mingroup' => 5, 'retentionformal' => 24, 'retentionlearning' => 6];
        foreach ($numbers as $name => $default) {
            $settings->add(new admin_setting_configtext(
                'local_examreview/' . $name,
                new lang_string('setting_' . $name, 'local_examreview'),
                new lang_string('setting_' . $name . '_desc', 'local_examreview'),
                $default,
                '/^[0-9]{1,4}$/',
                6
            ));
        }
    }
}
