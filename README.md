# Exam review

Students look at their marked Moodle quiz between two dates, object to single questions, and get a decision with a reason.

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/overview-dark.svg"><img src="docs/images/overview-light.svg" width="100%" alt="After an exam with a faulty question. Without the plugin, the attempt is open at any time, eleven students write e-mails, marks are changed one by one and the reasons lie in many inboxes. With the plugin, students look at the exam between two dates, the eleven objections are in one list, the question is corrected once and the reasons are in one record."></picture>

The plugin adds a page "Exam review" to a quiz. Teachers use it after an exam, the exam office sees all reviews of its courses, and nothing of it runs while students write. For practice tests there is a second kind of review, in which students try their mistakes again.

Version 1.0.0 has not been used for a real exam yet. Start with a small one, and read [what it cannot do](#what-it-cannot-do).

## One objection, from the text to the new mark

<img src="docs/images/flow.svg" width="100%" alt="A student objects to question 7 and gets a number. The teacher sees the answer beside the objection, upholds it and gives a reason. The mark of the student goes from 0 to 2, and the grade from 4.50 to 4.75.">

The names and numbers in all drawings are examples.

**The student** sees the marked question and writes the objection beside it.

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/view-student-dark.svg"><img src="docs/images/view-student-light.svg" width="100%" alt="Page of the student. On top the numbers of all questions and the time left. Below, question 7 with the answer, the mark and the comment; beside it the objection with a reason, a text that is saved while typing, and the button Send objection."></picture>

**The teacher** works through the objections question by question. Answer, objection and decision are on one page, and the next case is one click away.

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/view-teacher-dark.svg"><img src="docs/images/view-teacher-light.svg" width="100%" alt="Page of the teacher for question 7, where 4 of 11 objections are settled. Three columns side by side: the answer with its mark, the objection of the student, and the decision with the new mark, its effect on the grade, a reason, and the button Save and next."></picture>

## What happens when ...

### ... a question was faulty?

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/scene-question-dark.svg"><img src="docs/images/scene-question-light.svg" width="100%" alt="Three steps. The teacher sees the effect first: 141 of 500 students would gain marks, nobody loses any. One click corrects all of them in the background. The correction can be taken back, and then every mark is as before."></picture>

**Teacher:** chooses full marks for everybody, full marks for certain answers, or some marks more. Open objections to this question are answered with the same reason. **Students:** nothing to do.

### ... the exam may only be seen in a room?

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/scene-room-dark.svg"><img src="docs/images/scene-room-light.svg" width="100%" alt="Three steps. The supervisor shows the code K7M-4QX on the wall. In the room, a student types it and the exam opens with 30 minutes left. Outside of the room the page stays closed and says why."></picture>

**Supervisor:** shows the code. Allowed networks, a time limit and booked seats can be added. **Student:** types the code once.

### ... the network fails while a student writes?

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/scene-network-dark.svg"><img src="docs/images/scene-network-light.svg" width="100%" alt="Three steps. A student writes an objection and it is saved on the server. The network fails: the text stays on the page, which says that there is no connection. The network returns and the text is saved without a click."></picture>

**Student:** keeps the page open. If the login has ended, the text can still be copied.

### ... one person should not decide alone?

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/scene-two-dark.svg"><img src="docs/images/scene-two-light.svg" width="100%" alt="Three steps. One teacher recommends a decision. A second person sees it and decides; the mark changes only then. The student gets the reason, without the names of both."></picture>

**Teacher A:** recommends. **Teacher B:** decides. The review can also keep the person who marked an answer from deciding about it.

### ... somebody asks a year later?

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/scene-record-dark.svg"><img src="docs/images/scene-record-light.svg" width="100%" alt="Three steps. Every step of a review is written down and linked to the one before. The exam office downloads the record of one student as PDF or CSV with a checksum. If somebody changes an entry in the database, the record says at which entry the chain is broken."></picture>

**Exam office:** downloads the record. It shows changes made by accident or by hand. It proves nothing against somebody who can write to the database and calculates the whole chain again.

### ... it was only a practice test?

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/scene-practice-dark.svg"><img src="docs/images/scene-practice-light.svg" width="100%" alt="Three steps. After a practice test a wrong answer is marked, but the solution stays hidden. The student tries the same question again. After a right try, or on request, the solution appears. The grade of the quiz does not change."></picture>

**Student:** tries again and keeps private notes. **Teacher:** sees which questions the class should repeat, without names.

## How it looks in Moodle

The objections of an exam, grouped by question. More pictures are in the guides.

<img src="docs/images/screen-desk.png" width="100%" alt="Page Objections of a physics exam with 12 open objections. Each question has its own row with the number of objections, their reasons, the most frequent answer, and the buttons List, Correct for everybody and Work on these.">

## What it cannot do

- **Photos of the screen.** Name and time lie across the page, so a picture can be traced. Nobody can prevent it.
- **Marks go up, not down,** unless the site and the review allow it. A lower mark then needs a second person, and the student is told first.
- **No legal advice.** Deadlines, roles and retention times are settings. Whether they fit your rules is for you to check.
- Only the quiz of Moodle, no assignments and no paper exams. There are no pages for the Moodle app; students use the browser.

All limits: [administrators](docs/administrators.md#limits).

## Set it up

Needs Moodle 5.0 to 5.3 and a working cron.

1. Copy the plugin to `local/examreview` (from Moodle 5.1 on `public/local/examreview`) and open **Site administration**.
2. Switch on **Exam reviews allowed**. It is off after the installation.
3. In the settings of a quiz, choose a kind of review and the dates. Save.
4. Open **Exam review** in the menu of the quiz, pick a ready-made setting and go through the list "Ready to publish?".
5. Press **Publish**. Students get a message with the dates.

| You want to | Page |
|:--|:--|
| Publish a review, decide, correct a question | [Teachers](docs/teachers.md) |
| Look at your exam and object | [Students](docs/students.md) |
| Settings, rights, record, retention, limits | [Administrators and exam office](docs/administrators.md) |
| Repeat the tests | [Test plan](docs/TEST_PLAN.md) |
| Report a security problem | [Security policy](SECURITY.md) |

## Evidence

The tests ran on version 1.0.0, the full-size trial and the times on its last test version.

| What | How much |
|:--|:--|
| Unit tests | 98 tests with 728 checks, on Moodle 5.0 to 5.3 with PostgreSQL and MariaDB |
| Browser tests | 15 scenarios with 399 steps, in Firefox and Chrome, with accessibility checks |
| Full-size trial | 500 students sent an objection within two minutes: 500 receipts, none lost |
| Correction for 500 students | killed twice, continued, taken back: every grade equal to a separate calculation |
| Opening a question of a 120-question exam | 0.12 s, the review page of the quiz itself 0.20 s |

Not tried: real iPhones, iPads and the Safari of a Mac, and exams at an institution. These figures do not replace a trial on your own site. [How they were measured](docs/TEST_PLAN.md#full-size)

## Colophon

| | |
|:--|:--|
| Checks | [Latest test runs](https://github.com/nexterday/moodle-local_examreview/actions) |
| Release | [Releases and downloads](https://github.com/nexterday/moodle-local_examreview/releases), [changes](CHANGELOG.md) |
| Moodle | 5.0 to 5.3, PHP 8.2 to 8.4 |
| Author | [Nexterday](https://github.com/nexterday) |
| Licence | [GNU GPL v3 or later](LICENSE). Use at your own risk. |
