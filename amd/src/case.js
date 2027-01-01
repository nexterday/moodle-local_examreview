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
 * The page of one objection: takes the case, shows what a new mark changes, and sends the form once.
 *
 * @module     local_examreview/case
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {getString} from 'core/str';
import Pending from 'core/pending';

/** Milliseconds after which the case is taken again, well before it would be free for others. */
const AGAIN = 240000;

/** Milliseconds after which a server that does not answer counts as lost. */
const LIMIT = 10000;

/**
 * Takes the case, or says who works on it.
 *
 * @param {HTMLElement} page the page
 */
const hold = async(page) => {
    const pending = new Pending('local_examreview/case:hold');
    try {
        // An ended login must not replace the page while somebody writes, so errors stay here.
        const answer = await Ajax.call([{
            methodname: 'local_examreview_hold_case',
            args: {cmid: Number(page.dataset.cmid), caseid: Number(page.dataset.case)},
        }], true, true, true, LIMIT)[0];
        const note = page.querySelector('[data-region="examreview-holder"]');
        note.hidden = answer.holder === '';
        if (answer.holder) {
            page.querySelector('[data-region="examreview-holdername"]').textContent =
                await getString('heldby', 'local_examreview', answer.holder);
            page.querySelectorAll('[data-region="examreview-decide"] [type="submit"]').forEach((button) => {
                button.disabled = true;
            });
        }
    } catch {
        // The server checks again when the form is sent, and says what is wrong then.
    } finally {
        pending.resolve();
    }
};

/**
 * Reads a number the way people type it.
 *
 * @param {string} text the text
 * @return {number} NaN when it is none
 */
const toNumber = (text) => (text.trim() === '' ? NaN : Number(text.trim().replace(',', '.')));

/**
 * Shows mark, total and grade after the decision.
 *
 * @param {HTMLFormElement} form the form
 */
const updateChange = (form) => {
    const box = form.querySelector('[data-region="examreview-mark"]');
    if (!box) {
        return;
    }
    const outcome = form.querySelector('[name="outcome"]:checked')?.value;
    const field = form.elements.mark;
    box.querySelector('[data-region="examreview-newmark"]').hidden = outcome === 'reject';
    field.required = outcome !== 'reject';
    const mark = toNumber(field.value);
    const inside = mark >= Number(box.dataset.lowest) - 0.00001 && mark <= Number(box.dataset.highest) + 0.00001;
    const wrong = field.value.trim() !== '' && !inside;
    field.classList.toggle('is-invalid', wrong);
    const show = outcome && outcome !== 'reject' && inside;
    const sum = Number(box.dataset.sum) - Number(box.dataset.before || 0) + mark;
    const values = {mark, sum, grade: sum * Number(box.dataset.scale)};
    const comma = (1.5).toLocaleString(document.documentElement.lang).includes(',');
    Object.entries(values).forEach(([name, value]) => {
        const place = box.querySelector(`[data-region="examreview-after${name}"]`);
        if (place) {
            const text = String(Number(value.toFixed(name === 'mark' ? 5 : Number(box.dataset.decimals))));
            place.textContent = show ? ` \u2192 ${comma ? text.replace('.', ',') : text}` : '';
        }
    });
};

/**
 * Starts the form of a decision.
 *
 * @param {HTMLFormElement} form the form
 */
const startForm = (form) => {
    const field = form.elements.mark;
    const full = form.querySelector('[data-region="examreview-mark"]')?.dataset.highest;
    let sending = false;
    let changed = false;
    form.addEventListener('input', () => {
        changed = true;
        updateChange(form);
    });
    form.addEventListener('change', (event) => {
        // Nearly every objection that is upheld gets full marks.
        if (event.target.name === 'outcome' && event.target.value === 'uphold' && field && field.value.trim() === '') {
            field.value = full;
        }
        updateChange(form);
    });
    form.querySelector('[data-action="examreview-full"]')?.addEventListener('click', () => {
        field.value = full;
        updateChange(form);
    });
    form.querySelector('[data-region="examreview-replies"]')?.addEventListener('change', (event) => {
        const text = form.elements.reason;
        if (event.target.value) {
            text.value = text.value.trim() === '' ? event.target.value : `${text.value.trim()}\n${event.target.value}`;
            event.target.value = '';
            text.focus();
        }
    });
    form.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            form.requestSubmit(form.querySelector('[name="next"]'));
        }
    });
    form.addEventListener('submit', (event) => {
        if (sending) {
            event.preventDefault();
        }
        sending = true;
    });
    window.addEventListener('beforeunload', (event) => {
        if (changed && !sending) {
            event.preventDefault();
        }
    });
    window.addEventListener('pageshow', (event) => {
        // Back from the next page: the browser shows the old form as it was.
        if (event.persisted) {
            sending = false;
        }
    });
    updateChange(form);
};

/**
 * Starts the page.
 */
export const init = () => {
    const page = document.querySelector('[data-region="examreview-case"]');
    const form = page.querySelector('[data-region="examreview-decide"]');
    if (form) {
        startForm(form);
    }
    if (page.dataset.hold && form) {
        hold(page);
        setInterval(() => hold(page), AGAIN);
    }
};
