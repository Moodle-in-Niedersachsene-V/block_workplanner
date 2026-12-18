# Work planner (block_workplanner)

A dashboard block for learners. It collects the activities of all their courses and
helps them plan their work.

- **My tasks** in three views: *By deadline* (overdue, this week, next week, later),
  *Learning path* (steps in order, the next step highlighted) and *Free* (materials
  without a deadline and outside a learning path).
- **My week plan** in three views:
  - *Overview*: seven days with the teachers' deadlines.
  - *Week with lessons*: the school week as a timetable, one row per lesson period and a
    row "Outside lessons".
  - *Day*: one day with its lesson periods, with buttons for the previous and next day.
    In a narrow block (for example on a phone) the planner shows this view automatically.

  Learners drag activities onto a day or a lesson, or use the "Plan" menu, which also
  works with the keyboard and on touch screens. The planner remembers the chosen view.
- **Learning information**: when one course is chosen, the planner shows the learning
  information of its sections (goals, requirements, time frame) that another plugin such as
  the course assistant provides through the hook (`add_sectioninfo`). With a section chosen
  it is opened; the text is cleaned with `format_text()`.
- **Waiting for a grade**: a submitted assignment that has no (released) grade yet shows
  "Submitted, waiting for grade" instead of "Done", even if its completion rule is the
  submission. Group submissions are not considered.
- **Course and section selection**: learners show all courses or one course; for one
  course they can also choose a section. Progress always covers the whole course.
- **My timetable**: learners enter which of their courses takes place in which lesson.
  The course then appears in the lesson cells, and the "Plan" menu of a task suggests the
  next three lessons of its course.
- **Later**: a place for activities without a fixed day.
- **My learning progress** per course, from activity completion.
- **My competencies** and **information from your teachers**, provided by other plugins
  through a hook (see below).

**Way back:** when a learner opens an activity from the planner, the pages of that course
show a notice with a button back to the planner. Landing on the course page from an
activity (for example after "Save and return to course") returns to the planner directly.
The mark lives only in the browser tab (session storage) and expires after three hours.

Plans are private to the learner. Courses the user can edit are not shown, so teachers
do not see their own courses as tasks.

## Requirements

- Moodle 5.0 or later
- PHP 8.2, 8.3 or 8.4
- MariaDB, MySQL or PostgreSQL

## Installation

1. Unzip the plugin into `blocks/workplanner` (Moodle 5.1 and later:
   `public/blocks/workplanner`).
2. Visit *Site administration > Notifications* to complete the installation.
3. Add the block to the default dashboard (*Site administration > Appearance >
   Default Dashboard page*), in the main content region, and reset the dashboards
   for all users if it should appear for everyone.

## Settings

*Site administration > Plugins > Blocks > Work planner > Lesson periods*: one lesson
period per line in the form `number | start | end`, for example:

```
1 | 07:55 | 08:40
2 | 08:40 | 09:25
3 | 09:45 | 10:30
```

The periods apply from Monday to Friday. The default has eight periods from 08:00. An
empty field switches lesson periods off; the planner then offers only the overview and the
day view. A setting with a wrong line is not saved, and the error names the line.

A deadline appears in the lesson period that contains its time; deadlines outside all
periods (for example at 23:59) appear in the row "Outside lessons".

## Where the data comes from

| Section | Source |
|---|---|
| Deadlines | Activity dates (for example due date, close time), else the expected completion date |
| Learning paths | Access restrictions "requires completion of" or "requires grade in" another activity |
| Free | Activities without a deadline and outside a learning path |
| Text and media areas | Shown only with completion tracking (for example an embedded video ticked off by hand); they link to their place on the course page |
| Progress | Activity completion |
| Competencies, teacher information, notes | Other plugins through the hook |

## Hook for other plugins

Plugins add data through `\block_workplanner\hook\extend_planner`. Register a callback
in your plugin's `db/hooks.php`:

```php
$callbacks = [
    [
        'hook' => \block_workplanner\hook\extend_planner::class,
        'callback' => \local_example\hook_callbacks::class . '::extend_planner',
    ],
];
```

The callback receives the hook with `$hook->userid` and `$hook->courseids` and may call
`add_info()`, `add_note()` and `add_competency()`. All texts are plain text. See
`docs/adr/0001-planner-hook.md` for the contract.

## Capabilities

| Capability | Default | Purpose |
|---|---|---|
| `block/workplanner:myaddinstance` | Authenticated user | Add the block to the own dashboard |
| `block/workplanner:addinstance` | Manager | Add the block |
| `block/workplanner:view` | Authenticated user | See the own planner |
| `block/workplanner:plan` | Authenticated user | Plan own activities |

## Privacy

The plugin stores one record per planned activity (user, course, activity, day or
"later", lesson period and times) and the user's own timetable (user, weekday, lesson
period, course and time). It also keeps three user preferences: the chosen course, section and view of the week
plan. Data export and deletion are implemented through the privacy API.
Plans are removed when the activity, the course or the user is deleted; timetable entries
when the course or the user is deleted.

## License

2026 Moodle in Niedersachsen e. V.

This program is free software: you can redistribute it and/or modify it under the terms
of the GNU General Public License as published by the Free Software Foundation, either
version 3 of the License, or (at your option) any later version.
