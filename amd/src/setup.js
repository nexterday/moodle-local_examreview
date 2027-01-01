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
 * Presets and preview on the page where a review is set up.
 *
 * @module     local_examreview/setup
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getString} from 'core/str';

/**
 * The form field with a name. A checkbox comes with a hidden field of the same name.
 *
 * @param {HTMLFormElement} form the form
 * @param {string} name name of the setting
 * @return {HTMLElement|null}
 */
const getField = (form, name) => form.querySelector(`[type="checkbox"][name="${name}"], select[name="${name}"], `
    + `[type="text"][name="${name}"]`);

/**
 * Present value of a setting.
 *
 * @param {HTMLFormElement} form the form
 * @param {string} name name of the setting
 * @return {string}
 */
const getValue = (form, name) => {
    const field = getField(form, name);
    if (!field) {
        return '';
    }
    if (field.type === 'checkbox') {
        return field.checked ? '1' : '';
    }
    return field.value;
};

/**
 * Shows in the preview what the settings allow.
 *
 * @param {HTMLFormElement} form the form
 * @param {HTMLElement} page the page
 */
const updatePreview = (form, page) => {
    page.querySelectorAll('[data-show]').forEach((part) => {
        const [name, wanted] = part.dataset.show.split('=');
        const value = getValue(form, name);
        part.hidden = wanted ? value !== wanted : !value || value === '0';
    });
};

/** Parts of the form that only a formal review has. */
const FORMAL = ['dateshdr', 'displayhdr', 'roomhdr', 'objecthdr', 'decidehdr'];

/**
 * Shows the parts that belong to the chosen kind of review.
 *
 * @param {HTMLFormElement} form the form
 * @param {HTMLElement} page the page
 */
const updateMode = (form, page) => {
    const learning = (getValue(form, 'mode') || page.dataset.mode) === 'learning';
    const toggle = (part, hidden) => {
        if (part) {
            part.hidden = hidden;
        }
    };
    FORMAL.forEach((name) => toggle(form.querySelector(`#id_${name}`), learning));
    toggle(form.querySelector('#id_practicehdr'), !learning);
    page.querySelectorAll('[data-region="examreview-formal"]').forEach((part) => toggle(part, learning));
};

/**
 * Fills the form with a preset. Nothing is saved yet.
 *
 * @param {HTMLFormElement} form the form
 * @param {object} values setting => value
 */
const applyPreset = (form, values) => {
    Object.entries(values).forEach(([name, value]) => {
        const field = getField(form, name);
        if (!field) {
            return;
        }
        if (field.type === 'checkbox') {
            field.checked = Boolean(Number(value));
        } else {
            field.value = value;
        }
        field.dispatchEvent(new Event('change', {bubbles: true}));
    });
};

/**
 * Starts the page.
 */
export const init = () => {
    const page = document.querySelector('[data-region="examreview-setup"]');
    const form = page?.querySelector('form.examreview-form, form.mform');
    if (!form) {
        return;
    }
    form.addEventListener('change', () => {
        updatePreview(form, page);
        updateMode(form, page);
    });
    page.querySelectorAll('[data-preset]').forEach((button) => button.addEventListener('click', async(event) => {
        event.preventDefault();
        applyPreset(form, JSON.parse(button.dataset.preset));
        updatePreview(form, page);
        page.querySelectorAll('[data-preset]').forEach((other) => {
            other.classList.toggle('examreview-preset-active', other === button);
        });
        const name = button.querySelector('strong').textContent;
        page.querySelector('[data-region="examreview-presetnote"]').textContent =
            await getString('presetused', 'local_examreview', name);
    }));
    updatePreview(form, page);
    updateMode(form, page);
};
