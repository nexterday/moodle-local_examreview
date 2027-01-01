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

Browser tests need a site prepared for Behat:

```bash
php admin/tool/behat/cli/init.php
vendor/bin/behat --config <behat data folder>/behatrun/behat/behat.yml --tags=@local_examreview
```

## Smoke test

About 15 minutes, with one teacher and two students who have handed in an exam.

- [ ] Site administration: the plugin is switched on, no message about missing texts or settings.
- [ ] Teacher: "Exam review" is in the menu of the quiz. Choose "Open book of results", save.
- [ ] "Ready to publish?" names the open review options of the quiz. Press "Close it".
- [ ] Publish. Both students get a message after the next cron run.
- [ ] Student 1: "Look at my exam" shows questions, marks and the time left.
- [ ] Student 1: write an objection, wait for "Saved", reload. The text is still there.
- [ ] Send the objection. A receipt number appears.
- [ ] Student 2: sees nothing of student 1.
- [ ] Teacher: "Objections" shows one. Uphold it with a higher mark and a reason.
- [ ] The mark in the quiz and the grade in the gradebook have risen.
- [ ] Student 1: "My objections" shows decision, reason and new mark.
- [ ] Teacher: "Correct a question", show the effect, correct, take it back. The marks are the old ones again.
- [ ] Manager: download the record as PDF and CSV. Each step above is in it.
- [ ] The same exam page on a phone: nothing is wider than the screen.

## Test data

| What | Content | How |
|:--|:--|:--|
| Small exam | "Physics 101, final exam": true/false and short answer, 1 mark each | `create_exam()` in `tests/generator/lib.php`, used by all unit tests |
| Attempts | One right and one wrong answer | `create_attempt()` |
| Review | Preset "Open book of results", open now | `create_review()`, in Behat "the following "local_examreview > reviews" exist" |
| Large exam | 120 questions, 500 students, several groups | `php local/examreview/tests/trial/seed_exam.php --help` |
| Roles | Student, non-editing teacher, teacher, manager, manager of one category | Accounts of your own test site |

The scripts in `tests/trial` refuse nothing on a production site. Use them on a test site only.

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

### Deciding about objections

- [ ] **TP-36 Uphold.** Open "Objections", press "Work on the next one", choose "Uphold", read mark, total and grade, give a reason, press "Save and next". Expected: the next objection to the same question opens; the mark, the quiz grade and the gradebook show the new value; the student gets one message without mark or reason in it. Automatic: `desk_test`, `desk.feature`.
- [ ] **TP-37 Reject.** Reject an objection. Expected: no field for a mark, no new step in the history of the answer, the student reads the reason. Automatic: `desk_test`, `desk.feature`.
- [ ] **TP-38 Impossible marks.** Enter 9 of 4, a letter, "2,5", and nothing. Expected: 2,5 is accepted, the others are refused and the typed reason stays. Automatic: `desk_test` for the limits.
- [ ] **TP-39 Comment with a picture.** Mark an essay by hand with a picture in the comment, then uphold an objection to it. Expected: comment and picture are still there. Automatic: `desk_test`.
- [ ] **TP-40 Two people at one objection.** Open the same objection as two teachers. Expected: the second one reads who works on it and cannot save. Ten minutes after the first one has left, it is free. Automatic: `desk_test`.
- [ ] **TP-41 Two persons decide.** Switch on "One recommends, somebody else decides". Recommend as one teacher, try to decide as the same one, decide as another. Expected: only the other one can decide. Repeat with "Not the person who marked the answer". Automatic: `desk_test`.
- [ ] **TP-42 Lower mark.** Without the site setting, try to enter a lower mark. Expected: refused. With both settings on: a second person has to confirm, and the student gets a message before. A mark below the announced one starts again. Automatic: `desk_test`.
- [ ] **TP-43 Release together.** Hold decisions back, decide three, change the mark of one of them in the quiz, press "Release", run cron. Expected: two are released, the third is back at the desk. Before the release the student sees "in work". Automatic: `desk_test`.
- [ ] **TP-44 Locked and hidden grades.** Lock the quiz grade in the gradebook and uphold an objection. Expected: refused, nothing saved. Hide the grade of a decided objection. Expected: the student reads that there is a decision, but not which. Automatic: `desk_test`.
- [ ] **TP-45 Decide again.** Reject, open again, uphold. Expected: both decisions stay in the history; in between, the student reads that somebody is looking at it again. Automatic: `desk_test`.
- [ ] **TP-46 Separate groups.** As a tutor with one group, open "Objections", change the number of the case in the address, read the daily message. Expected: only the own group in lists, counts and messages. A tutor without a group sees none. Automatic: `desk_test`.
- [ ] **TP-47 Without names.** Hide names from staff. Expected: receipt numbers in the list, on the page of the objection and in its history, until the decision is released. Automatic: `desk_test`.
- [ ] **TP-48 Complete.** After the deadline, settle the last objection and press "Complete". Expected: possible only when nothing is open or held back; afterwards nothing can be changed. Automatic: `desk_test`.

### Correcting a question for everybody

- [ ] **TP-49 Full marks for all.** Open "Correct a question", choose a question, keep "Full marks for everybody", give a reason, press "Show the effect", compare the numbers with the gradebook export, press "Correct now", run cron. Expected: everybody has full marks for it, also without an answer; everybody whose mark rose gets one message; open objections to it are answered. Automatic: `correction_test`, `correct.feature`.
- [ ] **TP-50 Some answers.** Give full marks for one wrong answer. Expected: only attempts with exactly this answer change. Automatic: `correction_test`.
- [ ] **TP-51 More marks.** Add 0.5 twice. Expected: nobody is above the maximum, the second time nothing would change. Automatic: `correction_test`.
- [ ] **TP-52 Changed in between.** Look at the effect, change a mark in the quiz in a second tab, press "Correct now". Expected: nothing starts, the new numbers appear. Change a mark after the start and before cron: this one stays and is listed with its reason. Automatic: `correction_test`.
- [ ] **TP-53 Take back.** Take a correction back after one mark was changed by hand. Expected: all others are as before, this one stays and is listed; objections that were answered by the correction are open again. Automatic: `correction_test`, `correct.feature`.
- [ ] **TP-54 Who can correct.** Open the page as a tutor, and as a teacher of one group with separate groups. Expected: no permission. Take the right away between start and cron. Expected: nothing changes. Automatic: `correction_test`.

### Learning review

- [ ] **TP-55 Set up.** Choose "Learning review of a practice test", save, publish. Expected: the parts of a formal review disappear; without an end of the quiz and with "When the quiz has closed" the check says what is missing. Automatic: `practice.feature`.
- [ ] **TP-56 When it opens.** As a student, open the page before the quiz has closed, after it, with the grade hidden in the gradebook, and with marks and correctness switched off in the quiz. Expected: open only in the second case; each refusal says why. Automatic: `practice_test`.
- [ ] **TP-57 Try before the solution.** Open a wrong question and search the page source for the right answer. Expected: it is not there, also not after a wrong try. After a right try or "Show me" it appears, if the quiz shows right answers. Automatic: `practice_test`.
- [ ] **TP-58 Nothing changes in the quiz.** Compare attempt, mark and grade before and after several tries. Automatic: `practice_test`.
- [ ] **TP-59 Variants and files.** Use a calculated question and one with a picture in the text. Expected: the second try has the same numbers, and the picture is visible. The address of the picture opens for nobody else.
- [ ] **TP-60 Twice.** Press "Try again" and "Check" twice, and answer in an old tab. Expected: one try is counted. Automatic: `practice_test`.
- [ ] **TP-61 Notes stay private.** Choose a reason and write a note. Expected: the teacher sees the number of each reason once enough students have taken part, and never the note. Automatic: `practice_test`, `practice.feature`.
- [ ] **TP-62 Ask.** Two students ask about the same question, the teacher answers once. Expected: both get a message without the answer in it, and see the answer on the page; the teacher sees no names. With separate groups a tutor sees and answers only the own group. Automatic: `practice_test`, `practice.feature`.
- [ ] **TP-63 Open points.** Solve one question and put another aside. Expected: both leave "My open points"; the second can be taken back.
- [ ] **TP-64 Class.** Compare "Without full marks" with the statistics of the quiz. Expected: the same numbers; questions most students missed are marked as worth repeating.

### Record, exam office and life of the data

- [ ] **TP-65 Record.** As a manager, open "Record", download PDF and CSV, once for the exam and once for one student. Expected: times with the time zone, names, objections, decisions, marks before and after. The checksum is the same in both files and in a second download. No internal note is in it. Automatic: `record_test`, `record.feature`.
- [ ] **TP-66 Changed by hand.** Change the time of one row of `local_examreview_log` in the database. Expected: the page and both files say at which entry the chain is broken. Automatic: `record_test`.
- [ ] **TP-67 Blind review.** Open the record of a review without names while an objection is open. Expected: "Student 1" and so on, no choice of a student; names after everything is released. A teacher has no permission. Automatic: `record_test`.
- [ ] **TP-68 CSV in a spreadsheet.** Send an objection that begins with `=1+1` and open the CSV in LibreOffice and Excel. Expected: the text appears, nothing is calculated, umlauts are right.
- [ ] **TP-69 Exam office.** Give somebody the manager role in one category only. Expected: the overview lists the reviews of this category and those below it, with open objections and the age of the oldest; the address of another category is refused. Automatic: `record_test`, `record.feature`.
- [ ] **TP-70 Deleted attempt, quiz, course.** Delete one attempt with an objection, then the quiz, then another course. Expected: the objection disappears and the record keeps a line about it; with the quiz or the course everything disappears. Automatic: `record_test`.
- [ ] **TP-71 Course reset.** Reset a course with "Delete all quiz attempts" and a new start date. Expected: the review is a draft with its settings and moved dates, without any data of a person. Automatic: `record_test`.
- [ ] **TP-72 Keeping time.** Set the time for formal reviews to 1 month for a review that ended two months ago, and run the daily task. Expected: a message to the teachers with the date, deletion two weeks later and not before. With a longer time in between nothing is deleted. Automatic: `record_test`.
- [ ] **TP-73 Backup with people.** Back up a course with an open and a decided objection and restore it on another site. Expected: objections, decisions, own dates and record are there, the room code is a new one, no message is sent. Automatic: `restore_test`.
- [ ] **TP-74 Copy.** Duplicate the quiz, and import it into another course. Expected: a draft with the same settings and no data of a person. Automatic: `restore_test`.
- [ ] **TP-75 Edited backup.** Change states, kinds and person numbers in `module.xml` before the restore. Expected: unknown values become defaults, rows that do not fit are left out, no error. Automatic: `restore_test`.
- [ ] **TP-76 Privacy.** Export and delete a student and a teacher under "Data requests". Expected: no export has the name of another person or a decision before its release; after the deletion of the teacher the decision stays without the name. Automatic: `provider_test`.
- [ ] **TP-77 Regrade afterwards.** Decide an objection with a new mark, then regrade the quiz. Expected: the decided mark stays. Automatic: `record_test`.

### Found in the last review of the code

- [ ] **TP-84 Changed after sending.** Send an objection, take it back, change the text without sending. As a manager, download the record. Expected: the new text is not in it. Automatic: `record_test`.
- [ ] **TP-85 Two markers.** Two teachers mark the same answer by hand, one after the other, and "anybody except the one who marked the answer" is switched on. Expected: both can only recommend, a third person decides. Automatic: `desk_test`.
- [ ] **TP-86 Own dates still running.** The general dates are over, one student has a later end or a booked time. Expected: "Complete" is not offered until this time is over. Automatic: `desk_test`.
- [ ] **TP-87 Reason of one person.** In a learning review, many take part, but only one person gives a reason for one question. Expected: this question shows no reasons. Automatic: `practice_test`.
- [ ] **TP-88 Sending in a loop.** Send and take back the same objection more than 60 times in ten minutes. Expected: refused with a request to wait. Automatic: `case_test`.

### Full size

The data comes from `tests/trial/seed_exam.php`, the comparison of the grades from `tests/trial/correct_exam.php`. Both explain their options with `--help` and are for test sites only.

- [ ] **TP-78 Rush.** 500 students log in, open the exam, look at three questions, write an objection and send it, all within two minutes. Expected: 500 receipts with 500 different numbers, no refused request, an unbroken record.
- [ ] **TP-79 Long exam.** Compare question 1 and question 120, and the list of objections with 400 and with 1,400 entries. Expected: the same number of database reads each time, and a page at most 1.5 times as slow as the review page of the quiz.
- [ ] **TP-80 Killed correction.** Correct a question for 500 attempts and kill the task twice; take it back and kill it again; let two cron processes work at once. Expected: afterwards the attempt, the quiz grade and the gradebook of every student match the calculation outside of Moodle.
- [ ] **TP-81 Typed before the page was ready.** On a slow connection, paste a text into the objection before the scripts have loaded. Expected: it is saved without another key.
- [ ] **TP-82 Emoji in an objection.** Send an objection with an emoji, Arabic and Chinese letters, then download the record. Expected: the PDF opens, letters its font does not have appear as their code, the CSV has all of them. Automatic: `record_test`.
- [ ] **TP-83 Server away while writing.** Refuse, delay and answer with error 503 the requests of the page, then let them pass. Expected: the text stays, the page says that there is no connection, and says "Saved" once it is back. After a logout the text can be copied.

#### Figures

Moodle 5.3, PHP 8.4, PostgreSQL 17, in containers on a laptop with Apple chip; the last test version before 1.0.0, January 2027.

| What | Result |
|:--|:--|
| 500 students, log in to sent objection | within 2 minutes, 500 receipts, no refused request |
| One question of an exam with 120 questions | 0.12 s, the review page of the quiz 0.20 s |
| Correction for 500 attempts, killed twice, taken back | all grades equal to the separate calculation |

## Tracing a bug

| Where | What it tells |
|:--|:--|
| Tab "Record" of the review | Who did what and when. Look here first |
| Site administration > Server > Tasks > Ad hoc tasks | A correction or message that did not go out: `correct`, `notify`, `release` of `local_examreview` |
| Debugging level "Developer" | Missing texts and faults of PHP on the page |
| Console and network of the browser | `local_examreview_save_draft` is the request behind "Saved" |
| Table `local_examreview_case` | State of an objection: draft, submitted, in work, recommended, decided, released, withdrawn |

Common causes:

- **A student sees "not yet" or "no longer".** Own dates, the dates of a group, a booked time or the code. The page names which one.
- **No marks are shown.** The grade is hidden in the gradebook, or decisions wait for "Release".
- **No message.** Cron does not run, or the person has switched this message off.
- **"Complete" is missing.** Somebody has later dates, an objection is open, a correction runs, or you see only some groups.

A report needs: versions of Moodle, PHP and the plugin, the role, the steps, the text of the message, and the time of the event. Leave out names and answers of students.
