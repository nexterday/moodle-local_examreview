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
 * Networks, room code and time limit of a supervised review.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * What has to be true in a room: the right network, the code of the supervisor, and time left.
 *
 * The code opens the exam for one session of the browser. Somebody who types it in the room and then goes home with
 * another device has to enter it again there.
 */
final class room {
    /** @var string Characters of a code. Those that look alike on a board are left out. */
    private const LETTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** @var int Wrong codes in a quarter of an hour before further ones are refused. */
    private const TRIES = 10;

    /**
     * What speaks against showing the exam in this browser.
     *
     * @param access $access the quiz and its review
     * @param int $userid the student, always the present person
     * @return status|null null when nothing does
     */
    public static function get_status(access $access, int $userid): ?status {
        $review = $access->get_review();
        $limit = self::get_time_limit($access, $userid);
        if ($limit && util::now() > $limit) {
            return new status('timeup', $limit);
        }
        if (self::get_network($review) === null) {
            return new status('network', 0, (string) $review->record->place);
        }
        if ($review->is_on('usecode') && !self::get_code_time($review)) {
            return new status('code');
        }
        return null;
    }

    /**
     * The entry of the allowed networks that fits the present address.
     *
     * @param review $review the review
     * @return string|null empty when every network is allowed, null when none fits
     */
    public static function get_network(review $review): ?string {
        $networks = self::split_networks((string) $review->record->networks);
        if (!$networks) {
            return '';
        }
        foreach ($networks as $network) {
            if (address_in_subnet(getremoteaddr(), $network)) {
                return $network;
            }
        }
        return null;
    }

    /**
     * Single entries of the list of networks.
     *
     * @param string $text what staff have entered
     * @return string[]
     */
    public static function split_networks(string $text): array {
        return preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
    }

    /**
     * Whether an entry is an address, or a range of addresses.
     *
     * @param string $network the entry
     * @return bool
     */
    public static function is_network(string $network): bool {
        return \core\ip_utils::is_ip_address($network) || \core\ip_utils::is_ipv4_range($network)
            || \core\ip_utils::is_ipv6_range($network);
    }

    /**
     * When this browser session has entered the present code.
     *
     * @param review $review the review
     * @return int 0 when it has not, or when the code was renewed since
     */
    public static function get_code_time(review $review): int {
        global $SESSION;
        $entered = $SESSION->local_examreview_codes[$review->get_id()] ?? null;
        return $entered && $entered['code'] === self::get_mark($review) ? (int) $entered['time'] : 0;
    }

    /**
     * Value that changes with every new code. The code itself is not kept in the session.
     *
     * @param review $review the review
     * @return string
     */
    private static function get_mark(review $review): string {
        return hash('sha256', $review->get_int('codetime') . ' ' . $review->record->roomcode);
    }

    /**
     * Checks a code somebody has typed.
     *
     * @param access $access the quiz and its review
     * @param string $code the code as typed
     */
    public static function enter(access $access, string $code): void {
        global $SESSION, $USER;
        $review = $access->get_review();
        $cache = \core_cache\cache::make('local_examreview', 'counters');
        $key = 'code' . $review->get_id() . 'u' . $USER->id;
        $tries = (int) $cache->get($key);
        if ($tries >= self::TRIES) {
            throw new \moodle_exception('error_codetries', 'local_examreview');
        }
        $code = preg_replace('/[^A-Z0-9]/', '', \core_text::strtoupper($code));
        $right = (string) $review->record->roomcode;
        if ($right === '' || !hash_equals($right, $code)) {
            $cache->set($key, $tries + 1);
            throw new \moodle_exception('error_code', 'local_examreview');
        }
        $cache->delete($key);
        $SESSION->local_examreview_codes[$review->get_id()] = ['code' => self::get_mark($review), 'time' => util::now()];
        record::add($review, 'codeentered', ['relateduserid' => (int) $USER->id]);
    }

    /**
     * Makes a new code. Everybody has to enter it, also those who are looking at their exam now.
     *
     * @param access $access the quiz and its review
     * @return review
     */
    public static function renew(access $access): review {
        if (!$access->can('supervise')) {
            $access->require('manage');
        }
        $review = self::set_code($access->get_review());
        record::add($review, 'coderenewed');
        return $review;
    }

    /**
     * Gives a review its first code as soon as one is asked for.
     *
     * @param review $review the review
     * @return review
     */
    public static function ensure_code(review $review): review {
        return $review->is_on('usecode') && !$review->is_on('roomcode') ? self::set_code($review) : $review;
    }

    /**
     * Stores a new code.
     *
     * @param review $review the review
     * @return review
     */
    private static function set_code(review $review): review {
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
        }
        return review_repository::set($review, ['roomcode' => $code, 'codetime' => util::now()]);
    }

    /**
     * When the time to look at the exam is used up. It runs from the first look.
     *
     * @param access $access the quiz and its review
     * @param int $userid the student
     * @return int 0 without a limit
     */
    public static function get_time_limit(access $access, int $userid): int {
        global $DB;
        $minutes = $access->get_window($userid)->maxminutes;
        if (!$minutes) {
            return 0;
        }
        $find = ['reviewid' => $access->get_review()->get_id(), 'userid' => $userid];
        $first = (int) $DB->get_field('local_examreview_visit', 'MIN(timefirst)', $find);
        return ($first ?: util::now()) + $minutes * MINSECS;
    }
}
