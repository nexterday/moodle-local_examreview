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
 * Keeps an objection while it is written, and says honestly when that did not work.
 *
 * @module     local_examreview/objection
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {getString} from 'core/str';
import Pending from 'core/pending';

/** Milliseconds after the last key before the text is saved. */
const PAUSE = 1500;

/** Milliseconds after which a server that does not answer counts as lost. */
const LIMIT = 10000;

/** Milliseconds until the next try after a lost connection. */
const AGAIN = 15000;

/** Errors that mean that the login has ended. */
const ENDED = ['servicerequireslogin', 'requireloginerror', 'invalidsesskey'];

/**
 * The form of one objection.
 */
class Objection {
    /**
     * Starts to watch a form.
     *
     * @param {HTMLFormElement} form the form
     * @param {DOMStringMap} ids course module, attempt and question
     */
    constructor(form, ids) {
        this.form = form;
        this.ids = {...ids};
        // What the server has sent, not what is in the fields: somebody may have typed before this script was loaded.
        const reasons = [...form.elements].filter((field) => field.name === 'reason' && field.defaultChecked);
        this.saved = {reason: reasons[0]?.value ?? '', text: form.elements.text.defaultValue};
        this.timer = null;
        this.running = null;
        this.sending = false;
        /** Whether the note below the text says that there is no connection. */
        this.offline = false;
        form.addEventListener('input', () => this.plan());
        form.addEventListener('change', () => this.plan());
        form.addEventListener('submit', (event) => this.submit(event));
        window.addEventListener('beforeunload', (event) => {
            if (!this.sending && this.isChanged()) {
                event.preventDefault();
            }
        });
        if (this.isChanged()) {
            this.plan();
        }
    }

    /**
     * What is in the form now.
     *
     * @return {{reason: string, text: string}}
     */
    getValues() {
        return {
            reason: this.form.querySelector('[name="reason"]:checked')?.value ?? '',
            text: this.form.elements.text.value,
        };
    }

    /**
     * Whether something is not saved yet.
     *
     * @return {boolean}
     */
    isChanged() {
        const now = this.getValues();
        return now.reason !== this.saved.reason || now.text !== this.saved.text;
    }

    /**
     * Saves after a pause in typing.
     */
    plan() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.save(), PAUSE);
    }

    /**
     * Saves the text, one request at a time.
     *
     * @return {Promise<boolean>} whether the server has it
     */
    async save() {
        clearTimeout(this.timer);
        if (this.running) {
            await this.running;
        }
        if (!this.isChanged() && !this.offline) {
            return true;
        }
        this.running = this.request();
        const good = await this.running;
        this.running = null;
        return good;
    }

    /**
     * One request to the server.
     *
     * @return {Promise<boolean>} whether the server has the text
     */
    async request() {
        const pending = new Pending('local_examreview/objection:save');
        const values = this.getValues();
        const revision = this.form.elements.revision;
        try {
            // Without the fourth argument an ended login would replace the page, and the text with it. The second call
            // keeps the login alive instead.
            const [answer] = await Promise.all(Ajax.call([{
                methodname: 'local_examreview_save_draft',
                args: {
                    cmid: Number(this.ids.cmid), attemptid: Number(this.ids.attempt), slot: Number(this.ids.slot),
                    revision: Number(revision.value), ...values,
                },
            }, {methodname: 'core_session_touch', args: {}}], true, true, true, LIMIT));
            revision.value = answer.revision;
            this.saved = values;
            this.offline = false;
            await this.tell(answer.revision ? 'object_kepttime' : '', answer.time);
            return true;
        } catch (error) {
            let key = 'object_offline';
            if (ENDED.includes(error.errorcode)) {
                key = 'object_loggedout';
            } else if (error.errorcode) {
                await this.tell('object_refused', error.message, true);
                return false;
            }
            if (key === 'object_offline') {
                this.offline = true;
                this.timer = setTimeout(() => this.save(), AGAIN);
            }
            await this.tell(key, null, true);
            return false;
        } finally {
            pending.resolve();
        }
    }

    /**
     * Writes a note below the text.
     *
     * @param {string} key name of the text, empty for none
     * @param {string|null} value value for its placeholder
     * @param {boolean} bad whether something went wrong
     */
    async tell(key, value = null, bad = false) {
        const note = this.form.querySelector('[data-region="examreview-saved"]');
        note.textContent = key ? await getString(key, 'local_examreview', value) : '';
        note.classList.toggle('examreview-notsaved', bad);
        this.form.querySelector('[data-region="examreview-copy"]').hidden = !bad;
    }

    /**
     * Saves before the page is left, so that a lost connection cannot take the text with it.
     *
     * @param {SubmitEvent} event the event
     */
    async submit(event) {
        event.preventDefault();
        if (this.sending) {
            return;
        }
        this.sending = true;
        const button = this.form.querySelector('[type="submit"]');
        button.disabled = true;
        if (await this.probe()) {
            // Not form.requestSubmit(), which would come back to this function.
            HTMLFormElement.prototype.submit.call(this.form);
            return;
        }
        this.sending = false;
        button.disabled = false;
    }

    /**
     * Whether the server can be reached, also when the text was saved before.
     *
     * @return {Promise<boolean>}
     */
    async probe() {
        if (this.running) {
            await this.running;
        }
        clearTimeout(this.timer);
        return this.request();
    }
}

/**
 * Starts the form, if the page has one.
 */
export const init = () => {
    const panel = document.querySelector('[data-region="examreview-objection"]');
    const form = panel?.querySelector('[data-region="examreview-objectform"]');
    if (form) {
        new Objection(form, panel.dataset);
    }
};
