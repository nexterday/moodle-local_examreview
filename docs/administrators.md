# Administrators and exam office

## Install

1. Copy the plugin to `local/examreview`, from Moodle 5.1 on to `public/local/examreview`, and open **Site administration**.
2. Cron has to run every minute. Messages, corrections for everybody and the release of decisions are background tasks.
3. Switch the plugin on. Until then all its pages are closed.

No other plugin and no outside service is needed. The plugin sends no data anywhere.

## Settings

**Site administration > Plugins > Local plugins > Exam review**

| Setting | Default | Effect |
|:--|:--|:--|
| Exam reviews allowed | off | Switching it off later closes all pages and deletes nothing |
| Marks may go down | off | When on, each review can allow it. A second person confirms a lower mark, and the student is told before it counts |
| Objections per attempt | 50 | Most questions of one attempt somebody can object to |
| Days until an objection is overdue | 7 | Staff get a message. 0 switches it off |
| Smallest group in statistics | 5 | Reasons in learning reviews appear only from this number of students on |
| Months to keep formal reviews | 24 | Counted from the end of the review. 0 keeps them for ever |
| Months to keep learning reviews | 6 | Counted from the last change of a student. 0 keeps them for ever |

## Rights

| Right `local/examreview:` | Who has it at first | For |
|:--|:--|:--|
| `review` | Student | Look at the own exam and object |
| `viewcases`, `answer` | Non-editing teacher, teacher, manager | See objections, recommend a decision |
| `supervise` | Non-editing teacher, teacher, manager | Room code, times, who has looked |
| `decide` | Teacher, manager | Decide and change marks |
| `manage` | Teacher, manager | Set up, publish and complete a review |
| `correctall` | Teacher, manager | Correct a question for everybody |
| `viewlog` | Manager | See and download the record |
| `overview` | Manager | List of all reviews of a category |

The rights of the quiz are needed as well: to see reports for objections, to grade for decisions, to regrade for corrections. With separate groups, staff see only members of their own groups. Somebody without a group sees nobody.

## Overview for the exam office

**Site administration > Reports > Exam reviews of all courses**, or the same page in a course category. It shows dates, open objections, how long the oldest one waits, and which reviews are overdue.

## Record

The tab **Record** of a review lists who did what and when, for the whole exam or one student. It can be downloaded as PDF and CSV, each with a checksum of its content.

Every step holds the hash of the one before. The page says so when an entry was changed or removed in the database. Somebody who can write to the database and calculates all hashes again is not found this way. If you need that, keep the downloaded record and its checksum in another place.

Internal notes of staff are in the record of the exam. In a blind review, the record shows numbers instead of names until all decisions are released.

Letters that the font of the PDF does not have, such as emojis, appear there as their code. The CSV has all of them.

## Deletion, backup and privacy

- **Retention.** When the time is over, people who manage the review get a message. Fourteen days later the objections, decisions and the record are deleted. Marks stay.
- **Backup** of a quiz with user data holds the review. The room code and second tries are left out. A copy without user data is a draft with the same settings.
- **Course reset** moves the dates and deletes the reviews of deleted attempts.
- **Privacy requests.** Students and staff get what belongs to them. When the data of a person is deleted, decisions of staff stay, without the name.

## Tasks

| Task | When |
|:--|:--|
| Reminders before the end of an exam review | every hour |
| Daily check of exam reviews | in the morning: new and overdue objections, retention, and whether the quiz itself shows the attempts again |
| Messages, corrections, release | when they are needed |

If a correction stays at "Running", look at the ad hoc task `\local_examreview\task\correct`. It continues at the next run of cron.

## Limits

- The page cannot keep anybody from taking a photo. Name and time across the page make it traceable.
- A right answer that students have seen is no longer secret. Use new questions for the next exam.
- Only attempts of the Moodle quiz that are handed in. No assignments, no paper exams.
- A correction always needs one person only, also when decisions need two.
- A question type that puts file addresses together in its own JavaScript may not show these files. Try unusual question types before an exam review.
- There are no pages for the Moodle app. Students use the browser of the phone.
- The plugin does not know the law of your country or the rules of your institution.

## Why it works this way

- **The review options of the quiz stay closed.** If the quiz showed the attempt itself, dates, code and networks would mean nothing. So the plugin shows questions through its own page and checks each file address again.
- **A decision writes a manual mark.** The quiz keeps such a mark when it is regraded. The cost: the question no longer follows later changes of its answer key for this student.
- **Marks belong to what was on the screen.** If a mark has changed since, saving is refused. One more click is cheaper than a wrong mark.
- **Small numbers stay hidden.** In a learning review, a question shows reasons and second tries only when enough different students are behind it.
- **A correction runs in portions.** Each mark is saved on its own, so a stopped server costs nothing. The cost: for some seconds, part of the students have the new mark already.
