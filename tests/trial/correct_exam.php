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
 * Corrects one question of the large exam and compares all grades with a calculation of its own.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/gradelib.php');

[$options] = cli_get_params(['cmid' => 0, 'slot' => 3, 'do' => 'check', 'questions' => 120, 'fixed' => '', 'help' => false]);
if ($options['help'] || !$options['cmid']) {
    cli_writeln('--do=start  starts "Full marks for everybody" for the question --slot, as the teacher
--do=undo   takes the last correction back
--do=check  compares the grades with the rule of seed_exam.php. --fixed=3,17 names the corrected questions');
    exit(0);
}
\core\session\manager::set_user($DB->get_record('user', ['username' => 'loadteacher'], '*', MUST_EXIST));
$access = \local_examreview\local\access::from_cm((int) $options['cmid']);
$service = \local_examreview\local\correction_service::class;

if ($options['do'] === 'start') {
    $start = microtime(true);
    $entryid = (int) $DB->get_field_sql(
        "SELECT r.questionbankentryid
           FROM {question_references} r
           JOIN {quiz_slots} s ON s.id = r.itemid
          WHERE r.component = 'mod_quiz' AND r.questionarea = 'slot' AND s.quizid = ? AND s.slot = ?",
        [$access->quiz->id, $options['slot']]
    );
    $data = (object) ['kind' => 'full', 'answers' => [], 'points' => 0, 'reason' => 'The question was wrong.'];
    $plan = $service::plan($access, $entryid, $service::check($data));
    cli_writeln(sprintf('preview after %.2f s', microtime(true) - $start));
    $service::start($access, $entryid, $data, $plan->key);
    cli_writeln(sprintf('started after %.2f s', microtime(true) - $start));
    exit(0);
}
if ($options['do'] === 'undo') {
    $all = $service::get_all($access->get_review());
    $service::undo($access, (int) reset($all)->id);
    exit(0);
}

$fixed = array_filter(array_map('intval', explode(',', $options['fixed'])));
$wrong = 0;
$rows = $DB->get_records_sql(
    "SELECT a.userid, u.username, a.sumgrades, g.grade AS quizgrade, gg.finalgrade
       FROM {quiz_attempts} a
       JOIN {user} u ON u.id = a.userid
  LEFT JOIN {quiz_grades} g ON g.quiz = a.quiz AND g.userid = a.userid
  LEFT JOIN {grade_items} i ON i.itemmodule = 'quiz' AND i.iteminstance = a.quiz AND i.itemnumber = 0
  LEFT JOIN {grade_grades} gg ON gg.itemid = i.id AND gg.userid = a.userid
      WHERE a.quiz = ?",
    [$access->quiz->id]
);
foreach ($rows as $row) {
    $student = (int) substr($row->username, 4);
    $right = 0;
    for ($question = 1; $question <= $options['questions']; $question++) {
        $rule = ($student * 7 + $question * 13 + intdiv($student, 3) * $question) % 100 < 50 + $student % 45;
        $right += $rule || in_array($question, $fixed) ? 1 : 0;
    }
    $grade = $right / $options['questions'] * 100;
    $values = [[$row->sumgrades, $right], [$row->quizgrade, $grade], [$row->finalgrade, $grade]];
    foreach ($values as [$is, $expected]) {
        if ($is === null || abs($is - $expected) > 0.001) {
            $wrong++;
            cli_writeln("$row->username: " . ($is ?? 'nothing') . " instead of $expected");
            break;
        }
    }
}
cli_writeln(count($rows) . " students compared, $wrong different");
$sql = "SELECT i.state, COUNT(*) AS number
          FROM {local_examreview_correctionitem} i
          JOIN {local_examreview_correction} c ON c.id = i.correctionid
         WHERE c.reviewid = ?
      GROUP BY i.state";
foreach ($DB->get_records_sql($sql, [$access->get_review()->get_id()]) as $row) {
    cli_writeln("$row->state: $row->number");
}
exit($wrong ? 1 : 0);
