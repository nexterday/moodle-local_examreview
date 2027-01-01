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
 * Backup of a review with its quiz.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Adds the review to the backup of its quiz.
 *
 * Without the data of people a backup holds only the settings. An anonymised backup counts as one without: objections and
 * reasons often name somebody, and nobody can take these names out again.
 */
class backup_local_examreview_plugin extends backup_local_plugin {
    /** @var string[][] Tables below a review: table => parent, column of the parent. */
    private const TABLES = [
        'window' => ['', 'reviewid'], 'slot' => ['', 'reviewid'], 'booking' => ['', 'reviewid'], 'visit' => ['', 'reviewid'],
        'correction' => ['', 'reviewid'], 'correctionitem' => ['correction', 'correctionid'], 'case' => ['', 'reviewid'],
        'entry' => ['case', 'caseid'], 'decision' => ['case', 'caseid'], 'reply' => ['', 'reviewid'],
        'practice' => ['', 'reviewid'], 'question' => ['', 'reviewid'], 'log' => ['', 'reviewid'],
    ];

    /** @var string[] Tables that say nothing about a person. */
    private const GENERAL = ['slot', 'reply'];

    /** @var string[] Columns with a person. */
    private const PEOPLE = [
        'userid', 'relateduserid', 'publishedby', 'finalby', 'usermodified', 'usercreated', 'assignedto', 'recommendedby',
        'decidedby', 'answeredby',
    ];

    /**
     * Structure below the course module.
     *
     * @return backup_plugin_element
     */
    protected function define_module_plugin_structure() {
        $plugin = $this->get_plugin_element();
        if ($this->task->get_modulename() !== 'quiz') {
            return $plugin;
        }
        $people = $this->get_setting_value('userinfo') && !$this->get_setting_value('anonymize');
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);
        $review = $this->add($wrapper, 'review', 'local_examreview', ['quizid' => backup::VAR_ACTIVITYID], $people);
        $elements = ['' => $review];
        foreach (self::TABLES as $table => [$parent, $column]) {
            if ($people || in_array($table, self::GENERAL)) {
                $find = [$column => backup::VAR_PARENTID];
                $elements[$table] = $this->add($elements[$parent], $table, 'local_examreview_' . $table, $find, $people);
            }
        }
        return $plugin;
    }

    /**
     * Adds a table with all of its columns.
     *
     * @param backup_nested_element $parent the element above
     * @param string $name name of the element
     * @param string $table name of the table
     * @param array $find column => value of the rows that belong to the parent
     * @param bool $people whether people are part of the backup
     * @return backup_nested_element
     */
    private function add(
        backup_nested_element $parent,
        string $name,
        string $table,
        array $find,
        bool $people
    ): backup_nested_element {
        global $DB;
        $columns = array_diff(array_keys($DB->get_columns($table)), ['id', 'roomcode']);
        $columns = $people ? $columns : array_diff($columns, self::PEOPLE);
        $group = new backup_nested_element('examreview_' . $name . 's');
        $element = new backup_nested_element('examreview_' . $name, ['id'], $columns);
        $parent->add_child($group);
        $group->add_child($element);
        $element->set_source_table($table, $find, 'id ASC');
        foreach (array_intersect(self::PEOPLE, $columns) as $column) {
            $element->annotate_ids('user', $column);
        }
        if (in_array('groupid', $columns)) {
            $element->annotate_ids('group', 'groupid');
        }
        return $element;
    }
}
