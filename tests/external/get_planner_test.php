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

namespace block_workplanner\external;

use block_workplanner\local\plan_store;
use block_workplanner\local\period_grid;
use block_workplanner\local\planner;
use block_workplanner\local\timetable_store;
use core_external\external_api;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the external function get_planner.
 *
 * @package    block_workplanner
 * @copyright  2026 Moodle in Niedersachsen e. V.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(get_planner::class)]
#[CoversClass(planner::class)]
final class get_planner_test extends \advanced_testcase {
    /**
     * Returns the course module ids of a list of cards.
     *
     * @param array $cards
     * @return int[]
     */
    private function cmids(array $cards): array {
        return array_map(fn(array $card): int => $card['cmid'], $cards);
    }

    /**
     * An assignment with a due date is a dated task, a page without one is free material.
     *
     * @return void
     */
    public function test_tasks_are_sorted_into_dated_and_free(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $assign = $generator->create_module('assign', ['course' => $course->id, 'duedate' => time() + DAYSECS]);
        $page = $generator->create_module('page', ['course' => $course->id]);
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0));

        $dated = array_merge(...array_map(fn(array $group): array => $this->cmids($group['cards']), $result['dated']));
        $this->assertSame([(int) $assign->cmid], $dated);
        $this->assertSame([(int) $page->cmid], $this->cmids($result['free']));
        $this->assertCount(7, $result['days']);
    }

    /**
     * A planned activity appears on its day and in the later area when moved there.
     *
     * @return void
     */
    public function test_plans_appear_on_day_and_in_later_area(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);
        $now = time();

        set_plan::execute($page->cmid, plan_store::SLOT_DAY, $now);
        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute($now));
        $planned = [];
        foreach ($result['days'] as $day) {
            foreach ($day['entries'] as $entry) {
                $planned[$day['day']] = $entry['cmid'];
            }
        }
        $this->assertSame([usergetmidnight($now) => (int) $page->cmid], $planned);

        set_plan::execute($page->cmid, plan_store::SLOT_LATER, 0);
        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute($now));
        $this->assertSame([(int) $page->cmid], $this->cmids($result['later']));
    }

    /**
     * Choosing a course shows only its activities but still lists all courses for the selection.
     *
     * @return void
     */
    public function test_course_selection_limits_tasks(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $maths = $generator->create_course();
        $german = $generator->create_course();
        $mathspage = $generator->create_module('page', ['course' => $maths->id]);
        $generator->create_module('page', ['course' => $german->id]);
        $student = $generator->create_and_enrol($maths, 'student');
        $generator->enrol_user($student->id, $german->id, 'student');
        $this->setUser($student);

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0, $maths->id));

        $this->assertSame((int) $maths->id, $result['courseid']);
        $this->assertSame([(int) $mathspage->cmid], $this->cmids($result['free']));
        $this->assertCount(2, $result['courses']);
    }

    /**
     * A course the user is not enrolled in shows all of the user's courses.
     *
     * @return void
     */
    public function test_foreign_course_shows_all_courses(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $foreign = $generator->create_course();
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0, $foreign->id));

        $this->assertSame(0, $result['courseid']);
        $this->assertSame([(int) $page->cmid], $this->cmids($result['free']));
    }

    /**
     * A text and media area with completion is a path step, so the activity it unlocks is no free material.
     *
     * @return void
     */
    public function test_text_area_with_completion_starts_learning_path(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $video = $generator->create_module('label', ['course' => $course->id, 'completion' => COMPLETION_TRACKING_MANUAL]);
        $assign = $generator->create_module('assign', ['course' => $course->id]);
        $DB->set_field('course_modules', 'availability', json_encode([
            'op' => '&',
            'c' => [['type' => 'completion', 'cm' => (int) $video->cmid, 'e' => COMPLETION_COMPLETE]],
            'showc' => [true],
        ]), ['id' => $assign->cmid]);
        rebuild_course_cache($course->id, true);
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0));

        $this->assertCount(1, $result['paths']);
        $steps = array_map(fn(array $step): int => $step['card']['cmid'], $result['paths'][0]['steps']);
        $this->assertSame([(int) $video->cmid, (int) $assign->cmid], $steps);
        $this->assertSame([], $result['free']);
    }

    /**
     * Courses the user teaches are not part of their planner.
     *
     * @return void
     */
    public function test_teacher_courses_are_left_out(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $generator->create_module('page', ['course' => $course->id]);
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0));

        $this->assertSame([], $result['free']);
        $this->assertSame([], $result['dated']);
    }

    /**
     * A user without the capability cannot see a planner.
     *
     * @return void
     */
    public function test_missing_capability_is_refused(): void {
        global $DB;
        $this->resetAfterTest();
        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        $userrole = $DB->get_field('role', 'id', ['shortname' => 'user']);
        assign_capability('block/workplanner:view', CAP_PROHIBIT, $userrole, \context_system::instance()->id, true);

        $this->expectException(\required_capability_exception::class);
        get_planner::execute(0);
    }

    /**
     * The school week and the day view show the timetable course and the plan in its lesson period.
     *
     * @return void
     */
    public function test_lesson_periods_and_timetable(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);
        // Wednesday; period 3 of the default grid runs from 09:50 to 10:35.
        $day = make_timestamp(2026, 10, 21, 10, 0);
        $midnight = usergetmidnight($day);
        timetable_store::save((int) $student->id, [3 => [3 => (int) $course->id]], [(int) $course->id], period_grid::from_config());
        set_plan::execute($page->cmid, plan_store::SLOT_DAY, $day, 3);
        set_user_preference('block_workplanner_view', 'periods');

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0, 0, $day));

        $this->assertTrue($result['isperiods']);
        $this->assertCount(5, $result['periodweek']['columns']);
        $this->assertCount(9, $result['periodweek']['rows']);
        $cells = array_filter(
            array_merge(...array_column($result['periodweek']['rows'], 'cells')),
            fn(array $cell): bool => $cell['day'] === $midnight && $cell['period'] === 3
        );
        $cell = reset($cells);
        $this->assertTrue($cell['hascourse']);
        $this->assertSame([(int) $page->cmid], array_column($cell['entries'], 'cmid'));
        $this->assertTrue($cell['entries'][0]['hasperiod']);

        $this->assertSame($midnight, $result['dayview']['day']);
        $slots = array_column($result['dayview']['slots'], null, 'period');
        $this->assertSame([(int) $page->cmid], array_column($slots[3]['entries'], 'cmid'));
        $this->assertSame([], $slots[0]['entries']);

        $card = $result['free'][0];
        $this->assertTrue($card['hassuggestions']);
        $this->assertSame(3, $card['suggestions'][0]['period']);
    }

    /**
     * Without lesson periods the school week view falls back to the overview.
     *
     * @return void
     */
    public function test_no_periods_falls_back_to_overview(): void {
        $this->resetAfterTest();
        set_config('periods', '', 'block_workplanner');
        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        set_user_preference('block_workplanner_view', 'periods');

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0));

        $this->assertFalse($result['hasperiods']);
        $this->assertTrue($result['isoverview']);
        $this->assertCount(1, $result['periodweek']['rows']);
    }

    /**
     * A chosen section shows only its activities; an unknown section shows all sections.
     *
     * @return void
     */
    public function test_section_selection(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => 2]);
        $first = $generator->create_module('page', ['course' => $course->id, 'section' => 1]);
        $second = $generator->create_module('page', ['course' => $course->id, 'section' => 2]);
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);
        $sectionid = (int) get_fast_modinfo($course)->get_section_info(2)->id;

        $result = external_api::clean_returnvalue(
            get_planner::execute_returns(),
            get_planner::execute(0, (int) $course->id, 0, $sectionid)
        );
        $this->assertSame($sectionid, $result['sectionid']);
        $this->assertTrue($result['hassections']);
        $this->assertCount(2, $result['sections']);
        $this->assertSame([(int) $second->cmid], array_column($result['free'], 'cmid'));

        $result = external_api::clean_returnvalue(
            get_planner::execute_returns(),
            get_planner::execute(0, (int) $course->id, 0, 999999)
        );
        $this->assertSame(0, $result['sectionid']);
        $this->assertEqualsCanonicalizing([(int) $first->cmid, (int) $second->cmid], array_column($result['free'], 'cmid'));

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0, 0, 0, $sectionid));
        $this->assertFalse($result['hassections']);
        $this->assertCount(2, $result['free']);
    }

    /**
     * A submitted assignment without a grade shows as waiting for a grade, not as done.
     *
     * @return void
     */
    public function test_submitted_assignment_waits_for_grade(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $assign = $generator->create_module('assign', ['course' => $course->id, 'grade' => 100, 'duedate' => 0]);
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);
        $now = time();
        $DB->insert_record('assign_submission', (object) [
            'assignment' => $assign->id,
            'userid' => $student->id,
            'status' => 'submitted',
            'latest' => 1,
            'attemptnumber' => 0,
            'groupid' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0));
        $cards = array_column($result['free'], null, 'cmid');
        $this->assertTrue($cards[(int) $assign->cmid]['isawaiting']);
        $this->assertFalse($cards[(int) $assign->cmid]['isdone']);
        $this->assertFalse($cards[(int) $assign->cmid]['candrag']);

        $DB->insert_record('assign_grades', (object) [
            'assignment' => $assign->id,
            'userid' => $student->id,
            'grader' => 2,
            'grade' => 80,
            'attemptnumber' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0));
        $cards = array_column($result['free'], null, 'cmid');
        $this->assertFalse($cards[(int) $assign->cmid]['isawaiting']);
    }

    /**
     * Learning information of a section is cleaned, shown for one chosen course and opened for a chosen section.
     *
     * @return void
     */
    public function test_section_learning_information(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => 2]);
        $generator->create_module('page', ['course' => $course->id, 'section' => 1]);
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);
        $sectionid = (int) get_fast_modinfo($course)->get_section_info(1)->id;
        $this->redirectHook(
            \block_workplanner\hook\extend_planner::class,
            function (\block_workplanner\hook\extend_planner $hook) use ($course, $sectionid): void {
                if (in_array((int) $course->id, $hook->courseids, true)) {
                    $text = '<p>Goal</p><script>alert(1)</script>';
                    $hook->add_sectioninfo((int) $course->id, $sectionid, $text, FORMAT_HTML, 'Anna');
                }
            }
        );

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0, (int) $course->id));
        $this->assertTrue($result['hassectioninfos']);
        $this->assertStringContainsString('Goal', $result['sectioninfos'][0]['text']);
        $this->assertStringNotContainsString('<script', $result['sectioninfos'][0]['text']);
        $this->assertFalse($result['sectioninfos'][0]['isopen']);

        $result = external_api::clean_returnvalue(
            get_planner::execute_returns(),
            get_planner::execute(0, (int) $course->id, 0, $sectionid)
        );
        $this->assertTrue($result['sectioninfos'][0]['isopen']);

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(0));
        $this->assertFalse($result['hassectioninfos']);
    }

    /**
     * Learning information in a subsection belongs to the section that holds it.
     *
     * @return void
     */
    public function test_section_learning_information_in_subsection(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => 1]);
        $generator->create_module('page', ['course' => $course->id, 'section' => 1]);
        $subsection = $generator->create_module('subsection', ['course' => $course->id, 'section' => 1]);
        $modinfo = get_fast_modinfo($course);
        $parentid = (int) $modinfo->get_section_info(1)->id;
        $subsectionid = (int) $modinfo->get_cm($subsection->cmid)->get_delegated_section_info()->id;
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);
        $this->redirectHook(
            \block_workplanner\hook\extend_planner::class,
            function (\block_workplanner\hook\extend_planner $hook) use ($course, $subsectionid): void {
                if (in_array((int) $course->id, $hook->courseids, true)) {
                    $hook->add_sectioninfo((int) $course->id, $subsectionid, '<p>Goal</p>');
                }
            }
        );

        $result = external_api::clean_returnvalue(
            get_planner::execute_returns(),
            get_planner::execute(0, (int) $course->id, 0, $parentid)
        );
        $this->assertSame($parentid, $result['sectionid']);
        $this->assertNotContains($subsectionid, array_column($result['sections'], 'id'));
        $this->assertCount(1, $result['sectioninfos']);
        $this->assertSame($subsectionid, $result['sectioninfos'][0]['sectionid']);
        $this->assertSame($parentid, $result['sectioninfos'][0]['topsectionid']);
        $this->assertTrue($result['sectioninfos'][0]['isopen']);
    }

    /**
     * A week or day before 2000 is ignored and the current week is shown.
     *
     * @return void
     */
    public function test_implausible_day_shows_current_week(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());

        $result = external_api::clean_returnvalue(get_planner::execute_returns(), get_planner::execute(1, 0, 1));

        $this->assertTrue($result['isthisweek']);
        $this->assertGreaterThan(946684800, $result['dayview']['day']);
    }

    /**
     * Moodle passes the parameters in the order of execute_parameters(), so it must match execute().
     *
     * @return void
     */
    public function test_parameter_order_matches_signature(): void {
        $method = new \ReflectionMethod(get_planner::class, 'execute');
        $names = array_map(fn(\ReflectionParameter $parameter): string => $parameter->getName(), $method->getParameters());

        $this->assertSame($names, array_keys(get_planner::execute_parameters()->keys));
    }
}
