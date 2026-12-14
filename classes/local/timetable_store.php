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

use block_workplanner\event\timetable_updated;

/**
 * Reads and saves a user's own timetable: which course takes place in which lesson period.
 *
 * The timetable only helps the user plan; it changes nothing in the courses.
 *
 * @package    block_workplanner
 * @copyright  2026 Moodle in Niedersachsen e. V.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class timetable_store {
    /** @var string Database table of the timetables. */
    private const TABLE = 'block_workplanner_timetable';

    /**
     * Returns the timetable of a user.
     *
     * @param int $userid
     * @return array Course ids as [weekday][period] => courseid.
     */
    public static function get_for_user(int $userid): array {
        global $DB;

        $timetable = [];
        foreach ($DB->get_records(self::TABLE, ['userid' => $userid], '', 'id, weekday, lessonperiod, courseid') as $slot) {
            $timetable[(int) $slot->weekday][(int) $slot->lessonperiod] = (int) $slot->courseid;
        }
        return $timetable;
    }

    /**
     * Replaces the timetable of a user.
     *
     * Slots with a course id of 0, an unknown period, a day other than Monday to Friday or
     * a course outside the allowed ones are left out.
     *
     * @param int $userid
     * @param array $timetable Course ids as [weekday][period] => courseid.
     * @param int[] $allowedcourses Courses the user may enter, the courses of their planner.
     * @param period_grid $grid Lesson periods of the school.
     * @return void
     */
    public static function save(int $userid, array $timetable, array $allowedcourses, period_grid $grid): void {
        global $DB;

        $now = time();
        $records = [];
        foreach ($timetable as $weekday => $periods) {
            if (!in_array((int) $weekday, period_grid::SCHOOLDAYS, true) || !is_array($periods)) {
                continue;
            }
            foreach ($periods as $period => $courseid) {
                if ((int) $courseid > 0 && $grid->has((int) $period) && in_array((int) $courseid, $allowedcourses, true)) {
                    $records[] = (object) [
                        'userid' => $userid,
                        'weekday' => (int) $weekday,
                        'lessonperiod' => (int) $period,
                        'courseid' => (int) $courseid,
                        'timemodified' => $now,
                    ];
                }
            }
        }

        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records(self::TABLE, ['userid' => $userid]);
        if ($records) {
            $DB->insert_records(self::TABLE, $records);
        }
        $transaction->allow_commit();

        timetable_updated::create([
            'context' => \context_user::instance($userid),
            'relateduserid' => $userid,
            'other' => ['slots' => count($records)],
        ])->trigger();
    }
}
