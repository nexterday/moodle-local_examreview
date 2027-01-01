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
 * Own dates of people and groups.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Lists, saves and deletes own dates.
 */
final class window_service {
    /**
     * Own dates the present person may see.
     *
     * @param access $access the quiz and its review
     * @return \stdClass[] rows with the name of the person or group
     */
    public static function get_list(access $access): array {
        global $DB;
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        [$people, $params] = $access->get_people_sql('w.userid');
        $groups = $access->get_groups();
        $groupsql = '1 = 1';
        if ($groups !== null) {
            [$in, $more] = $DB->get_in_or_equal($groups ?: [0], SQL_PARAMS_NAMED, 'own');
            [$groupsql, $params] = ["w.groupid $in", $params + $more];
        }
        return $DB->get_records_sql(
            "SELECT w.*, g.name AS groupname, $names
               FROM {local_examreview_window} w
          LEFT JOIN {user} u ON u.id = w.userid
          LEFT JOIN {groups} g ON g.id = w.groupid
              WHERE w.reviewid = :review AND ((w.userid IS NOT NULL AND $people) OR (w.groupid IS NOT NULL AND $groupsql))
           ORDER BY w.timeopen, w.id",
            $params + ['review' => $access->get_review()->get_id()]
        );
    }

    /**
     * People who can get own dates: everybody who takes part and whom the present person may see.
     *
     * @param access $access the quiz and its review
     * @return string[] person => name
     */
    public static function get_people(access $access): array {
        global $DB;
        [$enrolled, $params] = get_enrolled_sql($access->context(), 'local/examreview:review', 0, true);
        [$people, $more] = $access->get_people_sql('u.id');
        $names = \core_user\fields::for_name()->with_identity($access->context())->get_sql('u', false, '', '', false);
        $rows = $DB->get_records_sql(
            "SELECT u.id, $names->selects FROM {user} u $names->joins JOIN ($enrolled) e ON e.id = u.id
              WHERE $people ORDER BY u.lastname, u.firstname, u.id",
            $params + $more + $names->params
        );
        $identity = \core_user\fields::get_identity_fields($access->context());
        return array_map(function ($user) use ($identity) {
            $more = array_filter(array_map(fn($field) => (string) ($user->$field ?? ''), $identity));
            return fullname($user) . ($more ? ' (' . implode(', ', $more) . ')' : '');
        }, $rows);
    }

    /**
     * Groups that can get own dates.
     *
     * @param access $access the quiz and its review
     * @return string[] group => name, plain text
     */
    public static function get_groups(access $access): array {
        $own = $access->get_groups();
        $result = [];
        foreach (groups_get_all_groups($access->course->id, 0, 0, 'g.*', false, true) as $group) {
            if ($own === null || in_array((int) $group->id, $own, true)) {
                $result[$group->id] = util::name($group->name, $access->context());
            }
        }
        return $result;
    }

    /**
     * Saves own dates. Somebody who has own dates already gets the new ones instead.
     *
     * @param access $access the quiz and its review
     * @param \stdClass $data userid or groupid, timeopen, timeclose, timeobject, maxminutes, reason
     */
    public static function save(access $access, \stdClass $data): void {
        global $DB, $USER;
        $access->require('manage');
        $review = $access->get_review();
        $userid = (int) ($data->userid ?? 0);
        $groupid = $userid ? 0 : (int) ($data->groupid ?? 0);
        if ($userid ? !isset(self::get_people($access)[$userid]) : !isset(self::get_groups($access)[$groupid])) {
            throw new \moodle_exception('error_othergroup', 'local_examreview');
        }
        if ($review->is_final()) {
            throw new \moodle_exception('error_final', 'local_examreview');
        }
        if ($data->timeclose <= $data->timeopen) {
            throw new \moodle_exception('error_dateorder', 'local_examreview');
        }
        $who = $userid ? ['userid' => $userid] : ['groupid' => $groupid];
        $now = util::now();
        util::locked('window' . $review->get_id(), function () use ($DB, $USER, $review, $data, $who, $now) {
            $row = (object) ($who + [
                'reviewid' => $review->get_id(), 'timeopen' => (int) $data->timeopen, 'timeclose' => (int) $data->timeclose,
                'timeobject' => (int) ($data->timeobject ?? 0), 'maxminutes' => (int) ($data->maxminutes ?? 0),
                'reason' => \core_text::substr(util::clean_text((string) ($data->reason ?? ''), false), 0, 255),
                'usercreated' => (int) $USER->id, 'timemodified' => $now,
            ]);
            $old = $DB->get_field('local_examreview_window', 'id', ['reviewid' => $review->get_id()] + $who);
            if ($old) {
                $row->id = $old;
                $DB->update_record('local_examreview_window', $row);
            } else {
                $row->timecreated = $now;
                $DB->insert_record('local_examreview_window', $row);
            }
        });
        $dates = gmdate('Y-m-d\TH:i\Z', (int) $data->timeopen) . ' ' . gmdate('Y-m-d\TH:i\Z', (int) $data->timeclose);
        record::add($review, 'owndates', ['relateduserid' => $userid ?: null, 'detail' => $dates]);
        self::tell($access, $who);
    }

    /**
     * Deletes own dates, so that the general ones count again.
     *
     * @param access $access the quiz and its review
     * @param int $id row of local_examreview_window
     */
    public static function delete(access $access, int $id): void {
        global $DB;
        $access->require('manage');
        $review = $access->get_review();
        $row = self::get_list($access)[$id] ?? throw new \moodle_exception('error_othergroup', 'local_examreview');
        if ($review->is_final()) {
            throw new \moodle_exception('error_final', 'local_examreview');
        }
        $DB->delete_records('local_examreview_window', ['id' => $id]);
        record::add($review, 'owndatesdeleted', ['relateduserid' => $row->userid ?: null]);
        self::tell($access, $row->userid ? ['userid' => (int) $row->userid] : ['groupid' => (int) $row->groupid]);
    }

    /**
     * Tells the people concerned, once they know about the review at all.
     *
     * @param access $access the quiz and its review
     * @param array $who userid or groupid
     */
    private static function tell(access $access, array $who): void {
        if (!$access->get_review()->is_published() || !$access->get_review()->is_formal()) {
            return;
        }
        $people = isset($who['userid']) ? [$who['userid']] : array_keys(groups_get_members($who['groupid'], 'u.id'));
        foreach ($people as $userid) {
            notifier::queue($access->get_review(), 'owndates', ['userid' => (int) $userid]);
        }
    }
}
