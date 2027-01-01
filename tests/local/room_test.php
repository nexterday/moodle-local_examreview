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
 * Tests of a review in a room.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Tests of the code, networks, the time limit and bookings.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_examreview\local\room
 * @covers     \local_examreview\local\slot_service
 * @covers     \local_examreview\local\access
 */
#[\PHPUnit\Framework\Attributes\CoversClass(room::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(slot_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(access::class)]
final class room_test extends \advanced_testcase {
    /** @var \stdClass the exam */
    private \stdClass $exam;

    /** @var \local_examreview_generator test data generator of the plugin */
    private \local_examreview_generator $generator;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_examreview');
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_examreview');
        $this->exam = $this->generator->create_exam();
    }

    /**
     * Rights and review as a new request would load them.
     *
     * @return access
     */
    private function access(): access {
        return access::from_cm((int) $this->exam->cm->id);
    }

    /**
     * A student who has written the exam.
     *
     * @return \stdClass
     */
    private function student(): \stdClass {
        $student = $this->getDataGenerator()->create_and_enrol($this->exam->course);
        $this->generator->create_attempt($this->exam, (int) $student->id);
        return $student;
    }

    /**
     * What the present person gets to see.
     *
     * @return string code of the status
     */
    private function code(): string {
        global $USER;
        return $this->access()->get_status((int) $USER->id)->code;
    }

    /**
     * The code opens the exam in one browser session, until there is a new one.
     */
    public function test_room_code(): void {
        global $SESSION;
        $student = $this->student();
        $this->generator->create_review(['quizid' => $this->exam->quiz->id, 'usecode' => 1]);
        $code = room::renew($this->access())->record->roomcode;
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{6}$/', $code);

        $this->setUser($student);
        $this->assertSame('code', $this->code());
        try {
            room::enter($this->access(), 'WRONG1');
            $this->fail('A wrong code must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_code', $e->errorcode);
        }
        $this->assertSame('code', $this->code());
        room::enter($this->access(), ' ' . strtolower(substr($code, 0, 3)) . ' ' . substr($code, 3));
        $this->assertSame('ok', $this->code());

        $session = $SESSION->local_examreview_codes;
        $SESSION->local_examreview_codes = [];
        $this->assertSame('code', $this->code(), 'Another browser has to enter the code again.');
        $SESSION->local_examreview_codes = $session;
        $this->assertSame('ok', $this->code());

        $this->setAdminUser();
        room::renew($this->access());
        $this->setUser($student);
        $SESSION->local_examreview_codes = $session;
        $this->assertSame('code', $this->code());
    }

    /**
     * Guessing ends after ten wrong codes, also with the right one.
     */
    public function test_guessing(): void {
        $student = $this->student();
        $this->generator->create_review(['quizid' => $this->exam->quiz->id, 'usecode' => 1]);
        $code = room::renew($this->access())->record->roomcode;
        $this->setUser($student);
        $errors = [];
        for ($i = 0; $i < 11; $i++) {
            try {
                room::enter($this->access(), $i < 10 ? 'AAAAA' : $code);
            } catch (\moodle_exception $e) {
                $errors[] = $e->errorcode;
            }
        }
        $this->assertSame(array_merge(array_fill(0, 10, 'error_code'), ['error_codetries']), $errors);
    }

    /**
     * Only an address of the list gets through, and the record of the visit holds the entry, not the address.
     */
    public function test_networks(): void {
        global $DB;
        $student = $this->student();
        $this->generator->create_review(['quizid' => $this->exam->quiz->id, 'networks' => "10.1.0.0/16\n2001:db8::/32"]);
        $this->setUser($student);
        $_SERVER['REMOTE_ADDR'] = '10.2.3.4';
        $this->assertSame('network', $this->code());
        $_SERVER['REMOTE_ADDR'] = '10.1.3.4';
        $this->assertSame('ok', $this->code());
        $access = $this->access();
        visit::note($access, (int) current($access->get_attempts((int) $student->id))->id, (int) $student->id);
        $this->assertSame('10.1.0.0/16', $DB->get_field('local_examreview_visit', 'network', ['userid' => $student->id]));
        $examples = ['10.1.2.3' => true, '10.1.2.3-20' => true, '2001:db8::1' => true, '10.1' => false, 'room' => false];
        foreach ($examples as $text => $good) {
            $this->assertSame($good, room::is_network((string) $text), (string) $text);
        }
    }

    /**
     * The minutes run from the first look, and own dates can give more of them.
     */
    public function test_time_limit(): void {
        $clock = $this->mock_clock_with_frozen();
        $student = $this->student();
        $this->generator->create_review(['quizid' => $this->exam->quiz->id, 'maxminutes' => 30]);
        $this->setUser($student);
        $clock->bump(3000);
        $this->assertSame('ok', $this->code());
        $access = $this->access();
        visit::note($access, (int) current($access->get_attempts((int) $student->id))->id, (int) $student->id);
        $this->assertSame(util::now() + 1800, $this->access()->get_end((int) $student->id));
        $clock->bump(1801);
        $this->assertSame('timeup', $this->code());

        $this->setAdminUser();
        window_service::save($this->access(), (object) [
            'userid' => $student->id, 'timeopen' => util::now() - 9999, 'timeclose' => util::now() + 9999, 'maxminutes' => 45,
        ]);
        $this->setUser($student);
        $this->assertSame('ok', $this->code());
    }

    /**
     * A review with booking and two times of an hour with one place each.
     *
     * @return int[] numbers of the times
     */
    private function create_slots(): array {
        $this->generator->create_review(['quizid' => $this->exam->quiz->id, 'usebooking' => 1]);
        slot_service::save($this->access(), (object) [
            'slotid' => 0, 'timestart' => util::now() + HOURSECS, 'minutes' => 60, 'places' => 1, 'room' => 'F 30 & G',
            'count' => 2,
        ]);
        return array_map('intval', array_keys(slot_service::get_slots($this->access()->get_review())));
    }

    /**
     * From booking to the booked hour, and after it.
     */
    public function test_booking(): void {
        $clock = $this->mock_clock_with_frozen();
        $student = $this->student();
        $second = $this->student();
        [$early, $late] = $this->create_slots();
        $this->setUser($student);
        $this->assertSame('notbooked', $this->code());
        slot_service::book($this->access(), $early);
        $this->assertSame('slotearly', $this->code());

        $this->setUser($second);
        try {
            slot_service::book($this->access(), $early);
            $this->fail('The only place is taken.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_slotfull', $e->errorcode);
        }
        $this->setUser($student);
        slot_service::book($this->access(), $late);
        $this->setUser($second);
        slot_service::book($this->access(), $early);

        $clock->bump(HOURSECS + 60);
        $this->assertSame('ok', $this->code());
        $access = $this->access();
        $this->assertSame(util::now() + HOURSECS - 60, $access->get_end((int) $second->id));
        visit::note($access, (int) current($access->get_attempts((int) $second->id))->id, (int) $second->id);
        $this->assertFalse(slot_service::can_book($this->access(), (int) $second->id), 'The time was used.');
        $clock->bump(HOURSECS);
        $this->assertSame('slotlate', $this->code());
        $clock->bump(HOURSECS);
        $this->setUser($student);
        $this->assertSame('slotlate', $this->code());
        $this->assertTrue(slot_service::can_book($this->access(), (int) $student->id), 'The time was missed.');
    }

    /**
     * Who has booked learns of a new room and of a time that is cancelled.
     */
    public function test_slot_changes(): void {
        $student = $this->student();
        [$early] = $this->create_slots();
        $this->setUser($student);
        slot_service::book($this->access(), $early);
        $this->setAdminUser();
        $sink = $this->redirectMessages();
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $this->assertStringContainsString('F 30 & G', $sink->get_messages()[0]->fullmessage);
        $sink->clear();
        $slot = slot_service::get_slots($this->access()->get_review())[$early];
        $data = (object) [
            'slotid' => $early, 'timestart' => $slot->timestart, 'minutes' => 60, 'places' => 5, 'room' => $slot->room,
        ];
        slot_service::save($this->access(), $data);
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $this->assertCount(0, $sink->get_messages(), 'More places concern nobody.');
        $data->room = 'H 1';
        slot_service::save($this->access(), $data);
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $this->assertStringContainsString('Place: H 1', $sink->get_messages()[0]->fullmessage);
        $sink->clear();
        slot_service::delete($this->access(), $early);
        $this->runAdhocTasks(\local_examreview\task\notify::class);
        $this->assertStringContainsString('choose a time first', $sink->get_messages()[0]->fullmessage);
        $this->setUser($student);
        $this->assertSame('notbooked', $this->code());
    }

    /**
     * A time of another review can be neither booked nor deleted, and own dates need no booking.
     */
    public function test_foreign_slot(): void {
        $student = $this->student();
        [$slot] = $this->create_slots();
        window_service::save($this->access(), (object) [
            'userid' => $student->id, 'timeopen' => util::now() - 9, 'timeclose' => util::now() + 99,
        ]);
        $this->exam = $this->generator->create_exam([], [], $this->exam->course);
        $this->generator->create_attempt($this->exam, (int) $student->id);
        $this->generator->create_review(['quizid' => $this->exam->quiz->id, 'usebooking' => 1]);
        $errors = [];
        try {
            slot_service::delete($this->access(), $slot);
        } catch (\moodle_exception $e) {
            $errors[] = $e->errorcode;
        }
        $this->setUser($student);
        try {
            slot_service::book($this->access(), $slot);
        } catch (\moodle_exception $e) {
            $errors[] = $e->errorcode;
        }
        $this->assertSame(['error_slot', 'error_slot'], $errors);
    }

    /**
     * A supervisor of one group sees only the people of this group.
     */
    public function test_people_of_own_group(): void {
        global $DB;
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->exam->cm->id]);
        rebuild_course_cache($this->exam->course->id, true);
        $mine = $this->student();
        $other = $this->student();
        $slots = $this->create_slots();
        foreach ([$mine, $other] as $number => $student) {
            $this->setUser($student);
            slot_service::book($this->access(), $slots[$number]);
        }
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->exam->course->id]);
        $tutor = $this->getDataGenerator()->create_and_enrol($this->exam->course, 'teacher');
        groups_add_member($group, $mine);
        $this->setUser($tutor);
        $this->assertSame([], slot_service::get_people($this->access()));
        $url = \local_examreview\output\staff_header::get_first_url($this->access());
        $this->assertStringContainsString('/room.php', $url->out(false), 'The menu leads to the page of the supervisor.');
        groups_add_member($group, $tutor);
        $this->assertSame([(int) $mine->id], array_map('intval', array_keys(slot_service::get_people($this->access()))));
    }
}
