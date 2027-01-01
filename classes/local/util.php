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
 * Small helpers shared by all parts of the plugin.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\local;

/**
 * Time, locks and texts.
 */
final class util {
    /** @var int Longest text a person can write, in characters. */
    public const MAX_TEXT = 5000;

    /**
     * The present time. Tests replace the clock.
     *
     * @return int
     */
    public static function now(): int {
        return \core\di::get(\core\clock::class)->time();
    }

    /**
     * Runs something while nobody else can run it for the same thing.
     *
     * The lock ends after the work, and that includes the commit of its transaction. Released earlier, the next
     * request would still read the old rows.
     *
     * @param string $key what is locked, for example "case12"
     * @param callable $work the work
     * @return mixed what the work returns
     */
    public static function locked(string $key, callable $work): mixed {
        $lock = \core\lock\lock_config::get_lock_factory('local_examreview')->get_lock($key, 15);
        if (!$lock) {
            throw new \moodle_exception('error_busy', 'local_examreview');
        }
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /**
     * Counts what the present person does and stops when it is too much. Ten minutes are one round.
     *
     * @param string $what short name, only letters
     * @param int $most how often it is allowed in ten minutes
     */
    public static function limit(string $what, int $most): void {
        global $USER;
        $cache = \core_cache\cache::make('local_examreview', 'counters');
        $key = $what . $USER->id . 'm' . intdiv(self::now(), 10 * MINSECS);
        $count = (int) $cache->get($key);
        if ($count >= $most) {
            throw new \moodle_exception('error_toooften', 'local_examreview');
        }
        $cache->set($key, $count + 1);
    }

    /**
     * Runs something in a transaction and takes everything back when it fails.
     *
     * @param callable $work the work
     * @return mixed what the work returns
     */
    public static function transaction(callable $work): mixed {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = $work();
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $e) {
            if (!$transaction->is_disposed()) {
                $transaction->rollback($e);
            }
            throw $e;
        }
    }

    /**
     * Prepares a text that somebody has written. It stays plain text and is escaped wherever it is shown.
     *
     * @param string $text the text as sent
     * @param bool $required whether an empty text is refused
     * @return string
     */
    public static function clean_text(string $text, bool $required = true): string {
        $text = trim(str_replace(["\r\n", "\r"], "\n", fix_utf8($text)));
        // Control characters would make a backup file that cannot be restored.
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        if ($required && $text === '') {
            throw new \moodle_exception('error_textmissing', 'local_examreview');
        }
        if (\core_text::strlen($text) > self::MAX_TEXT) {
            throw new \moodle_exception('error_textlong', 'local_examreview', '', self::MAX_TEXT);
        }
        return $text;
    }

    /**
     * Plain text as HTML with its line breaks.
     *
     * @param string|null $text the text
     * @return string
     */
    public static function text_html(?string $text): string {
        return nl2br(s((string) $text), false);
    }

    /**
     * A mark without needless zeros.
     *
     * @param float|null $mark the mark
     * @param int $decimals most decimals to show
     * @return string
     */
    public static function mark(?float $mark, int $decimals = 2): string {
        return $mark === null ? '-' : format_float(round(round($mark, 7), $decimals), $decimals, true, true);
    }

    /**
     * A mark for the record and for scripts, always with a point.
     *
     * @param float|string|null $mark the mark
     * @return string
     */
    public static function plain_mark(float|string|null $mark): string {
        return $mark === null ? '-' : (string) round((float) $mark, 5);
    }

    /**
     * A date in full, with the time zone when the reader lives in another one than the site.
     *
     * @param int $time the time
     * @return string
     */
    public static function date(int $time): string {
        return $time ? self::plain_date($time) . self::zone() : self::plain_date($time);
    }

    /**
     * Two dates as "from ... to ...", with the time zone once.
     *
     * @param int $open the first
     * @param int $close the second
     * @return string
     */
    public static function span(int $open, int $close): string {
        $sameday = $open && $close && userdate($open, '%Y%m%d') === userdate($close, '%Y%m%d');
        $dates = (object) [
            'open' => self::plain_date($open),
            'close' => $sameday ? userdate($close, get_string('strftimetime', 'langconfig')) : self::plain_date($close),
        ];
        return get_string('fromto', 'local_examreview', $dates) . self::zone();
    }

    /**
     * A date in full.
     *
     * @param int $time the time
     * @return string
     */
    private static function plain_date(int $time): string {
        return $time ? userdate($time, get_string('strftimedaydatetime', 'langconfig')) : get_string('nodate', 'local_examreview');
    }

    /**
     * Time zone of the reader in brackets, when it is not the one of the site.
     *
     * @return string
     */
    private static function zone(): string {
        $zone = \core_date::get_user_timezone();
        if ($zone !== \core_date::get_server_timezone()) {
            return ' (' . \core_date::get_localised_timezone($zone) . ')';
        }
        return '';
    }

    /**
     * Name of a quiz or course as plain text. The output escapes it, once.
     *
     * @param string $name the stored name
     * @param \context $context where it belongs
     * @return string
     */
    public static function name(string $name, \context $context): string {
        return format_string($name, true, ['context' => $context, 'escape' => false]);
    }
}
