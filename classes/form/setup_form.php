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
 * Form with the settings of a review.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\form;

use local_examreview\local\desk_service;
use local_examreview\local\review;
use local_examreview\local\room;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Settings of a review. The names of the fields are the columns of the table local_examreview.
 */
class setup_form extends \moodleform {
    /** @var string[] Switches of the part "What students see". */
    public const SWITCHES = [
        'showtotal', 'showcorrectness', 'showrightanswer', 'showfeedback', 'showgeneral', 'showcomment', 'showhistory',
    ];

    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'revision', 0);
        $mform->setType('revision', PARAM_INT);

        $modes = [];
        foreach (review::MODES as $mode) {
            $modes[$mode] = get_string('mode_' . $mode, 'local_examreview');
        }
        $mform->addElement('select', 'mode', get_string('mode', 'local_examreview'), $modes);
        $mform->addHelpButton('mode', 'mode', 'local_examreview');
        if (!empty($this->_customdata['published'])) {
            $mform->hardFreeze('mode');
        }
        // Before the publication the kind can still change, so the form has the parts of both and the script hides one.
        $only = empty($this->_customdata['published']) ? '' : $this->_customdata['mode'];
        if ($only !== review::MODE_LEARNING) {
            $this->add_dates();
            $this->add_display();
            $this->add_supervision();
            $this->add_objections();
            $this->add_decisions();
        }
        if ($only !== review::MODE_FORMAL) {
            $this->add_practice();
        }
        $this->add_action_buttons(false, get_string('save', 'local_examreview'));
    }

    /**
     * Dates and place.
     */
    private function add_dates(): void {
        $mform = $this->_form;
        $mform->addElement('header', 'dateshdr', get_string('set_dates', 'local_examreview'));
        foreach (['timeopen', 'timeclose'] as $name) {
            $mform->addElement('date_time_selector', $name, get_string($name, 'local_examreview'), ['optional' => true]);
            $mform->hideIf($name, 'mode', 'eq', review::MODE_LEARNING);
        }
        $mform->addElement('text', 'place', get_string('place', 'local_examreview'), ['size' => 40, 'maxlength' => 255]);
        $mform->setType('place', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('place', 'place', 'local_examreview');
        $mform->hideIf('place', 'mode', 'eq', review::MODE_LEARNING);
        $mform->addElement('textarea', 'instructions', get_string('instructions', 'local_examreview'), ['rows' => 3, 'cols' => 50]);
        $mform->setType('instructions', PARAM_RAW);
        $mform->addHelpButton('instructions', 'instructions', 'local_examreview');
    }

    /**
     * What of the exam is shown.
     */
    private function add_display(): void {
        $mform = $this->_form;
        $mform->addElement('header', 'displayhdr', get_string('set_display', 'local_examreview'));
        $mform->setExpanded('displayhdr', true);
        $marks = [
            \question_display_options::MARK_AND_MAX => get_string('showmarks_2', 'local_examreview'),
            \question_display_options::MAX_ONLY => get_string('showmarks_1', 'local_examreview'),
            \question_display_options::HIDDEN => get_string('showmarks_0', 'local_examreview'),
        ];
        $mform->addElement('select', 'showmarks', get_string('showmarks', 'local_examreview'), $marks);
        foreach (self::SWITCHES as $name) {
            $mform->addElement('advcheckbox', $name, '', get_string($name, 'local_examreview'));
        }
        $mform->addHelpButton('showhistory', 'showhistory', 'local_examreview');
        foreach (array_merge(['showmarks'], self::SWITCHES) as $name) {
            $mform->hideIf($name, 'mode', 'eq', review::MODE_LEARNING);
        }
    }

    /**
     * Rules of a learning review.
     */
    private function add_practice(): void {
        $mform = $this->_form;
        $mform->addElement('header', 'practicehdr', get_string('set_practice', 'local_examreview'));
        $mform->setExpanded('practicehdr', true);
        $mform->addElement('static', 'learningdisplay', '', get_string('learningdisplay', 'local_examreview'));
        $starts = [get_string('start_close', 'local_examreview'), get_string('start_attempt', 'local_examreview')];
        $mform->addElement('select', 'startwhen', get_string('startwhen', 'local_examreview'), $starts);
        $mform->addElement('select', 'tries', get_string('tries', 'local_examreview'), array_combine(range(1, 10), range(1, 10)));
        $mform->addElement('advcheckbox', 'askquestions', '', get_string('askquestions', 'local_examreview'));
        $mform->addHelpButton('askquestions', 'askquestions', 'local_examreview');
        foreach (['learningdisplay', 'startwhen', 'tries', 'askquestions'] as $name) {
            $mform->hideIf($name, 'mode', 'eq', review::MODE_FORMAL);
        }
    }

    /**
     * How staff decide.
     */
    private function add_decisions(): void {
        $mform = $this->_form;
        $names = ['twoperson', 'holdrelease', 'blind', 'showmarkers'];
        $mform->addElement('header', 'decidehdr', get_string('set_decide', 'local_examreview'));
        $mform->setExpanded('decidehdr', !empty($this->_customdata['decide']));
        $rules = [desk_service::ONE => 'two_one', desk_service::TWO => 'two_two', desk_service::NOT_MARKER => 'two_notmarker'];
        $rules = array_map(fn($name) => get_string($name, 'local_examreview'), $rules);
        $mform->addElement('select', 'twoperson', get_string('twoperson', 'local_examreview'), $rules);
        $mform->addHelpButton('twoperson', 'twoperson', 'local_examreview');
        if (get_config('local_examreview', 'allowlower')) {
            $names[] = 'allowlower';
        }
        foreach (array_slice($names, 1) as $name) {
            $mform->addElement('advcheckbox', $name, '', get_string($name, 'local_examreview'));
            $mform->addHelpButton($name, $name, 'local_examreview');
        }
        foreach ($names as $name) {
            $mform->hideIf($name, 'allowobject', 'notchecked');
            $mform->hideIf($name, 'mode', 'eq', review::MODE_LEARNING);
        }
    }

    /**
     * Rules for a review in a room.
     */
    private function add_supervision(): void {
        $mform = $this->_form;
        $mform->addElement('header', 'roomhdr', get_string('set_room', 'local_examreview'));
        $mform->setExpanded('roomhdr', !empty($this->_customdata['room']));
        $mform->addElement('advcheckbox', 'usecode', '', get_string('usecode', 'local_examreview'));
        $mform->addHelpButton('usecode', 'usecode', 'local_examreview');
        $mform->addElement('advcheckbox', 'usebooking', '', get_string('usebooking', 'local_examreview'));
        $mform->addHelpButton('usebooking', 'usebooking', 'local_examreview');
        $mform->addElement('text', 'maxminutes', get_string('maxminutes', 'local_examreview'), ['size' => 5]);
        $mform->setType('maxminutes', PARAM_INT);
        $mform->addHelpButton('maxminutes', 'maxminutes', 'local_examreview');
        $mform->addElement('textarea', 'networks', get_string('networks', 'local_examreview'), ['rows' => 2, 'cols' => 40]);
        $mform->setType('networks', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('networks', 'networks', 'local_examreview');
        foreach (['usecode', 'usebooking', 'maxminutes', 'networks'] as $name) {
            $mform->hideIf($name, 'mode', 'eq', review::MODE_LEARNING);
        }
    }

    /**
     * What students can do.
     */
    private function add_objections(): void {
        $mform = $this->_form;
        $mform->addElement('header', 'objecthdr', get_string('set_object', 'local_examreview'));
        $mform->setExpanded('objecthdr', true);
        $mform->addElement('advcheckbox', 'allowobject', '', get_string('allowobject', 'local_examreview'));
        $mform->addElement('date_time_selector', 'timeobject', get_string('timeobject', 'local_examreview'), ['optional' => true]);
        $mform->addHelpButton('timeobject', 'timeobject', 'local_examreview');
        $mform->addElement('advcheckbox', 'allowwhole', '', get_string('allowwhole', 'local_examreview'));
        $mform->addHelpButton('allowwhole', 'allowwhole', 'local_examreview');
        $mform->hideIf('timeobject', 'allowobject', 'notchecked');
        $mform->hideIf('allowwhole', 'allowobject', 'notchecked');
        foreach (['allowobject', 'timeobject', 'allowwhole'] as $name) {
            $mform->hideIf($name, 'mode', 'eq', review::MODE_LEARNING);
        }
    }

    #[\Override]
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $errors += self::check_dates($data);
        if ((int) ($data['maxminutes'] ?? 0) < 0 || (int) ($data['maxminutes'] ?? 0) > DAYMINS) {
            $errors['maxminutes'] = get_string('error_number', 'local_examreview', DAYMINS);
        }
        foreach (room::split_networks((string) ($data['networks'] ?? '')) as $network) {
            if (!room::is_network($network)) {
                $errors['networks'] = get_string('error_network', 'local_examreview', s($network));
            }
        }
        if (\core_text::strlen((string) ($data['instructions'] ?? '')) > \local_examreview\local\util::MAX_TEXT) {
            $errors['instructions'] = get_string('error_textlong', 'local_examreview', \local_examreview\local\util::MAX_TEXT);
        }
        return $errors;
    }

    /**
     * Checks the order of the dates.
     *
     * @param array $data timeopen, timeclose, timeobject
     * @return string[] field => text
     */
    public static function check_dates(array $data): array {
        $errors = [];
        if (!empty($data['timeopen']) && !empty($data['timeclose']) && $data['timeclose'] <= $data['timeopen']) {
            $errors['timeclose'] = get_string('error_dateorder', 'local_examreview');
        }
        if (!empty($data['timeobject']) && !empty($data['timeopen']) && $data['timeobject'] <= $data['timeopen']) {
            $errors['timeobject'] = get_string('error_objectorder', 'local_examreview');
        }
        return $errors;
    }
}
