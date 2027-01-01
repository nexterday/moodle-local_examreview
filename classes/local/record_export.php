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
 * The record of an exam or of one student, as a page, CSV or PDF.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Collects what has happened in a review.
 *
 * Page and files use the same data, so they can never say different things. Internal notes stay inside: the record may be
 * handed to somebody outside of the course.
 */
final class record_export {
    /** @var string[] Names of students that replace the real ones, by person */
    private array $aliases = [];

    /** @var string[] Real names by person */
    private array $names = [];

    /** @var bool whether markers must not learn yet whose exam a case belongs to */
    public readonly bool $ishidden;

    /**
     * Checks the rights and prepares the record.
     *
     * @param access $access the quiz and its review
     * @param int $userid only what concerns this student, 0 for the whole exam
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var int only this student, 0 for everybody */
        private readonly int $userid = 0
    ) {
        global $DB;
        $access->require('viewlog');
        $review = $access->get_review();
        $where = 'reviewid = ? AND state NOT IN (?, ?, ?)';
        $done = [case_service::RELEASED, case_service::DRAFT, case_service::WITHDRAWN];
        $this->ishidden = $review->is_on('blind')
            && $DB->record_exists_select('local_examreview_case', $where, [$review->get_id(), ...$done]);
        if ($userid && $this->ishidden) {
            throw new \moodle_exception('error_blindrecord', 'local_examreview');
        }
        if ($userid && !$access->can_see_person($userid)) {
            throw new \moodle_exception('error_noattempt', 'local_examreview');
        }
    }

    /**
     * Condition for rows of people this record is about.
     *
     * @param string $column column with the student
     * @param bool $general whether rows without a student belong to it
     * @return array condition, values (named)
     */
    private function get_people_sql(string $column, bool $general = false): array {
        if ($this->userid) {
            return ["$column = :person", ['person' => $this->userid]];
        }
        [$sql, $params] = $this->access->get_people_sql($column);
        return [$general ? "($column IS NULL OR $sql)" : $sql, $params];
    }

    /**
     * Students who have an attempt, for the choice on the page.
     *
     * @return string[] name by person
     */
    public function get_people(): array {
        global $DB;
        if ($this->ishidden) {
            return [];
        }
        [$sql, $params] = $this->access->get_people_sql('u.id');
        $fields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $rows = $DB->get_records_sql(
            "SELECT u.id, $fields
               FROM {user} u
              WHERE u.deleted = 0 AND $sql AND EXISTS (
                    SELECT 1 FROM {quiz_attempts} a WHERE a.userid = u.id AND a.quiz = :quizid AND a.preview = 0)
           ORDER BY u.lastname, u.firstname, u.id",
            $params + ['quizid' => $this->access->quiz->id]
        );
        return array_map(fn($row) => fullname($row), $rows);
    }

    /**
     * Number of steps in the log.
     *
     * @return int
     */
    public function count_log(): int {
        global $DB;
        [$sql, $params] = $this->get_people_sql('l.relateduserid', true);
        $params['reviewid'] = $this->access->get_review()->get_id();
        return $DB->count_records_sql(
            "SELECT COUNT(l.id) FROM {local_examreview_log} l WHERE l.reviewid = :reviewid AND $sql",
            $params
        );
    }

    /**
     * Steps of the log, ready to be shown.
     *
     * @param int $from first row
     * @param int $limit number of rows, 0 for all
     * @param bool $newest whether the newest comes first
     * @return array[] rows with time, who, action, student, question, detail
     */
    public function get_log(int $from = 0, int $limit = 0, bool $newest = false): array {
        global $DB;
        [$sql, $params] = $this->get_people_sql('l.relateduserid', true);
        $rows = $DB->get_records_sql(
            "SELECT l.id, l.timecreated, l.userid, l.relateduserid, l.action, l.slot, l.detail
               FROM {local_examreview_log} l
              WHERE l.reviewid = :reviewid AND $sql
           ORDER BY l.id " . ($newest ? 'DESC' : 'ASC'),
            $params + ['reviewid' => $this->access->get_review()->get_id()],
            $from,
            $limit
        );
        $this->load_names(array_merge(array_column($rows, 'userid'), array_column($rows, 'relateduserid')));
        return array_values(array_map(fn($row) => [
            self::time((int) $row->timecreated),
            $row->userid && $row->userid === $row->relateduserid
                ? $this->get_student((int) $row->relateduserid) : $this->get_staff($row->userid),
            get_string('log_' . $row->action, 'local_examreview'),
            $row->relateduserid === null ? '' : $this->get_student((int) $row->relateduserid),
            (string) $row->slot,
            (string) $row->detail,
        ], $rows));
    }

    /**
     * Everything of the record.
     *
     * @return array[] parts with title, columns (names) and rows (texts)
     */
    public function get_parts(): array {
        $parts = [
            ['record_exam', ['record_what', 'record_value'], $this->get_facts()],
            ['record_visits', ['student', 'record_first', 'record_last', 'record_minutes', 'record_views'], $this->get_visits()],
            ['record_cases', [
                'record_receipt', 'student', 'record_question', 'record_sent', 'record_state', 'record_text',
            ], $this->get_cases()],
            ['record_decisions', [
                'record_receipt', 'record_time', 'record_outcome', 'record_before', 'record_after', 'record_reason',
                'record_recommended', 'record_decided',
            ], $this->get_decisions()],
            ['record_marks', [
                'student', 'record_question', 'record_before', 'record_after', 'record_time', 'record_state', 'record_reason',
            ], $this->get_corrections()],
            ['record_log', [
                'record_time', 'record_who', 'record_action', 'student', 'record_question', 'record_detail',
            ], $this->get_log()],
        ];
        return array_map(fn($part) => [
            'title' => get_string($part[0], 'local_examreview'),
            'columns' => array_map(fn($name) => get_string($name, 'local_examreview'), $part[1]),
            'rows' => $part[2],
        ], $parts);
    }

    /**
     * Checksum over the content. It changes with the language, because the content is text.
     *
     * @param array[] $parts result of get_parts()
     * @return string
     */
    public static function get_checksum(array $parts): string {
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Loads names of people who are not known yet.
     *
     * @param array $ids numbers of people, also null
     */
    private function load_names(array $ids): void {
        global $DB;
        $ids = array_diff(array_unique(array_map('intval', $ids)), [0], array_keys($this->names));
        foreach (array_chunk($ids, 1000) as $portion) {
            foreach ($DB->get_records_list('user', 'id', $portion) as $user) {
                $this->names[(int) $user->id] = fullname($user);
            }
        }
    }

    /**
     * Name of a student, or a number while the names are hidden.
     *
     * @param int $id the student, 0 for somebody whose data was erased
     * @return string
     */
    private function get_student(int $id): string {
        if (!$id) {
            return get_string('record_erased', 'local_examreview');
        }
        if ($this->ishidden) {
            $number = count($this->aliases) + 1;
            return $this->aliases[$id] ??= get_string('record_alias', 'local_examreview', $number);
        }
        return $this->names[$id] ?? get_string('record_erased', 'local_examreview');
    }

    /**
     * Name of somebody who has done something.
     *
     * @param int|string|null $id the person
     * @return string
     */
    private function get_staff(int|string|null $id): string {
        return $id === null ? '' : ($this->names[(int) $id] ?? get_string('record_erased', 'local_examreview'));
    }

    /**
     * A time that reads the same everywhere.
     *
     * @param int $time the time
     * @return string
     */
    private static function time(int $time): string {
        if (!$time) {
            return '';
        }
        return (new \DateTimeImmutable("@$time"))->setTimezone(\core_date::get_server_timezone_object())->format('Y-m-d H:i:s P');
    }

    /**
     * What the record is about.
     *
     * @return array[]
     */
    private function get_facts(): array {
        $review = $this->access->get_review();
        $this->load_names([$this->userid, $review->record->publishedby, $review->record->finalby]);
        $rows = [
            ['course', format_string($this->access->course->fullname, true, ['escape' => false])],
            ['record_exam', format_string($this->access->quiz->name, true, ['escape' => false])],
            ['student', $this->userid ? $this->get_student($this->userid) : ''],
            ['timeopen', self::time($review->get_int('timeopen'))],
            ['timeclose', self::time($review->get_int('timeclose'))],
            ['timeobject', self::time($review->get_object_deadline())],
            ['record_published', self::time($review->get_int('timepublished'))],
            ['record_sealed', self::time($review->get_int('timefinal'))],
        ];
        $rows = array_filter($rows, fn($row) => $row[1] !== '');
        return array_values(array_map(fn($row) => [
            get_string($row[0], $row[0] === 'course' ? 'core' : 'local_examreview'), $row[1],
        ], $rows));
    }

    /**
     * Who has looked at an exam.
     *
     * @return array[]
     */
    private function get_visits(): array {
        global $DB;
        [$sql, $params] = $this->get_people_sql('v.userid');
        $rows = $DB->get_records_sql(
            "SELECT v.id, v.userid, v.timefirst, v.timelast, v.seconds, v.views
               FROM {local_examreview_visit} v
              WHERE v.reviewid = :reviewid AND $sql
           ORDER BY v.timefirst, v.id",
            $params + ['reviewid' => $this->access->get_review()->get_id()]
        );
        $this->load_names(array_column($rows, 'userid'));
        return array_values(array_map(fn($row) => [
            $this->get_student((int) $row->userid), self::time((int) $row->timefirst), self::time((int) $row->timelast),
            (string) ceil($row->seconds / MINSECS), (string) $row->views,
        ], $rows));
    }

    /**
     * Objections with what the student has written. One that was taken back and is being changed is a draft again, and
     * nobody of the staff may read a text that was not sent.
     *
     * @return array[]
     */
    private function get_cases(): array {
        global $DB;
        [$sql, $params] = $this->get_people_sql('c.userid');
        $rows = $DB->get_records_sql(
            "SELECT e.id, c.receipt, c.userid, c.slot, c.timesubmitted, c.state, e.text
               FROM {local_examreview_case} c
               JOIN {local_examreview_entry} e ON e.caseid = c.id AND e.role = 'student'
              WHERE c.reviewid = :reviewid AND c.timesubmitted > 0 AND c.state <> :draft AND $sql
           ORDER BY c.timesubmitted, c.id, e.id",
            $params + ['draft' => case_service::DRAFT, 'reviewid' => $this->access->get_review()->get_id()]
        );
        $this->load_names(array_column($rows, 'userid'));
        return array_values(array_map(fn($row) => [
            (string) $row->receipt, $this->get_student((int) $row->userid), self::slot((int) $row->slot),
            self::time((int) $row->timesubmitted), get_string('staffcase_' . $row->state, 'local_examreview'), $row->text,
        ], $rows));
    }

    /**
     * Number of a question, or the words for the whole exam.
     *
     * @param int $slot the question
     * @return string
     */
    private static function slot(int $slot): string {
        return $slot ? (string) $slot : get_string('wholeexam', 'local_examreview');
    }

    /**
     * All decisions, also those that were replaced later.
     *
     * @return array[]
     */
    private function get_decisions(): array {
        global $DB;
        [$sql, $params] = $this->get_people_sql('c.userid');
        $rows = $DB->get_records_sql(
            "SELECT d.*, c.receipt
               FROM {local_examreview_decision} d
               JOIN {local_examreview_case} c ON c.id = d.caseid
              WHERE c.reviewid = :reviewid AND $sql
           ORDER BY d.id",
            $params + ['reviewid' => $this->access->get_review()->get_id()]
        );
        $this->load_names(array_merge(array_column($rows, 'recommendedby'), array_column($rows, 'decidedby')));
        return array_values(array_map(fn($row) => [
            (string) $row->receipt, self::time((int) ($row->timedecided ?: $row->timerecommended)),
            get_string('outcome_' . $row->outcome, 'local_examreview'),
            util::plain_mark($row->markbefore), util::plain_mark($row->markafter), $row->reason,
            $this->get_staff($row->recommendedby), $this->get_staff($row->decidedby),
        ], $rows));
    }

    /**
     * Marks that were part of a correction for everybody.
     *
     * @return array[]
     */
    private function get_corrections(): array {
        global $DB;
        [$sql, $params] = $this->get_people_sql('i.userid');
        $rows = $DB->get_records_sql(
            "SELECT i.id, i.userid, i.slot, i.markbefore, i.markafter, i.timemodified, i.state, c.reason
               FROM {local_examreview_correctionitem} i
               JOIN {local_examreview_correction} c ON c.id = i.correctionid
              WHERE c.reviewid = :reviewid AND $sql
           ORDER BY i.id",
            $params + ['reviewid' => $this->access->get_review()->get_id()]
        );
        $this->load_names(array_column($rows, 'userid'));
        return array_values(array_map(fn($row) => [
            $this->get_student((int) $row->userid), (string) $row->slot, util::plain_mark($row->markbefore),
            util::plain_mark($row->markafter), self::time((int) $row->timemodified),
            get_string('item_' . $row->state, 'local_examreview'), $row->reason,
        ], $rows));
    }

    /**
     * What the files say about themselves.
     *
     * @param array[] $parts result of get_parts()
     * @return string[]
     */
    private function get_closing(array $parts): array {
        $check = record::verify($this->access->get_review()->get_id());
        $lines = [
            get_string('record_checksum', 'local_examreview', self::get_checksum($parts)),
            get_string($check->ok ? 'record_chain_ok' : 'record_chain_broken', 'local_examreview', $check),
            get_string('record_proof', 'local_examreview'),
            get_string('record_created', 'local_examreview', self::time(util::now())),
        ];
        if ($this->ishidden) {
            $lines[] = get_string('record_hidden', 'local_examreview');
        }
        return $lines;
    }

    /**
     * The record as CSV.
     *
     * @return string
     */
    public function to_csv(): string {
        $parts = $this->get_parts();
        $file = fopen('php://temp', 'w+');
        // Spreadsheet programs recognise the encoding by this mark.
        fwrite($file, "\xEF\xBB\xBF");
        $put = fn(array $row) => fputcsv($file, array_map([self::class, 'cell'], $row), ',', '"', '');
        foreach ($parts as $part) {
            $put([$part['title']]);
            $put($part['columns']);
            array_map($put, $part['rows']);
            $put(['']);
        }
        foreach ($this->get_closing($parts) as $line) {
            $put([$line]);
        }
        rewind($file);
        $text = stream_get_contents($file);
        fclose($file);
        return $text;
    }

    /**
     * A cell that no spreadsheet program takes for a formula.
     *
     * @param string $text the text
     * @return string
     */
    public static function cell(string $text): string {
        return preg_match('/^\s*[=+\-@\t\r]/', $text) && !is_numeric($text) ? "'" . $text : $text;
    }

    /**
     * The record as PDF.
     *
     * @return string content of the file
     */
    public function to_pdf(): string {
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');
        $parts = $this->get_parts();
        $pdf = new \pdf('L');
        $font = empty($CFG->pdfexportfont) ? 'freesans' : $CFG->pdfexportfont;
        $title = get_string('record_title', 'local_examreview', format_string(
            $this->access->quiz->name,
            true,
            ['escape' => false]
        ));
        $pdf->SetTitle($title);
        $pdf->SetFont($font, '', 8);
        $title = self::get_printable($pdf, $title);
        $pdf->setPrintHeader(false);
        $pdf->setFooterFont([$font, '', 8]);
        $pdf->SetMargins(12, 12, 12);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->AddPage();
        $pdf->SetFont($font, 'B', 15);
        $pdf->MultiCell(0, 0, $title, 0, 'L');
        foreach ($parts as $part) {
            if ($part['rows']) {
                $this->add_table($pdf, $font, $part);
            }
        }
        $pdf->Ln(4);
        $pdf->SetFont($font, '', 8);
        foreach ($this->get_closing($parts) as $line) {
            $pdf->MultiCell(0, 0, $line, 0, 'L');
        }
        return $pdf->Output('', 'S');
    }

    /**
     * Draws one part of the record. Cells are drawn one by one: HTML tables of this library take minutes for long logs.
     *
     * @param \pdf $pdf the file
     * @param string $font name of the font
     * @param array $part title, columns, rows
     */
    private function add_table(\pdf $pdf, string $font, array $part): void {
        $pdf->Ln(4);
        $pdf->SetFont($font, 'B', 11);
        $pdf->MultiCell(0, 0, $part['title'], 0, 'L');
        $width = $pdf->getPageWidth() - 24;
        // Columns with long texts get more room, short ones at least a small part.
        $sizes = [];
        foreach ($part['columns'] as $number => $name) {
            $lengths = array_map(fn($row) => min(60, \core_text::strlen($row[$number])), array_slice($part['rows'], 0, 200));
            $sizes[] = max(9, \core_text::strlen($name), ...$lengths);
        }
        $widths = array_map(fn($size) => $width * $size / array_sum($sizes), $sizes);
        $pdf->SetFont($font, 'B', 8);
        $this->add_row($pdf, $widths, $part['columns']);
        $pdf->SetFont($font, '', 8);
        foreach ($part['rows'] as $row) {
            $this->add_row($pdf, $widths, $row);
        }
    }

    /**
     * Replaces characters the font does not have by their code, such as [U+1F600]. The library would print PHP warnings
     * into the file. The CSV file keeps the characters.
     *
     * @param \pdf $pdf the file, with its font set
     * @param string $text the text
     * @return string
     */
    private static function get_printable(\pdf $pdf, string $text): string {
        return preg_replace_callback('/[^\x00-\x7F]/u', function (array $found) use ($pdf): string {
            return $pdf->isCharDefined($found[0]) ? $found[0] : sprintf('[U+%04X]', \core_text::utf8ord($found[0]));
        }, $text);
    }

    /**
     * Draws one row.
     *
     * @param \pdf $pdf the file
     * @param float[] $widths widths of the columns
     * @param string[] $row texts
     */
    private function add_row(\pdf $pdf, array $widths, array $row): void {
        $lines = 1;
        foreach ($row as $number => $text) {
            // A text longer than half a page would leave it. The CSV file always has all of it.
            $text = self::get_printable($pdf, $text);
            $row[$number] = \core_text::strlen($text) > 1500 ? \core_text::substr($text, 0, 1500) . ' (...)' : $text;
            $lines = max($lines, $pdf->getNumLines($row[$number], $widths[$number]));
        }
        $height = min(160, $lines * 3.9 + 0.6);
        if ($pdf->GetY() + $height > $pdf->getPageHeight() - 15) {
            $pdf->AddPage();
        }
        foreach ($row as $number => $text) {
            $last = $number === count($row) - 1;
            $pdf->MultiCell(
                $widths[$number],
                $height,
                $text,
                'B',
                'L',
                false,
                $last ? 1 : 0,
                null,
                null,
                true,
                0,
                false,
                true,
                $height,
                'T',
                true
            );
        }
    }
}
