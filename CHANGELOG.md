# Changelog

All notable changes to this project are written down here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.0.0] - 2027-01-01

First release, for Moodle 5.0 to 5.3.

### Added

- Tables, rights, site settings and events of the plugin.
- A record of each review whose rows are linked by a hash.
- Setting up a review with ready-made settings, a live preview and a check before publishing.
- The marked exam for students: questions as chips with marks, lost marks only, time left.
- Reviews in a room: code of the supervisor, allowed networks, a time limit, and times students book.
- Record of an exam or a student as PDF and CSV with a checksum, overview for the exam office, time limits for stored data, backup, course reset and privacy requests.
- Learning review for practice tests: second tries before the solution, reasons and private notes, open points of a course, questions to the teacher, figures of the class without names.
- Correction of a faulty question for everybody: effect before the start, portions in the background, can be taken back.
- Desk for objections: grouped by question, answer and objection side by side, new mark with its effect on the grade, two persons, release together, saved texts.
- Objections to single questions or the whole exam: saved while typing, receipt with a number, taken back until somebody starts.
- Own dates for people and groups, messages and a reminder before the end.
- Guides for students, teachers and administrators, a test plan, a test data generator, and scripts that create and check an exam with 500 students.

### Security

- A text that was taken back and not sent again does not appear in the record.
- "Anybody except the one who marked the answer" looks at every mark given by hand, not only the first.
- A review can be completed only when own dates and booked times are over as well, and only by somebody who sees all groups.
- In a learning review, reasons and second tries appear only for questions with enough different students.
- Sending, taking back and booking have a limit in ten minutes.
