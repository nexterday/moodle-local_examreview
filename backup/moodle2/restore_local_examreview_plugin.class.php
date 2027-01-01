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
 * Restore of a review with its quiz.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Reads the review out of a backup.
 *
 * The attempts of the quiz do not exist yet when this part of the file is read. So the rows are only collected here, and
 * written at the very end of the restore.
 */
class restore_local_examreview_plugin extends restore_local_plugin {
    /** @var string[] Tables below a review and the path to them. */
    private const PATHS = [
        'window' => '', 'slot' => '', 'booking' => '', 'visit' => '', 'correction' => '',
        'correctionitem' => 'correction', 'case' => '', 'entry' => 'case', 'decision' => 'case', 'reply' => '',
        'practice' => '', 'question' => '', 'log' => '',
    ];

    /** @var stdClass[][] rows of the file by table */
    private array $rows = [];

    /**
     * Elements of the file this plugin reads.
     *
     * @return restore_path_element[]
     */
    protected function define_module_plugin_structure() {
        if ($this->task->get_modulename() !== 'quiz') {
            return [];
        }
        $top = $this->get_pathfor('/examreview_reviews/examreview_review');
        $paths = [new restore_path_element('examreview_review', $top)];
        foreach (self::PATHS as $table => $parent) {
            $middle = $parent === '' ? '' : "/examreview_{$parent}s/examreview_$parent";
            $paths[] = new restore_path_element("examreview_$table", "$top$middle/examreview_{$table}s/examreview_$table");
        }
        return $paths;
    }

    /**
     * Collects a row of the part "review".
     *
     * @param array $data the row
     */
    public function process_examreview_review($data) {
        $this->rows['review'][] = (object) $data;
    }

    /**
     * Collects a row of the part "window".
     *
     * @param array $data the row
     */
    public function process_examreview_window($data) {
        $this->rows['window'][] = (object) $data;
    }

    /**
     * Collects a row of the part "slot".
     *
     * @param array $data the row
     */
    public function process_examreview_slot($data) {
        $this->rows['slot'][] = (object) $data;
    }

    /**
     * Collects a row of the part "booking".
     *
     * @param array $data the row
     */
    public function process_examreview_booking($data) {
        $this->rows['booking'][] = (object) $data;
    }

    /**
     * Collects a row of the part "visit".
     *
     * @param array $data the row
     */
    public function process_examreview_visit($data) {
        $this->rows['visit'][] = (object) $data;
    }

    /**
     * Collects a row of the part "correction".
     *
     * @param array $data the row
     */
    public function process_examreview_correction($data) {
        $this->rows['correction'][] = (object) $data;
    }

    /**
     * Collects a row of the part "correctionitem".
     *
     * @param array $data the row
     */
    public function process_examreview_correctionitem($data) {
        $this->rows['correctionitem'][] = (object) $data;
    }

    /**
     * Collects a row of the part "case".
     *
     * @param array $data the row
     */
    public function process_examreview_case($data) {
        $this->rows['case'][] = (object) $data;
    }

    /**
     * Collects a row of the part "entry".
     *
     * @param array $data the row
     */
    public function process_examreview_entry($data) {
        $this->rows['entry'][] = (object) $data;
    }

    /**
     * Collects a row of the part "decision".
     *
     * @param array $data the row
     */
    public function process_examreview_decision($data) {
        $this->rows['decision'][] = (object) $data;
    }

    /**
     * Collects a row of the part "reply".
     *
     * @param array $data the row
     */
    public function process_examreview_reply($data) {
        $this->rows['reply'][] = (object) $data;
    }

    /**
     * Collects a row of the part "practice".
     *
     * @param array $data the row
     */
    public function process_examreview_practice($data) {
        $this->rows['practice'][] = (object) $data;
    }

    /**
     * Collects a row of the part "question".
     *
     * @param array $data the row
     */
    public function process_examreview_question($data) {
        $this->rows['question'][] = (object) $data;
    }

    /**
     * Collects a row of the part "log".
     *
     * @param array $data the row
     */
    public function process_examreview_log($data) {
        $this->rows['log'][] = (object) $data;
    }

    /**
     * Writes everything once the attempts of the quiz are there.
     */
    public function after_restore_module() {
        global $DB;
        $quiz = $DB->get_record('quiz', ['id' => $this->task->get_activityid()]);
        if (!$quiz || empty($this->rows['review'])) {
            return;
        }
        $restorer = new \local_examreview\local\restorer(
            $quiz,
            fn(string $item, int $old): int => (int) $this->get_mappingid($item, $old, 0),
            $this->apply_date_offset(DAYSECS) - DAYSECS
        );
        $restorer->run($this->rows);
    }
}
