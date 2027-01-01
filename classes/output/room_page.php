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
 * The page for the supervisor.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\page;
use local_examreview\local\slot_service;
use local_examreview\local\util;

/**
 * Code of the room, the times with those who have booked them, and who has looked at an exam.
 */
final class room_page implements \core\output\renderable, \core\output\templatable {
    /**
     * Creates the content.
     *
     * @param access $access the quiz and its review
     * @param \stdClass[] $slots times from slot_service::get_slots()
     * @param string $form form for a time as HTML, empty for somebody who cannot change them
     * @param bool $editing whether the form changes an existing time
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var \stdClass[] times */
        private readonly array $slots,
        /** @var string form for a time as HTML */
        private readonly string $form,
        /** @var bool whether the form changes an existing time */
        private readonly bool $editing
    ) {
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $review = $this->access->get_review();
        $people = slot_service::get_people($this->access);
        $byslot = [];
        foreach ($people as $person) {
            $byslot[(int) $person->slotid][] = $this->export_person($person);
        }
        $booking = $review->is_on('usebooking');
        return [
            'cmid' => $this->access->cm->id,
            'sesskey' => sesskey(),
            'usecode' => $review->is_on('usecode'),
            'code' => implode(' ', str_split((string) $review->record->roomcode, 3)),
            'codetime' => util::date($review->get_int('codetime')),
            'usebooking' => $booking,
            'slots' => $booking ? array_map(fn($slot) => $this->export_slot($slot, $byslot), array_values($this->slots)) : [],
            'noslots' => $booking && !$this->slots,
            'others' => empty($byslot[0]) ? null : ['people' => $byslot[0]],
            'nobody' => !$booking && !$people,
            'form' => $this->form,
            'editing' => $this->editing,
        ];
    }

    /**
     * One time with its people.
     *
     * @param \stdClass $slot the time
     * @param array[] $byslot people by time
     * @return array
     */
    private function export_slot(\stdClass $slot, array $byslot): array {
        $now = util::now();
        $people = $byslot[(int) $slot->id] ?? [];
        return [
            'slot' => (int) $slot->id,
            'dates' => util::span((int) $slot->timestart, (int) $slot->timeend),
            'room' => (string) $slot->room,
            'taken' => get_string('slot_taken', 'local_examreview', (object) [
                'booked' => (int) $slot->booked, 'places' => (int) $slot->places,
            ]),
            'list' => $people ? ['people' => $people] : null,
            'now' => $now >= (int) $slot->timestart && $now < (int) $slot->timeend,
            'past' => $now >= (int) $slot->timeend,
            'canchange' => $this->form !== '',
            'editurl' => page::url($this->access, 'room', ['edit' => $slot->id])->out(false) . '#examreview-slotform',
            'cmid' => $this->access->cm->id,
            'sesskey' => sesskey(),
        ];
    }

    /**
     * One person.
     *
     * @param \stdClass $person row from slot_service::get_people()
     * @return array
     */
    private function export_person(\stdClass $person): array {
        $seen = $person->timefirst !== null;
        return [
            'name' => $person->name,
            'identity' => $person->identity,
            'seen' => $seen,
            'state' => $seen ? get_string('person_seen', 'local_examreview', util::date((int) $person->timefirst))
                : get_string('person_waiting', 'local_examreview'),
        ];
    }
}
