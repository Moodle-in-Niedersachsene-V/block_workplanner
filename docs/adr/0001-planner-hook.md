# ADR 0001: Data from other plugins through a hook

## Status

Accepted (build 2026102001).

## Context

Teacher information, notes on activities and competencies come from other plugins, for
example local_kursassistent. The planner must not depend on them: it has to work alone
and with any number of providers.

## Decision

The planner dispatches its own hook `\block_workplanner\hook\extend_planner` once per
page view or `get_planner` call. The hook carries the user id and the ids of the shown
courses. Callbacks may call:

- `add_info(int $courseid, string $text, string $authorname, int $timecreated)`
- `add_note(int $cmid, string $text)`
- `add_competency(int $cmid, int $competencyid, string $title)`
- `add_sectioninfo(int $courseid, int $sectionid, string $text, int $format = FORMAT_HTML,
  string $authorname = '', int $timemodified = 0)` (since build 2026102017)

All texts are plain text, which the planner escapes in the templates, except the learning
information of a section: it is formatted text (for example from a text editor), which the
planner cleans with `format_text()` in the course context. Embedded file links must already be
rewritten with `file_rewrite_pluginfile_urls()`. Data for courses
outside `courseids` is ignored. Callbacks check their own permissions and must be fast,
since they run on every dashboard view.

## Consequences

- No dependency in `version.php`; providers depend on the planner, not the other way.
- Providers return plain text only, so no HTML from other plugins reaches the dashboard.
