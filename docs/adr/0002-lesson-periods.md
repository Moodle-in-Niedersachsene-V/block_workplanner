# ADR 0002: Lesson periods, views and the learner's timetable

## Status

Accepted (build 2026102011).

## Context

Learners asked to plan by lessons, not only by day, and the seven-day overview scrolls
sideways in a narrow block.

## Decision

- The school sets its lesson periods once as a site setting (`block_workplanner/periods`,
  one line `number | start | end`). Periods apply from Monday to Friday. An empty value
  switches them off. Invalid lines are refused on saving (`admin\setting_periods`).
- A day plan may carry a lesson period (`block_workplanner_plan.lessonperiod`, 0 = whole day; not "period", which MariaDB reserves).
  `set_plan` refuses periods that are not in the grid. Plans whose period was removed
  from the grid later count as whole-day plans.
- Each learner may enter their own timetable (`block_workplanner_timetable`): one course
  per weekday and period, limited to the courses of their planner. The form is a
  `core_form\dynamic_form` in the user context and needs `block/workplanner:plan`.
- The week plan has three views: overview, week with lessons, day. The choice is the user
  preference `block_workplanner_view`. In a block narrower than 44rem the browser shows
  the day view without changing the preference.
- `get_planner` returns all three views at once, so switching views needs no request.

## Consequences

- The plan menu can suggest the next lessons of a task's course.
- The timetable is personal data: exported and deleted through the privacy API, removed
  with the course or the user.
