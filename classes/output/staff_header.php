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
 * Head of all pages for staff: where am I, how does it stand, what is next.
 *
 * @package    local_examreview
 * @copyright  2027 Nexterday {@link https://github.com/nexterday}
 * @author     Nexterday
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examreview\output;

use local_examreview\local\access;
use local_examreview\local\case_list;
use local_examreview\local\case_service;
use local_examreview\local\class_service;
use local_examreview\local\correction_service;
use local_examreview\local\desk_service;
use local_examreview\local\check;
use local_examreview\local\page;
use local_examreview\local\readiness;
use local_examreview\local\review;
use local_examreview\local\util;

/**
 * Tabs, state of the review and the next step.
 */
final class staff_header implements \core\output\renderable, \core\output\templatable {
    /**
     * Creates the head of a page.
     *
     * @param access $access the quiz and its review
     * @param string $active name of the present tab
     * @param check[]|null $checks results of the readiness check, when the page has them already
     */
    public function __construct(
        /** @var access the quiz and its review */
        private readonly access $access,
        /** @var string name of the present tab */
        private readonly string $active,
        /** @var check[]|null results of the readiness check */
        private readonly ?array $checks = null
    ) {
    }

    #[\Override]
    public function export_for_template(\core\output\renderer_base $output): array {
        $review = $this->access->review;
        $state = $review ? $review->get_state() : 'none';
        $tabs = $this->get_tabs();
        return [
            'tabs' => $tabs,
            'hastabs' => count($tabs) > 1,
            'state' => get_string('state_' . $state, 'local_examreview'),
            'stateclass' => $state,
            'dates' => $review ? $this->get_dates($review) : '',
            'next' => $this->get_next($review, $state),
        ];
    }

    /**
     * The first page of a review the present person can open.
     *
     * @param access $access the quiz and its review
     * @return \moodle_url|null
     */
    public static function get_first_url(access $access): ?\moodle_url {
        $tabs = (new self($access, ''))->get_tabs();
        return $tabs ? new \moodle_url($tabs[0]['url']) : null;
    }

    /**
     * The pages the present person can open.
     *
     * @return array[]
     */
    private function get_tabs(): array {
        $review = $this->access->review;
        $pages = ['setup' => ['manage']];
        if (!$review || $review->is_formal()) {
            $pages['windows'] = ['manage'];
        }
        $room = $review && ($review->is_on('usecode') || $review->is_on('usebooking') || $review->is_on('maxminutes'));
        if ($room && $review->is_formal()) {
            $pages['room'] = ['manage', 'supervise'];
        }
        if ($review && $review->is_formal() && $review->is_published()) {
            $pages['desk'] = ['viewcases'];
            if (correction_service::can($this->access)) {
                $pages['correct'] = ['correctall'];
            }
        }
        if ($review && !$review->is_formal() && $review->is_published()) {
            $pages['classview'] = ['viewcases'];
        }
        if ($review && $review->is_formal() && $review->is_published()) {
            $pages['record'] = ['viewlog'];
        }
        $tabs = [];
        foreach ($pages as $script => $rights) {
            $can = array_filter($rights, fn($right) => $this->access->can($right));
            if ($can && ($script === 'setup' || $review)) {
                $tabs[] = [
                    'name' => get_string('tab_' . $script, 'local_examreview'),
                    'url' => page::url($this->access, $script)->out(false),
                    'active' => $script === $this->active,
                ];
            }
        }
        return $tabs;
    }

    /**
     * Dates in one line.
     *
     * @param review $review the review
     * @return string
     */
    private function get_dates(review $review): string {
        if (!$review->is_formal() || !$review->get_int('timeopen')) {
            return '';
        }
        return util::span($review->get_int('timeopen'), $review->get_int('timeclose'));
    }

    /**
     * What waits at the desk.
     *
     * @param review $review the review
     * @param string $state its state
     * @return array|null text, url
     */
    private function get_work(review $review, string $state): ?array {
        if (!$this->access->can('viewcases') || in_array($state, [review::PUBLISHED, review::FINAL])) {
            return null;
        }
        $desk = $this->active === 'desk' ? '' : page::url($this->access, 'desk')->out(false);
        $open = case_list::count($this->access, case_list::OPEN);
        if ($open) {
            return ['text' => get_string('next_cases', 'local_examreview', $open), 'url' => $desk];
        }
        $held = case_list::count($this->access, [case_service::DECIDED]);
        if ($held) {
            return ['text' => get_string('next_release', 'local_examreview', $held), 'url' => $desk];
        }
        $finish = $state === review::DECIDING && $this->access->can('manage') && !desk_service::count_unsettled($review);
        return $finish ? ['text' => get_string('next_finish', 'local_examreview'), 'url' => $desk] : null;
    }

    /**
     * The next step, as a sentence and, where there is something to do, a link.
     *
     * @param review|null $review the review
     * @param string $state its state
     * @return array text, url
     */
    private function get_next(?review $review, string $state): array {
        $form = ($this->active === 'setup' ? '' : page::url($this->access, 'setup')->out(false)) . '#examreview-form';
        if (!$review) {
            return ['text' => get_string('next_none', 'local_examreview'), 'url' => $form];
        }
        $check = ($this->active === 'setup' ? '' : page::url($this->access, 'setup')->out(false)) . '#examreview-check';
        $running = $review->is_formal() && $review->is_published() && !$review->is_final();
        if ($running && readiness::is_door_open($this->access->quiz)) {
            return ['text' => get_string('next_door', 'local_examreview'), 'url' => $check, 'urgent' => true];
        }
        if ($state === review::DRAFT) {
            $checks = $this->checks ?? (new readiness($this->access))->get_checks();
            $blocks = readiness::count_blocks($checks);
            $name = $blocks ? 'next_fix' : 'next_publish';
            return ['text' => get_string($name, 'local_examreview', $blocks), 'url' => $check];
        }
        $work = $review->is_formal() ? $this->get_work($review, $state) : null;
        if ($work) {
            return $work;
        }
        if (!$review->is_formal() && $this->access->can('viewcases') && $waiting = class_service::count_waiting($this->access)) {
            $url = $this->active === 'classview' ? '' : page::url($this->access, 'classview')->out(false);
            return ['text' => get_string('next_questions', 'local_examreview', $waiting), 'url' => $url];
        }
        $name = $review->is_formal() ? 'next_' . $state : 'next_learning';
        return ['text' => get_string($name, 'local_examreview', util::date($review->get_int('timeopen'))), 'url' => ''];
    }
}
