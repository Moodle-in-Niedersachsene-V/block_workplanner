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

namespace block_workplanner\event;

/**
 * Raised when a user saves their own timetable in the work planner.
 *
 * Expected data in "other":
 * - int slots: number of lesson periods with a course after saving.
 *
 * @package    block_workplanner
 * @copyright  2026 Moodle in Niedersachsen e. V.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class timetable_updated extends \core\event\base {
    /**
     * Sets the basic properties of the event.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventtimetableupdated', 'block_workplanner');
    }

    /**
     * Returns a non-localised description for the logs.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' saved their work planner timetable " .
            "with '{$this->other['slots']}' lesson periods.";
    }

    /**
     * Returns the dashboard, where the planner is shown.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/my/');
    }

    /**
     * Checks that the event carries the data it needs.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['slots'])) {
            throw new \coding_exception("The 'slots' value must be set in other.");
        }
    }

    /**
     * Maps the ids in "other" for backup and restore of logs: there are none.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
