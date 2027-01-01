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
 * A student chooses a time in the room.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examreview\local\page;
use local_examreview\local\slot_service;
use local_examreview\local\util;

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'quiz');
require_login($course, false, $cm);

$access = page::open('book', $id, 'book');
require_capability('local/examreview:review', $access->context(), null, false);
$review = $access->get_review();
$userid = (int) $USER->id;
$url = page::url($access, 'view');
$canbook = slot_service::can_book($access, $userid);

if ($action !== '' && data_submitted() && confirm_sesskey()) {
    if ($action === 'cancel') {
        slot_service::cancel($access);
        redirect(page::url($access, 'book'), get_string('bookingcancelled', 'local_examreview'));
    }
    slot_service::book($access, required_param('slot', PARAM_INT));
    redirect($url, get_string('booked', 'local_examreview'), null, \core\output\notification::NOTIFY_SUCCESS);
}
if (!$canbook) {
    // The page of the exam says what is possible at the moment.
    redirect($url);
}

$own = slot_service::get_own($review, $userid);
$rows = [];
foreach (slot_service::get_slots($review) as $slot) {
    if ((int) $slot->timeend <= util::now()) {
        continue;
    }
    $free = max(0, (int) $slot->places - (int) $slot->booked);
    $mine = $own && (int) $own->id === (int) $slot->id;
    $rows[] = [
        'slot' => (int) $slot->id, 'dates' => util::span((int) $slot->timestart, (int) $slot->timeend),
        'room' => (string) $slot->room, 'mine' => $mine, 'canbook' => !$mine && $free > 0, 'full' => !$mine && !$free,
        'free' => get_string('slot_free', 'local_examreview', $free), 'cmid' => $id, 'sesskey' => sesskey(),
    ];
}
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_examreview/book', [
    'rows' => $rows, 'empty' => !$rows, 'backurl' => $url->out(false),
]);
echo $OUTPUT->footer();
