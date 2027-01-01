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
