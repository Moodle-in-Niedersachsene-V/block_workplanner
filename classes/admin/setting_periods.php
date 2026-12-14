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

namespace block_workplanner\admin;

use block_workplanner\local\period_grid;

/**
 * Admin setting for the lesson periods of the school.
 *
 * A text area with one period per line ("1 | 07:55 | 08:40"). The value is saved only
 * when every line is valid; the error names the first wrong line.
 *
 * @package    block_workplanner
 * @copyright  2026 Moodle in Niedersachsen e. V.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_periods extends \admin_setting_configtextarea {
    /**
     * Checks the lesson periods.
     *
     * @param string $data Value entered by the administrator.
     * @return true|string True when valid, otherwise the error message.
     */
    public function validate($data) {
        $errors = period_grid::parse((string) $data)['errors'];
        if (!$errors) {
            return true;
        }
        $line = array_key_first($errors);
        return get_string('error' . $errors[$line], 'block_workplanner', $line);
    }
}
