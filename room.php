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
 * Code of the room, times, and who comes.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\form\slot_form;
use local_examreview\local\page;
use local_examreview\local\room;
use local_examreview\local\slot_service;
use local_examreview\local\util;
use local_examreview\output\room_page;
use local_examreview\output\staff_header;

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$edit = optional_param('edit', 0, PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$access = page::open('room', $id, 'tab_room');
if (!$access->can('supervise')) {
    $access->require('manage');
}
$review = $access->get_review();
$url = page::url($access, 'room');
$canmanage = $access->can('manage') && !$review->is_final();

if ($action !== '' && data_submitted() && confirm_sesskey()) {
    if ($action === 'renew') {
        room::renew($access);
        redirect($url, get_string('coderenewed', 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    if ($action === 'delete') {
        slot_service::delete($access, required_param('slot', PARAM_INT));
        redirect($url, get_string('slotdeleted', 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

$slots = slot_service::get_slots($review);
$form = null;
if ($canmanage && $review->is_on('usebooking')) {
    $slot = $slots[$edit] ?? null;
    $address = page::url($access, 'room', $slot ? ['edit' => $edit] : []);
    $form = new slot_form($address, ['cmid' => $id, 'slotid' => $slot ? $edit : 0]);
    $last = $slots ? end($slots) : null;
    $form->set_data($slot ? [
        'slotid' => $edit, 'timestart' => (int) $slot->timestart, 'places' => (int) $slot->places, 'room' => $slot->room,
        'minutes' => intdiv((int) $slot->timeend - (int) $slot->timestart, MINSECS),
    ] : [
        'timestart' => max($last ? (int) $last->timeend : 0, $review->get_int('timeopen'), util::now() + HOURSECS),
        'room' => $last ? $last->room : (string) $review->record->place, 'places' => $last ? (int) $last->places : 20,
    ]);
    if ($form->is_cancelled()) {
        redirect($url);
    }
    if ($data = $form->get_data()) {
        slot_service::save($access, $data);
        redirect($url, get_string('slotsaved', 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

echo $OUTPUT->header();
$head = new staff_header($access, 'room');
echo $OUTPUT->render_from_template('local_examreview/staff_header', $head->export_for_template($OUTPUT));
$content = new room_page($access, $slots, $form ? $form->render() : '', (bool) ($slot ?? null));
echo $OUTPUT->render_from_template('local_examreview/room', $content->export_for_template($OUTPUT));
echo $OUTPUT->footer();
