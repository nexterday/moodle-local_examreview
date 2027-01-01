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
 * Form with times in the room.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\form;

use local_examreview\local\slot_service;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * One time, or several in a row.
 */
class slot_form extends \moodleform {
    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'slotid', 0);
        $mform->setType('slotid', PARAM_INT);
        $mform->addElement('date_time_selector', 'timestart', get_string('slot_start', 'local_examreview'));
        $numbers = ['minutes' => 60, 'places' => 20];
        if (empty($this->_customdata['slotid'])) {
            $numbers['count'] = 1;
        }
        foreach ($numbers as $name => $default) {
            $mform->addElement('text', $name, get_string('slot_' . $name, 'local_examreview'), ['size' => 5]);
            $mform->setType($name, PARAM_INT);
            $mform->setDefault($name, $default);
        }
        if (isset($numbers['count'])) {
            $mform->addHelpButton('count', 'slot_count', 'local_examreview');
        }
        $mform->addElement('text', 'room', get_string('slot_room', 'local_examreview'), ['size' => 30, 'maxlength' => 255]);
        $mform->setType('room', PARAM_RAW_TRIMMED);
        $this->add_action_buttons(!empty($this->_customdata['slotid']), get_string('save', 'local_examreview'));
    }

    #[\Override]
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $limits = ['minutes' => DAYMINS, 'places' => 10000, 'count' => slot_service::MAX_SERIES];
        foreach ($limits as $name => $limit) {
            if (isset($data[$name]) && ((int) $data[$name] < 1 || (int) $data[$name] > $limit)) {
                $errors[$name] = get_string('error_number', 'local_examreview', $limit);
            }
        }
        if ($data['timestart'] < \local_examreview\local\util::now() && empty($data['slotid'])) {
            $errors['timestart'] = get_string('error_slotpast', 'local_examreview');
        }
        return $errors;
    }
}
