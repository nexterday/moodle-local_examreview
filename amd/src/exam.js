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
 * Time left, and the list of questions on a small screen.
 *
 * @module     local_examreview/exam
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getString} from 'core/str';

/** How many seconds before the end the time is shown in another colour. */
const SOON = 300;

/**
 * Shows the time left and takes the exam off the screen when it is over. The server refuses the next request anyway.
 */
const startClock = () => {
    const clock = document.querySelector('[data-region="examreview-time"]');
    if (!clock) {
        return;
    }
    const text = clock.querySelector('[data-region="examreview-timetext"]');
    // The clock of the computer may be wrong, so only the time that passes is measured with it.
    const end = performance.now() + Number(clock.dataset.seconds) * 1000;
    let shown = '';
    const tick = async() => {
        const left = Math.max(0, Math.round((end - performance.now()) / 1000));
        if (left === 0) {
            const exam = document.querySelector('[data-region="examreview-exam"]');
            const end = document.querySelector('[data-region="examreview-timeup"]');
            // An objection somebody is writing has its own deadline and stays.
            const form = exam.querySelector('[data-region="examreview-objectform"]');
            if (form) {
                end.after(form.closest('[data-region="examreview-objection"]'));
            }
            exam.remove();
            end.hidden = false;
            return;
        }
        const days = Math.floor(left / 86400);
        const hours = Math.floor(left / 3600);
        const minutes = Math.ceil(left / 60);
        let [key, value] = ['left_minutes', minutes];
        if (days > 1) {
            [key, value] = ['left_days', days];
        } else if (hours > 1) {
            [key, value] = ['left_hours', hours];
        }
        if (shown !== key + value) {
            shown = key + value;
            text.textContent = await getString(key, 'local_examreview', value);
            clock.hidden = false;
        }
        clock.classList.toggle('examreview-time-soon', left <= SOON);
        setTimeout(tick, 1000);
    };
    tick();
};

/**
 * Starts the page.
 */
export const init = () => {
    startClock();
    // On a phone the list is one line. The present question has to be in sight.
    const list = document.querySelector('[data-region="examreview-questions"]');
    const active = list?.querySelector('[aria-current]');
    if (active) {
        list.scrollLeft = active.offsetLeft - list.clientWidth / 2;
        list.scrollTop = active.offsetTop - list.clientHeight / 2;
    }
};
