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

namespace block_workplanner\form;

use block_workplanner\local\period_grid;
use block_workplanner\local\planner;
use block_workplanner\local\timetable_store;

/**
 * Form in a modal window where users enter their own timetable.
 *
 * Each lesson period from Monday to Friday gets one of the user's planner courses or none.
 * The timetable belongs to the user context and needs the capability to plan.
 *
 * @package    block_workplanner
 * @copyright  2026 Moodle in Niedersachsen e. V.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class timetable extends \core_form\dynamic_form {
    /**
     * Defines one section per school day with a course selection per lesson period.
     *
     * @return void
     */
    protected function definition() {
        global $USER;

        $mform = $this->_form;
        $grid = period_grid::from_config();
        $options = [0 => get_string('nocourse', 'block_workplanner')]
            + (new planner((int) $USER->id, time()))->get_course_options();

        $mform->addElement('static', 'timetableintro', '', get_string('timetableintro', 'block_workplanner'));
        foreach (period_grid::SCHOOLDAYS as $weekday) {
            $mform->addElement('header', 'weekday' . $weekday, self::weekday_name($weekday));
            $mform->setExpanded('weekday' . $weekday, $weekday === (int) userdate(time(), '%u'));
            foreach ($grid->get_numbers() as $period) {
                $name = 'slot[' . $weekday . '][' . $period . ']';
                $label = get_string('periodname', 'block_workplanner', $period) . ' (' . $grid->get_timetext($period) . ')';
                $mform->addElement('select', $name, $label, $options);
                $mform->setType($name, PARAM_INT);
            }
        }
    }

    /**
     * Returns the name of an ISO weekday in the user's language.
     *
     * @param int $weekday 1 = Monday to 7 = Sunday.
     * @return string
     */
    private static function weekday_name(int $weekday): string {
        $names = [1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday', 5 => 'friday'];
        return get_string($names[$weekday], 'calendar');
    }

    /**
     * The timetable belongs to the current user.
     *
     * @return \context
     */
    protected function get_context_for_dynamic_submission(): \context {
        global $USER;
        return \context_user::instance($USER->id);
    }

    /**
     * Only users who may plan can change their timetable.
     *
     * @return void
     * @throws \required_capability_exception
     */
    protected function check_access_for_dynamic_submission(): void {
        require_capability('block/workplanner:plan', $this->get_context_for_dynamic_submission());
    }

    /**
     * Saves the timetable. Courses outside the user's planner and unknown periods are left out.
     *
     * @return null
     */
    public function process_dynamic_submission() {
        global $USER;

        $data = $this->get_data();
        $courses = array_keys((new planner((int) $USER->id, time()))->get_course_options());
        timetable_store::save((int) $USER->id, (array) ($data->slot ?? []), $courses, period_grid::from_config());
        return null;
    }

    /**
     * Loads the saved timetable into the form.
     *
     * @return void
     */
    public function set_data_for_dynamic_submission(): void {
        global $USER;
        $this->set_data(['slot' => timetable_store::get_for_user((int) $USER->id)]);
    }

    /**
     * The form is opened on the dashboard.
     *
     * @return \moodle_url
     */
    protected function get_page_url_for_dynamic_submission(): \moodle_url {
        return new \moodle_url('/my/');
    }
}
