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

use block_workplanner\hook\extend_planner;

/**
 * Builds the work planner of one user: tasks, learning paths, week plan, progress and competencies.
 *
 * The week plan comes in three views: the overview of seven days, the school week with one
 * row per lesson period, and a single day with its lesson periods. The lesson periods are
 * set by the site administration (period_grid); each user can enter which of their courses
 * takes place in which period (timetable_store).
 *
 * The planner reads only core data (enrolments, access restrictions, activity dates,
 * completion) and the user's own plans. Other plugins add teacher information, notes and
 * competencies through the hook extend_planner. The result is the template context of
 * the block and the return value of the external function get_planner; both share
 * this one source.
 *
 * Courses the user can edit are left out: the planner shows a learner's tasks, not a
 * teacher's own courses.
 *
 * @package    block_workplanner
 * @copyright  2026 Moodle in Niedersachsen e. V.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class planner {
    /** @var int Number of course colours in styles.css. */
    private const COLOURS = 6;

    /** @var string[] Activity date identifiers that count as a deadline, in order of preference. */
    private const DEADLINES = ['duedate', 'timeclose'];

    /** @var int Maximum number of teacher information entries shown. */
    private const MAX_INFOS = 10;

    /** @var string[] Views of the week plan; the first is the default. */
    public const VIEWS = ['overview', 'periods', 'day'];

    /** @var int Number of upcoming lessons the plan menu suggests per course. */
    private const MAX_SUGGESTIONS = 3;

    /** @var int Number of days searched for upcoming lessons. */
    private const SUGGESTION_DAYS = 14;

    /** @var int User whose planner is built. */
    private int $userid;

    /** @var int Current time; the reference for overdue tasks and the current week. */
    private int $now;

    /** @var period_grid Lesson periods of the school. */
    private period_grid $grid;

    /** @var array Upcoming lessons by course id, suggested in the plan menu of each task. */
    private array $nextlessons = [];

    /**
     * Creates the planner of a user.
     *
     * @param int $userid
     * @param int $now Current time.
     */
    public function __construct(int $userid, int $now) {
        $this->userid = $userid;
        $this->now = $now;
        $this->grid = period_grid::from_config();
    }

    /**
     * Returns the planner with the week plan of the given week.
     *
     * A course id of 0 shows all courses. A course that is not part of the user's planner
     * (for example a stored choice after the user left the course) also shows all courses.
     *
     * The day view shows the given day when it lies within the week, otherwise today in the
     * current week and the first school day in any other week.
     *
     * @param week $week Week shown in the week plan.
     * @param int $courseid Course to show, 0 for all courses.
     * @param int $day Any time on the day shown in the day view, 0 for the default day.
     * @param int $sectionid Section of the shown course to show, 0 for all sections. Ignored for all courses.
     * @return array Template context, structure as in external\get_planner::execute_returns().
     */
    public function export(week $week, int $courseid = 0, int $day = 0, int $sectionid = 0): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/gradelib.php');

        $allcourses = $this->get_courses();
        $courseid = isset($allcourses[$courseid]) ? $courseid : 0;
        $courses = $courseid ? [$courseid => $allcourses[$courseid]] : $allcourses;
        $hook = new extend_planner($this->userid, array_keys($courses));
        \core\di::get(\core\hook\manager::class)->dispatch($hook);
        $plans = plan_store::get_for_user($this->userid);

        $items = [];
        $paths = [];
        $progress = [];
        $infos = [];
        $courseoptions = [];
        $sectionoptions = [];
        $sectioninfos = [];
        $colours = [];
        $courseinfo = [];
        $colour = 0;
        foreach ($allcourses as $course) {
            $colours[(int) $course->id] = $colour;
            $courseinfo[(int) $course->id] = ['name' => $this->course_name($course), 'colorindex' => $colour];
            $courseoptions[] = [
                'id' => (int) $course->id,
                'name' => $this->course_name($course),
                'selected' => (int) $course->id === $courseid,
            ];
            $colour = ($colour + 1) % self::COLOURS;
        }

        $timetable = timetable_store::get_for_user($this->userid);
        $this->nextlessons = $this->find_next_lessons($timetable, $courseinfo);

        foreach ($courses as $course) {
            $coursename = $this->course_name($course);
            $colour = $colours[(int) $course->id];
            $result = $this->collect_course($course, $coursename, $colour, $hook, $plans);
            if ($courseid) {
                [$result, $sectionid, $sectionoptions] = $this->filter_section($result, $sectionid);
                $sectioninfos = $this->choose_sectioninfos($result['sectioninfos'], $sectionid);
            }
            $items += $result['items'];
            foreach ($result['paths'] as $path) {
                $paths[] = $this->export_path($course, $coursename, $path, $result['items']);
            }
            if ($result['progress']) {
                $progress[] = $result['progress'];
            }
            foreach ($hook->get_infos((int) $course->id) as $info) {
                $infos[] = [
                    'coursename' => $coursename,
                    'colorindex' => $colour,
                    'authorname' => $info['authorname'],
                    'text' => $info['text'],
                    'timecreated' => $info['timecreated'],
                    'timetext' => $this->date_time($info['timecreated']),
                ];
            }
        }

        usort($infos, fn(array $a, array $b): int => $b['timecreated'] <=> $a['timecreated']);
        $infos = array_map(function (array $info): array {
            unset($info['timecreated']);
            return $info;
        }, array_slice($infos, 0, self::MAX_INFOS));

        $dated = $this->export_dated($items);
        $free = $this->export_free($items);
        $later = $this->export_later($items);
        $competencies = $this->export_competencies($items);
        $placed = $this->place_entries($week, $items);
        $hasperiods = !empty($this->grid->get_numbers());
        $view = $this->get_view($hasperiods);

        return [
            'courseid' => $courseid,
            'courses' => $courseoptions,
            'sectionid' => $courseid ? $sectionid : 0,
            'hassections' => !empty($sectionoptions),
            'sections' => $sectionoptions,
            'weekstart' => $week->get_start(),
            'weeklabel' => $this->week_label($week),
            'prevweek' => $week->previous()->get_start(),
            'nextweek' => $week->next()->get_start(),
            'thisweek' => week::containing($this->now)->get_start(),
            'isthisweek' => $week->contains($this->now),
            'days' => $this->export_days($week, $placed),
            'view' => $view,
            'isoverview' => $view === 'overview',
            'isperiods' => $view === 'periods',
            'isday' => $view === 'day',
            'hasperiods' => $hasperiods,
            'periodweek' => $this->export_period_week($week, $placed, $timetable, $courseinfo),
            'dayview' => $this->export_day($this->choose_day($week, $day), $placed, $timetable, $courseinfo),
            'hassectioninfos' => !empty($sectioninfos),
            'sectioninfos' => $sectioninfos,
            'hasinfos' => !empty($infos),
            'infos' => $infos,
            'hasdated' => !empty($dated),
            'dated' => $dated,
            'haspaths' => !empty($paths),
            'paths' => $paths,
            'hasfree' => !empty($free),
            'free' => $free,
            'haslater' => !empty($later),
            'later' => $later,
            'hasprogress' => !empty($progress),
            'progress' => $progress,
            'hascompetencies' => !empty($competencies),
            'competencysummary' => $this->competency_summary($competencies),
            'competencies' => $competencies,
        ];
    }

    /**
     * Returns the courses of the planner as options, for example for the timetable.
     *
     * @return array Formatted course names keyed by course id.
     */
    public function get_course_options(): array {
        $options = [];
        foreach ($this->get_courses() as $course) {
            $options[(int) $course->id] = $this->course_name($course);
        }
        return $options;
    }

    /**
     * Returns the view of the week plan the user chose last.
     *
     * @param bool $hasperiods Whether the site has lesson periods.
     * @return string One of VIEWS.
     */
    private function get_view(bool $hasperiods): string {
        $view = (string) get_user_preferences('block_workplanner_view', self::VIEWS[0], $this->userid);
        if (!in_array($view, self::VIEWS, true) || ($view === 'periods' && !$hasperiods)) {
            return self::VIEWS[0];
        }
        return $view;
    }

    /**
     * Returns the visible courses the user takes part in as a learner, keyed by id.
     *
     * @return array Keyed by id.
     */
    private function get_courses(): array {
        $courses = [];
        foreach (enrol_get_all_users_courses($this->userid, true, 'enablecompletion, showgrades, format') as $course) {
            $context = \context_course::instance($course->id);
            if (!$course->visible && !has_capability('moodle/course:viewhiddencourses', $context, $this->userid)) {
                continue;
            }
            if (has_capability('moodle/course:manageactivities', $context, $this->userid)) {
                continue;
            }
            $courses[(int) $course->id] = $course;
        }
        return $courses;
    }

    /**
     * Collects the activities, learning paths and progress of one course.
     *
     * @param \stdClass $course
     * @param string $coursename Formatted course name.
     * @param int $colour Colour index of the course.
     * @param extend_planner $hook Data added by other plugins.
     * @param array $plans Plans of the user by course module id.
     * @return array Keys items (activities by course module id), paths (course module ids per path), progress
     *     and sections (id and name of the visible sections with activities).
     */
    private function collect_course(
        \stdClass $course,
        string $coursename,
        int $colour,
        extend_planner $hook,
        array $plans
    ): array {
        $modinfo = get_fast_modinfo($course, $this->userid);
        $completion = new \completion_info($course);
        $paths = learning_path::find($modinfo);

        $items = [];
        $tracked = 0;
        $done = 0;
        $overdue = 0;
        $awaiting = $this->get_awaiting_grading($course, $modinfo);
        $parents = $this->get_parent_sections($modinfo);
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->deletioninprogress || !$cm->is_visible_on_course_page()) {
                continue;
            }
            // Text and media areas have no page of their own; they count only when learners tick them off.
            if (!$cm->url && $completion->is_enabled($cm) == COMPLETION_TRACKING_NONE) {
                continue;
            }
            $item = $this->build_item(
                $cm,
                $coursename,
                $colour,
                $completion,
                $hook,
                $plans[(int) $cm->id] ?? null,
                isset($awaiting[(int) $cm->id])
            );
            $item['topsectionid'] = $parents[$item['sectionid']] ?? $item['sectionid'];
            $items[(int) $cm->id] = $item;

            if ($item['istracked']) {
                $tracked++;
                $done += $item['isdone'] ? 1 : 0;
                $overdue += $item['isoverdue'] ? 1 : 0;
            }
        }

        $visiblepaths = [];
        foreach ($paths as $path) {
            $steps = array_values(array_filter($path, fn(int $cmid): bool => isset($items[$cmid])));
            if ($steps) {
                $visiblepaths[] = $steps;
                foreach ($steps as $cmid) {
                    $items[$cmid]['inpath'] = true;
                }
            }
        }

        $grades = $this->get_grades($course, $modinfo);
        $progress = null;
        if (($completion->is_enabled() && $tracked > 0) || $grades) {
            $progress = [
                'hascompletion' => $tracked > 0,
                'coursename' => $coursename,
                'colorindex' => $colour,
                'completed' => $done,
                'total' => $tracked,
                'percent' => $tracked > 0 ? (int) round($done * 100 / $tracked) : 0,
                'counttext' => get_string('progresscount', 'block_workplanner', (object) [
                    'done' => $done,
                    'total' => $tracked,
                ]),
                'hasoverdue' => $overdue > 0,
                'overduetext' => $overdue > 0 ? get_string('overduecount', 'block_workplanner', $overdue) : '',
                'hasgrades' => !empty($grades),
                'grades' => $grades,
            ];
        }

        $sectioninfos = $this->export_sectioninfos($course, $modinfo, $hook, $items, $parents);
        $withinfo = array_column($sectioninfos, 'topsectionid');
        $sections = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            $sectionid = (int) $section->id;
            if (isset($parents[$sectionid]) || !$section->uservisible) {
                continue;
            }
            $hasitems = (bool) array_filter($items, fn(array $item): bool => $item['topsectionid'] === $sectionid);
            if ($hasitems || in_array($sectionid, $withinfo, true)) {
                $sections[] = ['id' => $sectionid, 'name' => get_section_name((int) $course->id, $section)];
            }
        }

        return [
            'items' => $items,
            'paths' => $visiblepaths,
            'progress' => $progress,
            'sections' => $sections,
            'sectioninfos' => $sectioninfos,
        ];
    }

    /**
     * Maps each subsection to the section that holds it.
     *
     * Since Moodle 5.0 a section can hold subsections (mod_subsection). The section selection
     * lists only top-level sections; activities and learning information of a subsection belong
     * to the section that holds it.
     *
     * @param \course_modinfo $modinfo
     * @return array Parent section id by subsection id.
     */
    private function get_parent_sections(\course_modinfo $modinfo): array {
        $parents = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!method_exists($cm, 'get_delegated_section_info')) {
                break;
            }
            $delegated = $cm->get_delegated_section_info();
            if ($delegated) {
                $parents[(int) $delegated->id] = (int) $cm->section;
            }
        }
        return $parents;
    }

    /**
     * Exports the learning information other plugins added for the visible sections of a course.
     *
     * The text is cleaned with format_text() in the course context. The progress counts the
     * activities of the section with completion tracking.
     *
     * @param \stdClass $course
     * @param \course_modinfo $modinfo
     * @param extend_planner $hook
     * @param array $items Activities of the course by course module id.
     * @param array $parents Parent section id by subsection id, see get_parent_sections().
     * @return array Entries in the order of the sections; subsections follow the section that holds them.
     */
    private function export_sectioninfos(
        \stdClass $course,
        \course_modinfo $modinfo,
        extend_planner $hook,
        array $items,
        array $parents
    ): array {
        $infos = $hook->get_sectioninfos((int) $course->id);
        if (!$infos) {
            return [];
        }
        $context = \context_course::instance((int) $course->id);
        $positions = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            $positions[(int) $section->id] = (int) $section->section;
        }
        $result = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            $info = $infos[(int) $section->id] ?? null;
            if (!$info || !$section->uservisible) {
                continue;
            }
            $topsectionid = $parents[(int) $section->id] ?? (int) $section->id;
            if (!$modinfo->get_section_info_by_id($topsectionid)?->uservisible) {
                continue;
            }
            $sectionitems = array_filter(
                $items,
                fn(array $item): bool => $item['istracked'] && (isset($parents[(int) $section->id])
                    ? $item['sectionid'] === (int) $section->id
                    : $item['topsectionid'] === (int) $section->id)
            );
            $done = count(array_filter($sectionitems, fn(array $item): bool => $item['isdone']));
            $byline = '';
            if ($info['authorname'] !== '' && $info['timemodified'] > 0) {
                $byline = get_string('sectioninfoby', 'block_workplanner', (object) [
                    'author' => $info['authorname'],
                    'date' => userdate($info['timemodified'], get_string('strftimedateshort', 'langconfig')),
                ]);
            } else if ($info['authorname'] !== '') {
                $byline = $info['authorname'];
            }
            $result[] = [
                'sectionid' => (int) $section->id,
                'name' => get_section_name((int) $course->id, $section),
                'topsectionid' => $topsectionid,
                'order' => [$positions[$topsectionid] ?? 0, isset($parents[(int) $section->id]) ? 1 : 0, (int) $section->section],
                'url' => (new \moodle_url('/course/section.php', ['id' => (int) $section->id]))->out(false),
                'text' => format_text($info['text'], $info['format'], ['context' => $context, 'para' => false]),
                'hasbyline' => $byline !== '',
                'byline' => $byline,
                'hasprogress' => !empty($sectionitems),
                'progresstext' => get_string('sectioninfoprogress', 'block_workplanner', (object) [
                    'done' => $done,
                    'total' => count($sectionitems),
                ]),
                'isopen' => false,
            ];
        }
        usort($result, fn(array $a, array $b): int => $a['order'] <=> $b['order']);
        return array_map(function (array $info): array {
            unset($info['order']);
            return $info;
        }, $result);
    }

    /**
     * Chooses the learning information to show for the chosen section.
     *
     * With one section chosen only its information is shown, opened. Otherwise all sections
     * with information are listed, closed.
     *
     * @param array $sectioninfos Result of export_sectioninfos().
     * @param int $sectionid Chosen section, 0 for all sections.
     * @return array
     */
    private function choose_sectioninfos(array $sectioninfos, int $sectionid): array {
        if ($sectionid === 0) {
            return $sectioninfos;
        }
        $chosen = array_values(array_filter($sectioninfos, fn(array $info): bool => $info['topsectionid'] === $sectionid));
        return array_map(fn(array $info): array => ['isopen' => true] + $info, $chosen);
    }

    /**
     * Keeps only the activities of one section of a course.
     *
     * Progress stays for the whole course; learning paths keep only their steps in the section.
     *
     * @param array $result Result of collect_course().
     * @param int $sectionid Chosen section, 0 for all sections.
     * @return array The filtered result, the valid section id (0 when the section is unknown) and the section options.
     */
    private function filter_section(array $result, int $sectionid): array {
        if (!in_array($sectionid, array_column($result['sections'], 'id'), true)) {
            $sectionid = 0;
        }
        $options = array_map(fn(array $section): array => $section + [
            'selected' => $section['id'] === $sectionid,
        ], $result['sections']);
        if ($sectionid === 0) {
            return [$result, 0, $options];
        }

        $result['items'] = array_filter($result['items'], fn(array $item): bool => $item['topsectionid'] === $sectionid);
        $paths = [];
        foreach ($result['paths'] as $path) {
            $steps = array_values(array_filter($path, fn(int $cmid): bool => isset($result['items'][$cmid])));
            if ($steps) {
                $paths[] = $steps;
            }
        }
        $result['paths'] = $paths;
        return [$result, $sectionid, $options];
    }

    /**
     * Finds the assignments of a course that the user has submitted and that still wait for a grade.
     *
     * An assignment waits for a grade when it is graded at all, the latest attempt of the user
     * is submitted, and there is no grade for that attempt yet, or, with marking workflow, the
     * grade is not released. Group submissions are not considered. One query per course.
     *
     * @param \stdClass $course
     * @param \course_modinfo $modinfo
     * @return array Course module ids as keys.
     */
    private function get_awaiting_grading(\stdClass $course, \course_modinfo $modinfo): array {
        global $DB;

        $assignments = $modinfo->get_instances_of('assign');
        if (!$assignments) {
            return [];
        }
        $sql = "SELECT a.id
                  FROM {assign} a
                  JOIN {assign_submission} s
                       ON s.assignment = a.id AND s.userid = :userid AND s.latest = 1 AND s.status = :submitted
             LEFT JOIN {assign_grades} g
                       ON g.assignment = a.id AND g.userid = s.userid AND g.attemptnumber = s.attemptnumber
             LEFT JOIN {assign_user_flags} f
                       ON f.assignment = a.id AND f.userid = s.userid
                 WHERE a.course = :courseid
                   AND a.grade <> 0
                   AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0
                        OR (a.markingworkflow = 1 AND (f.workflowstate IS NULL OR f.workflowstate <> :released)))";
        $params = [
            'userid' => $this->userid,
            'submitted' => 'submitted',
            'courseid' => (int) $course->id,
            'released' => 'released',
        ];
        $awaiting = [];
        foreach ($DB->get_fieldset_sql($sql, $params) as $assignid) {
            if (isset($assignments[(int) $assignid])) {
                $awaiting[(int) $assignments[(int) $assignid]->id] = true;
            }
        }
        return $awaiting;
    }

    /**
     * Builds the internal record of one activity.
     *
     * A submitted assignment that still waits for a grade does not count as done, even when
     * its completion rule (submission) is met.
     *
     * @param \cm_info $cm
     * @param string $coursename
     * @param int $colour
     * @param \completion_info $completion
     * @param extend_planner $hook
     * @param \stdClass|null $plan The user's plan for the activity.
     * @param bool $isawaiting Whether the activity is submitted and waits for a grade.
     * @return array
     */
    private function build_item(
        \cm_info $cm,
        string $coursename,
        int $colour,
        \completion_info $completion,
        extend_planner $hook,
        ?\stdClass $plan,
        bool $isawaiting = false
    ): array {
        $istracked = $completion->is_enabled($cm) != COMPLETION_TRACKING_NONE;
        $isdone = false;
        $isinprogress = false;
        if ($istracked) {
            $data = $completion->get_data($cm, false, $this->userid);
            $state = (int) $data->completionstate;
            $isdone = in_array($state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true);
            $isinprogress = !$isdone && ($state === COMPLETION_COMPLETE_FAIL || !empty($data->timemodified));
        }
        if ($isawaiting) {
            $isdone = false;
            $isinprogress = false;
        }

        $due = $this->find_deadline($cm);
        $islocked = !$cm->uservisible || !$cm->available;

        return [
            'cmid' => (int) $cm->id,
            'courseid' => (int) $cm->course,
            'sectionid' => (int) $cm->section,
            'coursename' => $coursename,
            'colorindex' => $colour,
            'name' => $cm->get_formatted_name(['escape' => false]),
            'url' => $islocked ? '' : $this->activity_url($cm),
            'iconurl' => $cm->get_icon_url()->out(false),
            'modtype' => (string) $cm->get_module_type_name(),
            'sectionnum' => (int) $cm->sectionnum,
            'due' => $due,
            'istracked' => $istracked,
            'isdone' => $isdone,
            'isinprogress' => $isinprogress,
            'isawaiting' => $isawaiting,
            'isoverdue' => !$isdone && !$isawaiting && $due > 0 && $due < $this->now,
            'islocked' => $islocked,
            'inpath' => false,
            'plan' => $plan,
            'note' => $hook->get_note((int) $cm->id),
            'competencies' => $hook->get_competencies((int) $cm->id),
        ];
    }

    /**
     * Returns the address where the user works on an activity.
     *
     * Activities with a page of their own link to it. Text and media areas, such as an
     * embedded video, link to their place on the course page, where they are ticked off.
     *
     * @param \cm_info $cm
     * @return string
     */
    private function activity_url(\cm_info $cm): string {
        if ($cm->url) {
            return $cm->url->out(false);
        }
        // Pass the id: the enrolment query returns only some course fields, and the course format needs all of them.
        $url = course_get_url((int) $cm->course, $cm->sectionnum);
        $url->set_anchor('module-' . $cm->id);
        return $url->out(false);
    }

    /**
     * Returns the deadline the teacher set for an activity, or 0.
     *
     * Activity dates such as the due date of an assignment come first; the expected
     * completion date counts when the activity has none.
     *
     * @param \cm_info $cm
     * @return int
     */
    private function find_deadline(\cm_info $cm): int {
        $dates = [];
        foreach (\core\activity_dates::get_dates_for_module($cm, $this->userid) as $date) {
            if (!empty($date['dataid']) && !empty($date['timestamp'])) {
                $dates[$date['dataid']] = (int) $date['timestamp'];
            }
        }
        foreach (self::DEADLINES as $dataid) {
            if (!empty($dates[$dataid])) {
                return $dates[$dataid];
            }
        }
        return (int) $cm->completionexpected;
    }

    /**
     * Exports open activities with a deadline, grouped into overdue, this week, next week and later.
     *
     * @param array $items Activities by course module id.
     * @return array
     */
    private function export_dated(array $items): array {
        $current = week::containing($this->now);
        $limits = [
            'overdue' => $this->now,
            'thisweek' => $current->get_end(),
            'nextweek' => $current->next()->get_end(),
            'later' => PHP_INT_MAX,
        ];
        $open = array_filter($items, fn(array $item): bool => $item['due'] > 0 && !$item['isdone']);
        uasort($open, fn(array $a, array $b): int => $a['due'] <=> $b['due']);

        $groups = [];
        foreach ($open as $item) {
            foreach ($limits as $key => $limit) {
                if ($item['due'] < $limit) {
                    $groups[$key][] = $this->export_card($item);
                    break;
                }
            }
        }

        $result = [];
        foreach (array_keys($limits) as $key) {
            if (!empty($groups[$key])) {
                $result[] = [
                    'label' => get_string('group' . $key, 'block_workplanner'),
                    'isoverdue' => $key === 'overdue',
                    'cards' => $groups[$key],
                ];
            }
        }
        return $result;
    }

    /**
     * Exports one learning path with its steps.
     *
     * @param \stdClass $course
     * @param string $coursename
     * @param int[] $cmids Steps in path order.
     * @param array $items Activities of the course.
     * @return array
     */
    private function export_path(\stdClass $course, string $coursename, array $cmids, array $items): array {
        $first = $items[$cmids[0]];
        // Pass the id: the course format needs fields the enrolment query does not return.
        $sectionname = get_section_name((int) $course->id, $first['sectionnum']);
        $steps = [];
        $currentfound = false;
        $done = 0;
        foreach ($cmids as $index => $cmid) {
            $item = $items[$cmid];
            $iscurrent = !$currentfound && !$item['isdone'] && !$item['islocked'];
            $currentfound = $currentfound || $iscurrent;
            $done += $item['isdone'] ? 1 : 0;
            $steps[] = [
                'number' => $index + 1,
                'iscurrent' => $iscurrent,
                'card' => $this->export_card($item),
            ];
        }
        return [
            'name' => get_string('pathname', 'block_workplanner', (object) [
                'course' => $coursename,
                'section' => $sectionname,
            ]),
            'colorindex' => $first['colorindex'],
            'counttext' => get_string('pathcount', 'block_workplanner', (object) [
                'done' => $done,
                'total' => count($cmids),
            ]),
            'steps' => $steps,
        ];
    }

    /**
     * Exports activities without a deadline that are not part of a learning path.
     *
     * Open activities come first, finished ones after them, each in course order.
     *
     * @param array $items Activities by course module id.
     * @return array
     */
    private function export_free(array $items): array {
        $free = array_filter($items, fn(array $item): bool => $item['due'] === 0 && !$item['inpath']);
        $open = array_filter($free, fn(array $item): bool => !$item['isdone']);
        $finished = array_filter($free, fn(array $item): bool => $item['isdone']);
        $sorted = array_merge(array_values($open), array_values($finished));
        return array_map(fn(array $item): array => $this->export_card($item), $sorted);
    }

    /**
     * Exports the activities in the later area.
     *
     * @param array $items Activities by course module id.
     * @return array
     */
    private function export_later(array $items): array {
        $later = array_filter(
            $items,
            fn(array $item): bool => $item['plan'] && $item['plan']->slot === plan_store::SLOT_LATER
        );
        return array_values(array_map(fn(array $item): array => $this->export_entry($item, false), $later));
    }

    /**
     * Places the deadlines and the user's day plans of a week on their day and lesson period.
     *
     * A deadline lies in the lesson period that contains its time, otherwise outside all
     * periods. Deadlines come before plans.
     *
     * @param week $week
     * @param array $items Activities by course module id.
     * @return array List of entries with keys time, period and entry.
     */
    private function place_entries(week $week, array $items): array {
        $placed = [];
        foreach ($items as $item) {
            if ($week->contains($item['due'])) {
                $placed[] = [
                    'time' => $item['due'],
                    'period' => $this->grid->find($this->minutes($item['due'])),
                    'entry' => $this->export_entry($item, true),
                ];
            }
        }
        foreach ($items as $item) {
            $plan = $item['plan'];
            if ($plan && $plan->slot === plan_store::SLOT_DAY && $week->contains((int) $plan->plandate)) {
                $placed[] = [
                    'time' => (int) $plan->plandate,
                    'period' => $this->plan_period($plan),
                    'entry' => $this->export_entry($item, false),
                ];
            }
        }
        return $placed;
    }

    /**
     * Returns the entries placed on a day, optionally only those in one lesson period.
     *
     * @param array $placed Result of place_entries().
     * @param int $day Midnight of the day.
     * @param int $end Midnight of the next day.
     * @param int|null $period Lesson period, 0 for entries outside all periods, null for all entries.
     * @return array Exported entries.
     */
    private function entries_on(array $placed, int $day, int $end, ?int $period = null): array {
        $entries = [];
        foreach ($placed as $place) {
            if ($place['time'] >= $day && $place['time'] < $end && ($period === null || $place['period'] === $period)) {
                $entries[] = $place['entry'];
            }
        }
        return $entries;
    }

    /**
     * Exports the seven days of the week plan with deadlines and the user's plans.
     *
     * @param week $week
     * @param array $placed Result of place_entries().
     * @return array
     */
    private function export_days(week $week, array $placed): array {
        $days = $week->get_days();
        $today = usergetmidnight($this->now);
        $result = [];
        foreach ($days as $index => $day) {
            $entries = $this->entries_on($placed, $day, $days[$index + 1] ?? $week->get_end());
            $weekday = $this->weekday($day);
            $result[] = [
                'day' => $day,
                'weekday' => userdate($day, '%a'),
                'datetext' => userdate($day, get_string('strftimedateshort', 'langconfig')),
                'istoday' => $day === $today,
                'isweekend' => $weekday > 5,
                'hasentries' => !empty($entries),
                'entries' => $entries,
            ];
        }
        return $result;
    }

    /**
     * Exports the school days of the week with one row per lesson period and a row for the rest of the day.
     *
     * Each cell shows the course of the user's timetable and the entries of that period.
     *
     * @param week $week
     * @param array $placed Result of place_entries().
     * @param array $timetable The user's timetable as [weekday][period] => courseid.
     * @param array $courseinfo Name and colour index of the planner courses by id.
     * @return array Keys columns (the school days) and rows.
     */
    private function export_period_week(week $week, array $placed, array $timetable, array $courseinfo): array {
        $days = $week->get_days();
        $today = usergetmidnight($this->now);
        $columns = [];
        foreach ($days as $index => $day) {
            if (in_array($this->weekday($day), period_grid::SCHOOLDAYS, true)) {
                $columns[] = ['day' => $day, 'end' => $days[$index + 1] ?? $week->get_end()];
            }
        }

        $rows = [];
        foreach (array_merge($this->grid->get_numbers(), [0]) as $period) {
            $cells = [];
            foreach ($columns as $column) {
                $cells[] = ['day' => $column['day'], 'istoday' => $column['day'] === $today]
                    + $this->export_slot($placed, $column['day'], $column['end'], $period, $timetable, $courseinfo);
            }
            $rows[] = $this->period_heading($period) + ['cells' => $cells];
        }

        return [
            'columns' => array_map(fn(array $column): array => [
                'day' => $column['day'],
                'weekday' => userdate($column['day'], '%a'),
                'datetext' => userdate($column['day'], get_string('strftimedateshort', 'langconfig')),
                'istoday' => $column['day'] === $today,
            ], $columns),
            'rows' => $rows,
        ];
    }

    /**
     * Exports one day with its lesson periods and a slot for the rest of the day.
     *
     * Days without lessons (Saturday and Sunday) have only the slot for the whole day.
     *
     * @param int $day Midnight of the day.
     * @param array $placed Result of place_entries().
     * @param array $timetable The user's timetable as [weekday][period] => courseid.
     * @param array $courseinfo Name and colour index of the planner courses by id.
     * @return array
     */
    private function export_day(int $day, array $placed, array $timetable, array $courseinfo): array {
        // Noon of the neighbouring day is safe across daylight saving changes.
        $next = usergetmidnight($day + DAYSECS + 12 * HOURSECS);
        $previous = usergetmidnight($day - 12 * HOURSECS);
        $today = usergetmidnight($this->now);
        $periods = in_array($this->weekday($day), period_grid::SCHOOLDAYS, true) ? $this->grid->get_numbers() : [];

        $slots = [];
        foreach (array_merge($periods, [0]) as $period) {
            $slots[] = $this->period_heading($period) + $this->export_slot($placed, $day, $next, $period, $timetable, $courseinfo);
        }

        return [
            'day' => $day,
            'label' => userdate($day, get_string('strftimedaydate', 'langconfig')),
            'istoday' => $day === $today,
            'prevday' => $previous,
            'nextday' => $next,
            'today' => $today,
            'slots' => $slots,
        ];
    }

    /**
     * Exports one lesson period of a day: the course of the timetable and the entries.
     *
     * @param array $placed Result of place_entries().
     * @param int $day Midnight of the day.
     * @param int $end Midnight of the next day.
     * @param int $period Lesson period, 0 for the rest of the day.
     * @param array $timetable The user's timetable as [weekday][period] => courseid.
     * @param array $courseinfo Name and colour index of the planner courses by id.
     * @return array
     */
    private function export_slot(array $placed, int $day, int $end, int $period, array $timetable, array $courseinfo): array {
        $entries = $this->entries_on($placed, $day, $end, $period);
        $courseid = $period > 0 ? ($timetable[$this->weekday($day)][$period] ?? 0) : 0;
        $course = $courseinfo[$courseid] ?? null;
        return [
            'period' => $period,
            'hascourse' => $course !== null,
            'coursename' => $course['name'] ?? '',
            'colorindex' => $course['colorindex'] ?? 0,
            'hasentries' => !empty($entries),
            'entries' => $entries,
        ];
    }

    /**
     * Returns the heading of a lesson period row.
     *
     * @param int $period Lesson period, 0 for the rest of the day.
     * @return array Keys label, timetext and isnoperiod.
     */
    private function period_heading(int $period): array {
        return [
            'label' => $period > 0
                ? get_string('periodname', 'block_workplanner', $period)
                : get_string('noperiod', 'block_workplanner'),
            'timetext' => $period > 0 ? $this->grid->get_timetext($period) : '',
            'isnoperiod' => $period === 0,
        ];
    }

    /**
     * Chooses the day of the day view.
     *
     * @param week $week Shown week.
     * @param int $day Requested day, 0 for the default.
     * @return int Midnight of the day.
     */
    private function choose_day(week $week, int $day): int {
        if ($day > 0 && $week->contains($day)) {
            return usergetmidnight($day);
        }
        if ($week->contains($this->now)) {
            return usergetmidnight($this->now);
        }
        foreach ($week->get_days() as $candidate) {
            if (in_array($this->weekday($candidate), period_grid::SCHOOLDAYS, true)) {
                return $candidate;
            }
        }
        return $week->get_start();
    }

    /**
     * Finds the next lessons of each course in the user's timetable.
     *
     * Lessons of today count until their period has ended.
     *
     * @param array $timetable The user's timetable as [weekday][period] => courseid.
     * @param array $courseinfo Name and colour index of the planner courses by id.
     * @return array Lists of day, period and label by course id.
     */
    private function find_next_lessons(array $timetable, array $courseinfo): array {
        if (!$timetable) {
            return [];
        }
        $today = (new \DateTimeImmutable('@' . $this->now))
            ->setTimezone(\core_date::get_user_timezone_object())
            ->setTime(0, 0);
        $minutes = $this->minutes($this->now);
        $lessons = [];
        for ($offset = 0; $offset < self::SUGGESTION_DAYS; $offset++) {
            $date = $today->modify('+' . $offset . ' days');
            $periods = $timetable[(int) $date->format('N')] ?? [];
            ksort($periods);
            foreach ($periods as $period => $courseid) {
                $full = count($lessons[$courseid] ?? []) >= self::MAX_SUGGESTIONS;
                $ended = $offset === 0 && $this->grid->has_ended($period, $minutes);
                if ($full || $ended || !isset($courseinfo[$courseid]) || !$this->grid->has($period)) {
                    continue;
                }
                $day = $date->getTimestamp();
                $lessons[$courseid][] = [
                    'day' => $day,
                    'period' => $period,
                    'label' => get_string('lessonsuggestion', 'block_workplanner', (object) [
                        'day' => $this->short_date($day),
                        'period' => get_string('periodname', 'block_workplanner', $period),
                        'course' => $courseinfo[$courseid]['name'],
                    ]),
                ];
            }
        }
        return $lessons;
    }

    /**
     * Returns the lesson period of a day plan, 0 when it has none or the period no longer exists.
     *
     * @param \stdClass $plan
     * @return int
     */
    private function plan_period(\stdClass $plan): int {
        $period = (int) ($plan->lessonperiod ?? 0);
        return $this->grid->has($period) ? $period : 0;
    }

    /**
     * Returns the ISO weekday of a point in time in the user's time zone, 1 = Monday to 7 = Sunday.
     *
     * @param int $time
     * @return int
     */
    private function weekday(int $time): int {
        return (int) (new \DateTimeImmutable('@' . $time))->setTimezone(\core_date::get_user_timezone_object())->format('N');
    }

    /**
     * Returns the time of day of a point in time in the user's time zone, in minutes after midnight.
     *
     * @param int $time
     * @return int
     */
    private function minutes(int $time): int {
        $date = (new \DateTimeImmutable('@' . $time))->setTimezone(\core_date::get_user_timezone_object());
        return (int) $date->format('G') * 60 + (int) $date->format('i');
    }

    /**
     * Exports the competencies of the user's activities with their state.
     *
     * A competency is achieved when all its visible activities are finished and in
     * progress when at least one of them is finished or started. Competencies in progress
     * come first, then open ones, then achieved ones, each by title.
     *
     * @param array $items Activities by course module id.
     * @return array
     */
    private function export_competencies(array $items): array {
        $competencies = [];
        foreach ($items as $item) {
            foreach ($item['competencies'] as $id => $title) {
                $competencies[$id] ??= [
                    'title' => $title,
                    'courses' => [],
                    'done' => 0,
                    'started' => false,
                    'total' => 0,
                ];
                $competencies[$id]['courses'][$item['coursename']] = true;
                $competencies[$id]['total']++;
                $competencies[$id]['done'] += $item['isdone'] ? 1 : 0;
                $competencies[$id]['started'] = $competencies[$id]['started'] || $item['isinprogress'];
            }
        }

        $result = [];
        foreach ($competencies as $competency) {
            $isachieved = $competency['done'] === $competency['total'];
            $isinprogress = !$isachieved && ($competency['done'] > 0 || $competency['started']);
            $state = $isachieved ? 'achieved' : ($isinprogress ? 'inprogress' : 'open');
            $result[] = [
                'order' => array_search($state, ['inprogress', 'open', 'achieved'], true),
                'title' => $competency['title'],
                'coursenames' => implode(', ', array_keys($competency['courses'])),
                'isachieved' => $isachieved,
                'isinprogress' => $isinprogress,
                'isopen' => !$isachieved && !$isinprogress,
                'statetext' => get_string('competency' . $state, 'block_workplanner', (object) [
                    'done' => $competency['done'],
                    'total' => $competency['total'],
                ]),
            ];
        }
        usort($result, fn(array $a, array $b): int => [$a['order'], \core_text::strtolower($a['title'])]
            <=> [$b['order'], \core_text::strtolower($b['title'])]);
        return array_map(function (array $competency): array {
            unset($competency['order']);
            return $competency;
        }, $result);
    }

    /**
     * Summarises the competencies by state, for example "2 achieved · 1 in progress · 3 open".
     *
     * @param array $competencies Exported competencies.
     * @return string
     */
    private function competency_summary(array $competencies): string {
        return get_string('competencysummary', 'block_workplanner', (object) [
            'achieved' => count(array_filter($competencies, fn(array $c): bool => $c['isachieved'])),
            'inprogress' => count(array_filter($competencies, fn(array $c): bool => $c['isinprogress'])),
            'open' => count(array_filter($competencies, fn(array $c): bool => $c['isopen'])),
        ]);
    }

    /**
     * Exports an activity as a task card.
     *
     * @param array $item
     * @return array
     */
    private function export_card(array $item): array {
        $plan = $item['plan'];
        $plantext = '';
        if ($plan && $plan->slot === plan_store::SLOT_DAY && $this->plan_period($plan) > 0) {
            $plantext = get_string('plannedforperiod', 'block_workplanner', (object) [
                'day' => $this->short_date((int) $plan->plandate),
                'period' => get_string('periodname', 'block_workplanner', $this->plan_period($plan)),
            ]);
        } else if ($plan && $plan->slot === plan_store::SLOT_DAY) {
            $plantext = get_string('plannedfor', 'block_workplanner', $this->short_date((int) $plan->plandate));
        } else if ($plan && $plan->slot === plan_store::SLOT_LATER) {
            $plantext = get_string('plannedlater', 'block_workplanner');
        }

        $competencies = [];
        foreach ($item['competencies'] as $title) {
            $competencies[] = ['title' => $title];
        }

        $count = count($competencies);
        $suggestions = $item['isdone'] ? [] : ($this->nextlessons[$item['courseid']] ?? []);
        return [
            'cmid' => $item['cmid'],
            'courseid' => $item['courseid'],
            'name' => $item['name'],
            'url' => $item['url'],
            'hasurl' => $item['url'] !== '',
            'iconurl' => $item['iconurl'],
            'modtype' => $item['modtype'],
            'coursename' => $item['coursename'],
            'colorindex' => $item['colorindex'],
            'hasdue' => $item['due'] > 0,
            'duetext' => $item['due'] > 0 ? get_string('dueon', 'block_workplanner', $this->date_time($item['due'])) : '',
            'isoverdue' => $item['isoverdue'],
            'isdone' => $item['isdone'],
            'isinprogress' => $item['isinprogress'],
            'isawaiting' => $item['isawaiting'],
            'islocked' => $item['islocked'],
            'isplanned' => $plan !== null,
            'plantext' => $plantext,
            'candrag' => !$item['isdone'] && !$item['isawaiting'],
            'hasnote' => $item['note'] !== '',
            'note' => $item['note'],
            'hascompetencies' => $count > 0,
            'competencytext' => $count === 1
                ? get_string('competencycountone', 'block_workplanner')
                : get_string('competencycount', 'block_workplanner', $count),
            'competencies' => $competencies,
            'hassuggestions' => !empty($suggestions),
            'suggestions' => $suggestions,
        ];
    }

    /**
     * Exports an activity as an entry of the week plan or the later area.
     *
     * @param array $item
     * @param bool $isdeadline True for the teacher's deadline, false for the user's plan.
     * @return array
     */
    private function export_entry(array $item, bool $isdeadline): array {
        $period = !$isdeadline && $item['plan'] ? $this->plan_period($item['plan']) : 0;
        return [
            'cmid' => $item['cmid'],
            'courseid' => $item['courseid'],
            'name' => $item['name'],
            'url' => $item['url'],
            'hasurl' => $item['url'] !== '',
            'coursename' => $item['coursename'],
            'colorindex' => $item['colorindex'],
            'isdeadline' => $isdeadline,
            'deadlinetext' => $isdeadline
                ? get_string('deadlineat', 'block_workplanner', userdate($item['due'], get_string('strftimetime', 'langconfig')))
                : '',
            'hasperiod' => $period > 0,
            'periodtext' => $period > 0 ? get_string('periodshort', 'block_workplanner', $period) : '',
            'isdone' => $item['isdone'],
            'isawaiting' => $item['isawaiting'],
            'candrag' => !$isdeadline && !$item['isdone'] && !$item['isawaiting'],
        ];
    }

    /**
     * Returns the label of a week, for example "19 October – 25 October 2026".
     *
     * @param week $week
     * @return string
     */
    private function week_label(week $week): string {
        $days = $week->get_days();
        return get_string('weeklabel', 'block_workplanner', (object) [
            'from' => userdate($days[0], get_string('strftimedateshort', 'langconfig')),
            'to' => userdate($days[6], get_string('strftimedate', 'langconfig')),
        ]);
    }

    /**
     * Returns the formatted name of a course as plain text.
     *
     * @param \stdClass $course
     * @return string
     */
    private function course_name(\stdClass $course): string {
        return format_string($course->fullname, true, [
            'context' => \context_course::instance($course->id),
            'escape' => false,
        ]);
    }

    /**
     * Returns the user's own grades for the activities of a course.
     *
     * Only grades the user may see are returned: the course shows grades to participants,
     * the user may view grades, and neither the grade item nor the grade is hidden.
     * Visibility is decided by the gradebook; the planner only reads it.
     *
     * @param \stdClass $course
     * @param \course_modinfo $modinfo
     * @return array List of activity name and grade text, in course order.
     */
    private function get_grades(\stdClass $course, \course_modinfo $modinfo): array {
        global $DB;

        $context = \context_course::instance($course->id);
        if (empty($course->showgrades) || !has_capability('moodle/grade:view', $context, $this->userid)) {
            return [];
        }
        $items = $DB->get_records(
            'grade_items',
            ['courseid' => $course->id, 'itemtype' => 'mod', 'itemnumber' => 0],
            '',
            'id, itemmodule, iteminstance'
        );
        $graded = [];
        foreach ($items as $item) {
            $instances = $modinfo->get_instances_of($item->itemmodule);
            $cm = $instances[$item->iteminstance] ?? null;
            if ($cm && $cm->uservisible && !$cm->deletioninprogress) {
                $graded[(int) $cm->id] = $cm;
            }
        }

        $grades = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!isset($graded[$cm->id])) {
                continue;
            }
            $info = grade_get_grades($course->id, 'mod', $cm->modname, $cm->instance, $this->userid);
            $item = $info->items[0] ?? null;
            $grade = $item->grades[$this->userid] ?? null;
            if (!$item || !empty($item->hidden) || !$grade || $grade->grade === null || !empty($grade->hidden)) {
                continue;
            }
            $grades[] = [
                'name' => $cm->get_formatted_name(['escape' => false]),
                'grade' => trim(strip_tags((string) ($grade->str_long_grade ?? $grade->str_grade))),
            ];
        }
        return $grades;
    }

    /**
     * Formats a point in time as short date and time.
     *
     * @param int $time
     * @return string
     */
    private function date_time(int $time): string {
        return userdate($time, get_string('strftimedatetimeshort', 'langconfig'));
    }

    /**
     * Formats a day as weekday and date, for example "Wed, 21 October".
     *
     * @param int $day
     * @return string
     */
    private function short_date(int $day): string {
        return userdate($day, '%a') . ', ' . userdate($day, get_string('strftimedateshort', 'langconfig'));
    }
}
