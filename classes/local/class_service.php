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
 * What a class has learned, and what it asks.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Counts for teachers, and answers to the questions of students. No name ever leaves this class.
 */
final class class_service {
    /**
     * Questions of the quiz with what the class has done about them, the most missed first.
     *
     * @param access $access the quiz and its review
     * @return \stdClass enough (whether the notes can be counted), complete (whether those of all questions are),
     *     people, needed, questions (rows with entryid, name, slots, answers, missed, tried, solved, causes)
     */
    public static function get_view(access $access): \stdClass {
        global $DB;
        $questions = [];
        foreach (correction_service::get_answers($access) as $row) {
            $questions[$row->entryid] ??= (object) [
                'entryid' => (int) $row->entryid, 'name' => $row->questionname, 'attemptid' => (int) $row->attemptid,
                'slots' => [], 'answers' => 0, 'missed' => 0, 'tried' => 0, 'solved' => 0, 'causes' => [],
            ];
            $questions[$row->entryid]->slots[$row->slot] = (int) $row->slot;
            $questions[$row->entryid]->answers++;
            $questions[$row->entryid]->missed += (float) $row->mark < $row->maxmark - mark_writer::TINY ? 1 : 0;
        }
        [$people, $params] = $access->get_people_sql('p.userid');
        $rows = $DB->get_records_sql(
            "SELECT p.id, p.userid, p.tries, p.solved, p.cause, v.questionbankentryid AS entryid
               FROM {local_examreview_practice} p
               JOIN {question_versions} v ON v.questionid = p.questionid
              WHERE p.reviewid = :reviewid AND $people",
            $params + ['reviewid' => $access->get_review()->get_id()]
        );
        $view = (object) [
            'people' => count(array_unique(array_column($rows, 'userid'))),
            'needed' => max(1, (int) get_config('local_examreview', 'mingroup')),
        ];
        $view->enough = $view->people >= $view->needed;
        $view->complete = true;
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row->entryid][] = $row;
        }
        foreach ($groups as $entryid => $own) {
            $question = $questions[$entryid] ?? null;
            // Each question on its own: with one single person behind it, the report of the quiz would give the name away.
            if (!$question || count(array_unique(array_column($own, 'userid'))) < $view->needed) {
                $view->complete = false;
                continue;
            }
            $question->tried = count(array_filter($own, fn($row) => $row->tries));
            $question->solved = count(array_filter($own, fn($row) => $row->solved));
            $question->causes = array_count_values(array_filter(array_column($own, 'cause')));
        }
        uasort($questions, fn($a, $b) => $b->missed / $b->answers <=> $a->missed / $a->answers);
        $view->questions = $questions;
        return $view;
    }

    /**
     * Questions of students by question of the quiz, without names.
     *
     * @param access $access the quiz and its review
     * @return \stdClass[][] by question of the question bank: rows with text, answer, timecreated, timeanswered
     */
    public static function get_asked(access $access): array {
        global $DB;
        [$people, $params] = $access->get_people_sql('s.userid');
        $rows = $DB->get_records_sql(
            "SELECT s.id, s.text, s.answer, s.timecreated, s.timeanswered, v.questionbankentryid AS entryid
               FROM {local_examreview_question} s
               JOIN {question_versions} v ON v.questionid = s.questionid
              WHERE s.reviewid = :reviewid AND $people
           ORDER BY s.timeanswered, s.timecreated, s.id",
            $params + ['reviewid' => $access->get_review()->get_id()]
        );
        $asked = [];
        foreach ($rows as $row) {
            $asked[(int) $row->entryid][] = $row;
        }
        return $asked;
    }

    /**
     * How many questions of students wait for an answer.
     *
     * @param access $access the quiz and its review
     * @param int $after only those asked after this time
     * @return int
     */
    public static function count_waiting(access $access, int $after = 0): int {
        global $DB;
        [$people, $params] = $access->get_people_sql('s.userid');
        return $DB->count_records_sql(
            "SELECT COUNT(s.id)
               FROM {local_examreview_question} s
              WHERE s.reviewid = :reviewid AND s.timeanswered = 0 AND s.timecreated > :after AND $people",
            $params + ['reviewid' => $access->get_review()->get_id(), 'after' => $after]
        );
    }

    /**
     * Answers everybody who has asked about a question and waits.
     *
     * @param access $access the quiz and its review
     * @param int $entryid question of the question bank
     * @param string $text the answer
     * @return int number of people who get it
     */
    public static function answer(access $access, int $entryid, string $text): int {
        $access->require('answer');
        $text = util::clean_text($text);
        $userids = util::locked('ask' . $access->quiz->id, function () use ($access, $entryid, $text) {
            global $DB, $USER;
            [$people, $params] = $access->get_people_sql('s.userid');
            $rows = $DB->get_records_sql(
                "SELECT s.id, s.userid
                   FROM {local_examreview_question} s
                   JOIN {question_versions} v ON v.questionid = s.questionid
                  WHERE s.reviewid = :reviewid AND s.timeanswered = 0 AND v.questionbankentryid = :entryid AND $people",
                $params + ['reviewid' => $access->get_review()->get_id(), 'entryid' => $entryid]
            );
            foreach ($rows as $row) {
                $DB->update_record('local_examreview_question', (object) [
                    'id' => $row->id, 'answer' => $text, 'answeredby' => (int) $USER->id, 'timeanswered' => util::now(),
                ]);
            }
            return array_unique(array_column($rows, 'userid'));
        });
        foreach ($userids as $userid) {
            notifier::queue($access->get_review(), 'answered', ['userid' => (int) $userid]);
        }
        return count($userids);
    }
}
