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

namespace block_workplanner\local;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the lesson periods of the school.
 *
 * @package    block_workplanner
 * @copyright  2026 Moodle in Niedersachsen e. V.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(period_grid::class)]
#[CoversClass(\block_workplanner\admin\setting_periods::class)]
final class period_grid_test extends \advanced_testcase {
    /**
     * Valid lines become periods; blank lines are ignored.
     *
     * @return void
     */
    public function test_parse_valid_lines(): void {
        $result = period_grid::parse("2 | 08:45 | 09:30\n\n1|7:55|08:40\n");

        $this->assertSame([], $result['errors']);
        $this->assertSame([2 => ['start' => 525, 'end' => 570], 1 => ['start' => 475, 'end' => 520]], $result['periods']);
    }

    /**
     * Wrong lines are reported with their line number and reason.
     *
     * @return void
     */
    public function test_parse_reports_errors(): void {
        $result = period_grid::parse("1 | 08:00 | 08:45\nfirst lesson\n2 | 09:00 | 08:00\n1 | 10:00 | 10:45\n3 | 25:00 | 26:00");

        $this->assertSame([2 => 'periodformat', 3 => 'periodtimes', 4 => 'periodduplicate', 5 => 'periodtimes'], $result['errors']);
        $this->assertSame([1], array_keys($result['periods']));
    }

    /**
     * The grid finds the period of a time of day and tells when a period has ended.
     *
     * @return void
     */
    public function test_find_and_end(): void {
        $this->resetAfterTest();
        set_config('periods', "1 | 08:00 | 08:45\n2 | 08:45 | 09:30\n3 | 09:50 | 10:35", 'block_workplanner');
        $grid = period_grid::from_config();

        $this->assertSame([1, 2, 3], $grid->get_numbers());
        $this->assertSame(1, $grid->find(8 * 60));
        $this->assertSame(2, $grid->find(8 * 60 + 45));
        $this->assertSame(0, $grid->find(9 * 60 + 40));
        $this->assertSame(0, $grid->find(23 * 60 + 59));
        $this->assertTrue($grid->has_ended(1, 9 * 60));
        $this->assertFalse($grid->has_ended(3, 9 * 60));
        $this->assertSame('09:50–10:35', $grid->get_timetext(3));
    }

    /**
     * Without a setting the default periods apply; an empty setting switches periods off.
     *
     * @return void
     */
    public function test_default_and_empty_setting(): void {
        $this->resetAfterTest();
        unset_config('periods', 'block_workplanner');
        $this->assertSame(range(1, 8), period_grid::from_config()->get_numbers());

        set_config('periods', '', 'block_workplanner');
        $this->assertSame([], period_grid::from_config()->get_numbers());
    }

    /**
     * The admin setting saves only valid periods and names the first wrong line.
     *
     * @return void
     */
    public function test_admin_setting_validation(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $setting = new \block_workplanner\admin\setting_periods('block_workplanner/periods', 'Periods', '', '');

        $this->assertTrue($setting->validate("1 | 08:00 | 08:45"));
        $expected = get_string('errorperiodtimes', 'block_workplanner', 2);
        $this->assertSame($expected, $setting->validate("1 | 08:00 | 08:45\n2 | 9 | 10"));
    }
}
