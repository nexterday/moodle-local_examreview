# Test plan

Written so that somebody who does not know the plugin can repeat the tests. Case numbers never change; new cases get the next free number of their group. Tick your own copy, the boxes here stay empty.

| | |
|:--|:--|
| Tester | |
| Date | |
| Plugin version | |
| Moodle, PHP, database | |
| Browser and device | |

## Automatic tests

From the Moodle root:

```bash
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --testsuite local_examreview_testsuite
```

A single test: `vendor/bin/phpunit --filter test_mark_survives_regrade local/examreview/tests/proof_test.php`. From Moodle 5.1 on the plugin lies under `public/`. A pass is a line `OK` without skipped or risky tests.

## Cases

### Base

- [ ] **TP-01 Old page.** Open the settings of a review in two tabs, save in the first, then in the second. Expected: the second is refused and says that somebody has changed the review. Automatic: `base_test`.
- [ ] **TP-02 Changed record.** Change a row of `local_examreview_log` in the database. Expected: the check of the record names the first row that does not fit. Automatic: `base_test`.
- [ ] **TP-03 Regrade after a decision.** Change a mark through a decision, then run "Regrade all" in the quiz. Expected: the decided mark and the comment stay. Automatic: `proof_test`.

### Publish and look

- [ ] **TP-04 First review.** As a teacher, open "Exam review" in the menu of a finished quiz, choose "Open book of results", save. Expected: dates are suggested, the preview follows each switch, and the list "Ready to publish?" names what is missing with a link or button next to it. Automatic: `setup.feature`.
- [ ] **TP-05 Open door.** Let the quiz show the attempt after it is closed, then try to publish. Expected: not possible until "Close it" was pressed; the review options of the quiz then no longer show the attempt. Automatic: `publish_test`, `setup.feature`.
- [ ] **TP-06 Door opened later.** Publish, switch the review options of the quiz on again, run the task "Daily check of exam reviews" twice. Expected: a red line on the page of the review, and one message to the person who has published. Automatic: `publish_test`.
- [ ] **TP-07 Look at the exam.** As a student, open the quiz, press "Look at my exam", go through all questions, switch "Lost marks only" on and off. Expected: chips with marks, time left, own name as a pale pattern behind the question. Automatic: `look.feature`.
- [ ] **TP-08 Hidden parts.** Switch off the comment of the marker and the general feedback, and look at the source of the page as a student. Expected: neither text is in it, and the address of a picture in the comment is refused. Automatic: `see_test`.
- [ ] **TP-09 Hidden grade.** Hide the grade item of the quiz in the gradebook. Expected: the student sees questions and answers, but no marks, no comment, no right answer and no total. Automatic: `see_test`.
- [ ] **TP-10 Foreign address.** As student A, put the attempt number of student B, of another quiz, and of a running attempt into the address. Expected: refused each time with the same text. Automatic: `see_test`.
- [ ] **TP-11 Time runs out.** Open the exam shortly before the end and wait. Expected: the question leaves the screen, and a new request is refused. Automatic: `look.feature`.
- [ ] **TP-12 Own dates.** Give a person, and a group this person belongs to, different dates. Expected: the dates of the person count; somebody in two groups has the earlier start and the later end. Automatic: `see_test`.
- [ ] **TP-13 Separate groups.** As a tutor with one group in a quiz with separate groups, open "Own dates"; repeat as a tutor without a group. Expected: only people of the own group; without a group nobody. Automatic: `see_test`.
- [ ] **TP-14 Messages.** Publish twice with a double click, change the end, take the review back. Expected: one message per step, the change names the old and the new date. Automatic: `publish_test`.
- [ ] **TP-15 Reminder.** Let the review end within a day; one student has looked already, one has own dates. Expected: only those who have not looked are reminded, once, before their own end. Automatic: `publish_test`.
- [ ] **TP-16 Phone.** Look at a matching question and an essay at 390 pixels, in light and dark mode. Expected: nothing wider than the screen, the present question is in sight in the row of chips.
- [ ] **TP-17 Names with special characters.** Course "A & B", quiz "x < y", person `<b>Ann</b>`. Expected: shown as written on the page, in the message and in the pattern.

### Review in a room

- [ ] **TP-18 Code of the room.** Switch the code on, open the exam as a student, type a wrong code, then the right one in small letters with a space. Open the same page in a second browser. Expected: the wrong one is refused, the right one opens the exam, the second browser asks again. Automatic: `room_test`, `room.feature`.
- [ ] **TP-19 New code.** Press "Make a new code" while a student looks at the exam. Expected: the next click of the student asks for the new code, and the address of a picture from before shows nothing. Automatic: `room_test`.
- [ ] **TP-20 Guessing.** Type ten wrong codes, then the right one. Expected: refused for a quarter of an hour. Automatic: `room_test`.
- [ ] **TP-21 Network.** Allow only a range you are not in. Expected: the page says that this computer is not in the room; the review data holds the range and never the address of a person. Automatic: `room_test`.
- [ ] **TP-22 Time limit.** Allow 30 minutes, look at the exam, wait or move the first look back in the database. Expected: the clock counts from the first look, then the exam is gone; own dates with more minutes open it again. Automatic: `room_test`.
- [ ] **TP-23 Last place.** Two students book the last place at the same moment. Expected: one gets it, the other one reads that the time is full. Automatic: `room_test` (one after the other).
- [ ] **TP-24 Missed time.** Book a time, do not come. Expected: another time can be booked; somebody who has looked at the exam cannot book again. Automatic: `room_test`.
- [ ] **TP-25 Changed time.** Change the room of a booked time, then delete it. Expected: one message each; more places alone send none. Automatic: `room_test`.
- [ ] **TP-26 Supervisor.** Open "Room" as a teacher without the right to edit, with one group in separate groups. Expected: code and own group only, no buttons to change times. Automatic: `room_test`.

### Objections

- [ ] **TP-27 Write and send.** As a student, open a question, choose a reason, write "p<0.05 & <b>bold</b>", wait for "Saved", reload, send. Expected: the text is still there after the reload, a receipt number appears, the text is shown letter by letter, one message arrives without the text. Automatic: `case_test`, `object.feature`.
- [ ] **TP-28 Take back.** Take the objection back, change it, send it again. Expected: the same receipt number. Once a teacher has opened the case, the button is gone. Automatic: `case_test`, `object.feature`.
- [ ] **TP-29 Two tabs.** Write in two tabs of the same question. Expected: the second tab says that the text was changed elsewhere and keeps its own text in the field. Automatic: `case_test`.
- [ ] **TP-30 Server away.** While typing, let the server refuse, answer with 503, and accept without answering. Expected: a note after at most ten seconds, the text stays, "Send" can be pressed again, and the text is saved by itself when the server is back.
- [ ] **TP-31 Login ended.** Delete the session cookie and go on typing. Expected: no jump to the login page, a note, and a button that copies the text.
- [ ] **TP-32 Double click.** Press "Send" twice quickly. Expected: one objection, one message, one row in the record. Automatic: `case_test`.
- [ ] **TP-33 Deadline.** Let the time to look end while somebody writes, with a later deadline for objections. Expected: the exam leaves the screen, the form stays and can be sent. After the deadline the objection is refused with its date. Automatic: `case_test` for the dates.
- [ ] **TP-34 Numbers of others.** Change attempt and question in the address of `cases.php` and in the web service. Expected: "There is no finished attempt with this number in your exam." Automatic: `case_test`.
- [ ] **TP-35 Whole exam and limit.** Allow objections to the whole exam, set the site limit to two questions. Expected: the third objection is refused and its text stays in the form. Automatic: `case_test`.
