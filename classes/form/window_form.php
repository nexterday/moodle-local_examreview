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
 * Form for own dates of a person or a group.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Own dates.
 */
class window_form extends \moodleform {
    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $who = ['user' => get_string('who_user', 'local_examreview')];
        if ($this->_customdata['groups']) {
            $who['group'] = get_string('who_group', 'local_examreview');
        }
        $mform->addElement('select', 'who', get_string('who', 'local_examreview'), $who);
        $people = [0 => ''] + array_map('s', $this->_customdata['people']);
        $mform->addElement('autocomplete', 'userid', get_string('who_user', 'local_examreview'), $people);
        $mform->hideIf('userid', 'who', 'neq', 'user');
        if ($this->_customdata['groups']) {
            $groups = array_map('s', $this->_customdata['groups']);
            $mform->addElement('select', 'groupid', get_string('who_group', 'local_examreview'), $groups);
            $mform->hideIf('groupid', 'who', 'neq', 'group');
        }
        foreach (['timeopen', 'timeclose', 'timeobject'] as $name) {
            $mform->addElement('date_time_selector', $name, get_string($name, 'local_examreview'));
            $mform->setDefault($name, $this->_customdata['defaults'][$name]);
        }
        if (!empty($this->_customdata['defaults']['maxminutes'])) {
            $mform->addElement('text', 'maxminutes', get_string('maxminutes', 'local_examreview'), ['size' => 5]);
            $mform->setType('maxminutes', PARAM_INT);
            $mform->setDefault('maxminutes', $this->_customdata['defaults']['maxminutes']);
        }
        $mform->addElement('text', 'reason', get_string('ownreason', 'local_examreview'), ['size' => 40, 'maxlength' => 255]);
        $mform->setType('reason', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('reason', 'ownreason', 'local_examreview');
        $this->add_action_buttons(false, get_string('save', 'local_examreview'));
    }

    #[\Override]
    public function validation($data, $files) {
        $errors = parent::validation($data, $files) + setup_form::check_dates($data);
        if (isset($data['maxminutes']) && ((int) $data['maxminutes'] < 1 || (int) $data['maxminutes'] > DAYMINS)) {
            $errors['maxminutes'] = get_string('error_number', 'local_examreview', DAYMINS);
        }
        if ($data['who'] === 'user' && empty($data['userid'])) {
            $errors['userid'] = get_string('error_person', 'local_examreview');
        }
        return $errors;
    }
}
