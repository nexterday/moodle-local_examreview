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
 * Texts of the plugin in English.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['cachedef_counters'] = 'Counters that limit wrong codes and saved drafts';
$string['error_busy'] = 'Somebody else is working on this at the moment. Try again in a few seconds.';
$string['error_changed'] = 'Somebody has changed this since you opened the page. Nothing was saved. Reload the page and look at the new state first.';
$string['error_final'] = 'This review is final. Nothing can be changed any more.';
$string['error_textlong'] = 'The text is too long. At most {$a} characters are possible.';
$string['error_textmissing'] = 'Write a text first.';
$string['event_case_decided'] = 'Objection decided';
$string['event_case_submitted'] = 'Objection sent';
$string['event_case_withdrawn'] = 'Objection withdrawn';
$string['event_correction_applied'] = 'Question corrected for everybody';
$string['event_correction_reverted'] = 'Correction of a question taken back';
$string['event_decision_released'] = 'Decision released';
$string['event_exam_viewed'] = 'Marked exam viewed';
$string['event_mark_changed'] = 'Mark changed after a review';
$string['event_review_published'] = 'Exam review published';
$string['examreview:answer'] = 'Recommend decisions on objections';
$string['examreview:correctall'] = 'Correct a question for everybody';
$string['examreview:decide'] = 'Decide on objections and change marks';
$string['examreview:manage'] = 'Set up and publish an exam review';
$string['examreview:overview'] = 'See all exam reviews of a category';
$string['examreview:review'] = 'Look at the own marked exam';
$string['examreview:supervise'] = 'Show and renew the room code';
$string['examreview:viewcases'] = 'See objections of students';
$string['examreview:viewlog'] = 'See and export the record of an exam review';
$string['messageprovider:caseupdate'] = 'News about your objections';
$string['messageprovider:reviewinfo'] = 'Dates of exam reviews';
$string['messageprovider:staffcases'] = 'New and overdue objections';
$string['nodate'] = 'No date';
$string['pluginname'] = 'Exam review';
$string['setting_allowlower'] = 'Marks may go down';
$string['setting_allowlower_desc'] = 'Off: a decision can keep or raise a mark, never lower it. On: each review can allow it. A second person then has to confirm the lower mark, and the student is told before it counts.';
$string['setting_enabled'] = 'Exam reviews allowed';
$string['setting_enabled_desc'] = 'Teachers can set up an exam review in the settings of a quiz. When this is off, all pages of the plugin are closed and nothing is deleted.';
$string['setting_maxcases'] = 'Objections per attempt';
$string['setting_maxcases_desc'] = 'The most questions of one attempt a student can object to.';
$string['setting_mingroup'] = 'Smallest group in statistics';
$string['setting_mingroup_desc'] = 'Teachers see counts of learning notes only when at least this many students have taken part.';
$string['setting_overduedays'] = 'Days until an objection is overdue';
$string['setting_overduedays_desc'] = 'Staff get a message about objections that have waited longer. 0 turns this off.';
$string['setting_retentionformal'] = 'Months to keep formal reviews';
$string['setting_retentionformal_desc'] = 'Counted from the end of the review. Cases, decisions and the record are deleted afterwards; the marks stay. 0 keeps them for ever.';
$string['setting_retentionlearning'] = 'Months to keep learning reviews';
$string['setting_retentionlearning_desc'] = 'Counted from the last change of a student. Notes, second tries and questions are deleted afterwards. 0 keeps them for ever.';
