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
 * Tests for the users' own timetables.
 *
 * @package    block_workplanner
 * @copyright  2026 Moodle in Niedersachsen e. V.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(timetable_store::class)]
#[CoversClass(\block_workplanner\form\timetable::class)]
#[CoversClass(\block_workplanner\observer::class)]
final class timetable_store_test extends \advanced_testcase {
    /**
     * Saving keeps only school days, known periods and allowed courses, and raises the event.
     *
     * @return void
     */
    public function test_save_filters_slots_and_raises_event(): void {
        $this->resetAfterTest();
        set_config('periods', "1 | 08:00 | 08:45\n2 | 08:45 | 09:30", 'block_workplanner');
        $user = $this->getDataGenerator()->create_user();

        $sink = $this->redirectEvents();
        timetable_store::save((int) $user->id, [
            1 => [1 => 11, 2 => 12, 9 => 11],
            3 => [2 => 99, 1 => 0],
            6 => [1 => 11],
        ], [11, 12], period_grid::from_config());
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame([1 => [1 => 11, 2 => 12]], timetable_store::get_for_user((int) $user->id));
        $this->assertCount(1, $events);
        $this->assertInstanceOf(\block_workplanner\event\timetable_updated::class, $events[0]);
        $this->assertSame(2, $events[0]->other['slots']);
    }

    /**
     * Saving again replaces the whole timetable.
     *
     * @return void
     */
    public function test_save_replaces_timetable(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $grid = period_grid::from_config();

        timetable_store::save((int) $user->id, [1 => [1 => 11]], [11, 12], $grid);
        timetable_store::save((int) $user->id, [2 => [3 => 12]], [11, 12], $grid);

        $this->assertSame([2 => [3 => 12]], timetable_store::get_for_user((int) $user->id));
    }

    /**
     * Deleting a course removes it from all timetables.
     *
     * @return void
     */
    public function test_deleted_course_leaves_timetable(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        timetable_store::save(
            (int) $user->id,
            [1 => [1 => (int) $course->id, 2 => (int) $other->id]],
            [(int) $course->id, (int) $other->id],
            period_grid::from_config()
        );

        delete_course($course, false);

        $this->assertSame([1 => [2 => (int) $other->id]], timetable_store::get_for_user((int) $user->id));
    }

    /**
     * The timetable form saves the user's courses and ignores foreign ones.
     *
     * @return void
     */
    public function test_form_saves_own_courses(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $foreign = $generator->create_course();
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);

        $formdata = \block_workplanner\form\timetable::mock_ajax_submit([
            'slot' => [
                1 => [1 => (int) $course->id, 2 => (int) $foreign->id],
                2 => [3 => (int) $course->id],
            ],
        ]);
        $form = new \block_workplanner\form\timetable(null, null, 'post', '', null, true, $formdata, true);
        $form->set_data_for_dynamic_submission();
        $this->assertTrue($form->is_validated());
        $form->process_dynamic_submission();

        $this->assertSame(
            [1 => [1 => (int) $course->id], 2 => [3 => (int) $course->id]],
            timetable_store::get_for_user((int) $student->id)
        );
    }
}
