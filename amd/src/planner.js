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

/**
 * Work planner on the dashboard: drag and drop, the plan menu, the views of the week plan,
 * the week and day navigation and the user's timetable.
 *
 * After every change the planner data is loaded again and the regions marked with
 * data-template are rendered from the same templates the server uses. In a narrow block
 * the week plan always shows the day view, since seven columns do not fit.
 *
 * @module     block_workplanner/planner
 * @copyright  2026 Moodle in Niedersachsen e. V.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getPlanner, setPlan} from 'block_workplanner/repository';
import Templates from 'core/templates';
import Notification from 'core/notification';
import Pending from 'core/pending';
import ModalForm from 'core_form/modalform';
import {getString} from 'core/str';
import {setUserPreference} from 'core_user/repository';
import {remember, forget} from 'block_workplanner/return';

const SELECTORS = {
    REGIONS: '[data-template]',
    WEEKREGION: '[data-region="week"]',
    STATUS: '[data-region="status"]',
    INFOS: '[data-region="infos-section"]',
    SECTIONINFOS: '[data-region="sectioninfos-section"]',
    COURSE: '[data-action="course"]',
    SECTION: '[data-action="section"]',
    DRAGGABLE: '[data-draggable="true"]',
    DROPZONE: '[data-dropzone="true"]',
    PLAN: '[data-action="plan"]',
    ACTIVITY: 'a[data-courseid]',
    WEEK: '[data-action="week"]',
    DAY: '[data-action="day"]',
    VIEW: '[data-action="view"]',
    TIMETABLE: '[data-action="timetable"]',
};

const CLASSES = {
    DRAGGING: 'block_workplanner-dragging',
    OVER: 'block_workplanner-over',
    NARROW: 'block_workplanner-narrow',
};

/** @type {Number} Width in pixels below which the week plan shows the day view. */
const NARROW_WIDTH = 704;

/** @type {WeakMap<HTMLElement, Object>} Last planner data of each planner, to render a view again without loading. */
const lastData = new WeakMap();

/**
 * Returns the view of the week plan to show: the user's choice, or the day view in a narrow block.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @returns {String} overview, periods or day.
 */
const shownView = (root) => (root.classList.contains(CLASSES.NARROW) ? 'day' : root.dataset.view);

/**
 * Builds the template context for the shown view.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Object} data Result of block_workplanner_get_planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 * @returns {Object}
 */
const buildContext = (root, data, canPlan) => {
    const view = shownView(root);
    return {
        ...data,
        rootid: root.id,
        canplan: canPlan,
        isoverview: view === 'overview',
        isperiods: view === 'periods' && data.hasperiods,
        isday: view === 'day' || (view === 'periods' && !data.hasperiods),
    };
};

/**
 * Marks the chosen view in the view switch.
 *
 * @param {HTMLElement} root Root element of the planner.
 */
const markView = (root) => {
    root.querySelectorAll(SELECTORS.VIEW).forEach((button) => {
        const active = button.dataset.view === root.dataset.view;
        button.classList.toggle('active', active);
        button.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
};

/**
 * Renders regions of the planner again.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Object} data Result of block_workplanner_get_planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 * @param {String} selector Regions to render.
 * @returns {Promise}
 */
const render = (root, data, canPlan, selector = SELECTORS.REGIONS) => {
    lastData.set(root, data);
    const context = buildContext(root, data, canPlan);
    root.dataset.weekstart = data.weekstart;
    root.dataset.courseid = data.courseid;
    root.dataset.sectionid = data.sectionid;
    root.dataset.day = data.dayview.day;
    root.querySelector(SELECTORS.INFOS).hidden = !data.hasinfos;
    root.querySelector(SELECTORS.SECTIONINFOS).hidden = !data.hassectioninfos;
    const regions = Array.from(root.querySelectorAll(selector));
    return Promise.all(regions.map((region) => Templates.renderForPromise(region.dataset.template, context)
        .then(({html, js}) => {
            Templates.replaceNodeContents(region, html, js);
            return region;
        })
    ));
};

/**
 * Waits for a request, loads the planner, renders it and announces the result.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 * @param {Promise} request Request to wait for first.
 * @param {Number} weekstart Any time within the week to show.
 * @param {Number} day Any time on the day of the day view, 0 for the default day; it also chooses the week.
 * @param {String} message Key of the string announced to screen readers.
 * @returns {Promise}
 */
const refresh = (root, canPlan, request, weekstart, day, message) => {
    const pending = new Pending('block_workplanner/refresh');
    return request
        .then(() => getPlanner(weekstart, Number(root.dataset.courseid), day, Number(root.dataset.sectionid || 0)))
        .then((data) => render(root, data, canPlan))
        .then(() => getString(message, 'block_workplanner'))
        .then((text) => {
            root.querySelector(SELECTORS.STATUS).textContent = text;
            return text;
        })
        .catch(Notification.exception)
        .finally(() => pending.resolve());
};

/**
 * Loads the planner again for the shown week and day after a change.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 * @param {Promise} request Request to wait for first.
 * @param {String} message Key of the string announced to screen readers.
 * @returns {Promise}
 */
const reload = (root, canPlan, request, message) => refresh(
    root,
    canPlan,
    request,
    Number(root.dataset.weekstart),
    Number(root.dataset.day || 0),
    message
);

/**
 * Plans an activity and shows the changed planner.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 * @param {HTMLElement} target Button or drop target with data-slot, data-day and data-period.
 * @param {Number} cmid Course module id of the activity.
 * @returns {Promise}
 */
const plan = (root, canPlan, target, cmid) => reload(
    root,
    canPlan,
    setPlan(cmid, target.dataset.slot, Number(target.dataset.day || 0), Number(target.dataset.period || 0)),
    'planupdated'
);

/**
 * Shows only the chosen course, or all courses, and remembers the choice for the next visit.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 * @param {Number} courseid Course to show, 0 for all courses.
 * @returns {Promise}
 */
const selectCourse = (root, canPlan, courseid) => {
    root.dataset.courseid = courseid;
    root.dataset.sectionid = 0;
    const saved = Promise.all([
        setUserPreference('block_workplanner_course', courseid),
        setUserPreference('block_workplanner_section', 0),
    ]);
    return reload(root, canPlan, saved, 'courseloaded');
};

/**
 * Shows only the chosen section of the chosen course, or all sections, and remembers the choice for the next visit.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 * @param {Number} sectionid Section to show, 0 for all sections.
 * @returns {Promise}
 */
const selectSection = (root, canPlan, sectionid) => {
    root.dataset.sectionid = sectionid;
    return reload(root, canPlan, setUserPreference('block_workplanner_section', sectionid), 'sectionloaded');
};

/**
 * Switches the view of the week plan and remembers it for the next visit.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 * @param {String} view overview, periods or day.
 * @returns {Promise}
 */
const selectView = (root, canPlan, view) => {
    root.dataset.view = view;
    markView(root);
    const pending = new Pending('block_workplanner/view');
    const data = lastData.get(root);
    const shown = data ? render(root, data, canPlan, SELECTORS.WEEKREGION) : reload(root, canPlan, Promise.resolve(), 'viewloaded');
    return Promise.all([shown, setUserPreference('block_workplanner_view', view)])
        .then(() => getString('viewloaded', 'block_workplanner'))
        .then((text) => {
            root.querySelector(SELECTORS.STATUS).textContent = text;
            return text;
        })
        .catch(Notification.exception)
        .finally(() => pending.resolve());
};

/**
 * Opens the form for the user's timetable and shows the planner again after saving.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 * @param {HTMLElement} button Button that opened the form; it gets the focus back.
 */
const editTimetable = (root, canPlan, button) => {
    const form = new ModalForm({
        formClass: 'block_workplanner\\form\\timetable',
        args: {},
        modalConfig: {title: getString('timetable', 'block_workplanner'), large: true},
        returnFocus: button,
    });
    form.addEventListener(form.events.FORM_SUBMITTED, () => reload(root, canPlan, Promise.resolve(), 'timetablesaved'));
    form.show();
};

/**
 * Removes the highlight from all drop targets.
 *
 * @param {HTMLElement} root Root element of the planner.
 */
const clearHighlight = (root) => {
    root.querySelectorAll('.' + CLASSES.OVER).forEach((zone) => zone.classList.remove(CLASSES.OVER));
};

/**
 * Handles clicks on activities, the plan menu, the remove buttons, the navigation, the view switch and the timetable.
 *
 * A click on an activity marks the way back to the planner.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 */
const registerClicks = (root, canPlan) => {
    root.addEventListener('click', (e) => {
        const activity = e.target.closest(SELECTORS.ACTIVITY);
        if (activity) {
            remember(Number(activity.dataset.courseid));
            return;
        }
        const planButton = e.target.closest(SELECTORS.PLAN);
        if (planButton && canPlan) {
            e.preventDefault();
            plan(root, canPlan, planButton, Number(planButton.dataset.cmid));
            return;
        }
        const weekButton = e.target.closest(SELECTORS.WEEK);
        if (weekButton) {
            e.preventDefault();
            refresh(root, canPlan, Promise.resolve(), Number(weekButton.dataset.weekstart), 0, 'weekloaded');
            return;
        }
        const dayButton = e.target.closest(SELECTORS.DAY);
        if (dayButton) {
            e.preventDefault();
            const day = Number(dayButton.dataset.day);
            refresh(root, canPlan, Promise.resolve(), day, day, 'dayloaded');
            return;
        }
        const viewButton = e.target.closest(SELECTORS.VIEW);
        if (viewButton) {
            e.preventDefault();
            selectView(root, canPlan, viewButton.dataset.view);
            return;
        }
        const timetableButton = e.target.closest(SELECTORS.TIMETABLE);
        if (timetableButton && canPlan) {
            e.preventDefault();
            editTimetable(root, canPlan, timetableButton);
        }
    });
};

/**
 * Handles the course and section selection. The section selection is rendered again with every change.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 */
const registerCourseSelection = (root, canPlan) => {
    root.addEventListener('change', (e) => {
        if (e.target.matches(SELECTORS.COURSE)) {
            selectCourse(root, canPlan, Number(e.target.value));
        } else if (e.target.matches(SELECTORS.SECTION)) {
            selectSection(root, canPlan, Number(e.target.value));
        }
    });
};

/**
 * Lets the user drag activities onto a day or a lesson period, into the later area or back into the task list.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 */
const registerDragAndDrop = (root, canPlan) => {
    root.addEventListener('dragstart', (e) => {
        const item = e.target.closest(SELECTORS.DRAGGABLE);
        if (!item) {
            return;
        }
        e.dataTransfer.setData('text/plain', item.dataset.cmid);
        e.dataTransfer.effectAllowed = 'move';
        item.classList.add(CLASSES.DRAGGING);
    });

    root.addEventListener('dragend', (e) => {
        const item = e.target.closest(SELECTORS.DRAGGABLE);
        if (item) {
            item.classList.remove(CLASSES.DRAGGING);
        }
        clearHighlight(root);
    });

    root.addEventListener('dragover', (e) => {
        const zone = e.target.closest(SELECTORS.DROPZONE);
        if (!zone) {
            return;
        }
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        zone.classList.add(CLASSES.OVER);
    });

    root.addEventListener('dragleave', (e) => {
        const zone = e.target.closest(SELECTORS.DROPZONE);
        if (zone && !zone.contains(e.relatedTarget)) {
            zone.classList.remove(CLASSES.OVER);
        }
    });

    root.addEventListener('drop', (e) => {
        const zone = e.target.closest(SELECTORS.DROPZONE);
        if (!zone) {
            return;
        }
        e.preventDefault();
        clearHighlight(root);
        const cmid = parseInt(e.dataTransfer.getData('text/plain'), 10);
        if (!cmid) {
            return;
        }
        plan(root, canPlan, zone, cmid);
    });
};

/**
 * Shows the day view while the block is narrow and the chosen view again when it is wide.
 *
 * @param {HTMLElement} root Root element of the planner.
 * @param {Boolean} canPlan Whether the user may plan activities.
 */
const registerNarrowLayout = (root, canPlan) => {
    if (typeof ResizeObserver === 'undefined') {
        return;
    }
    const observer = new ResizeObserver((observed) => {
        const narrow = observed[0].contentRect.width < NARROW_WIDTH;
        if (narrow === root.classList.contains(CLASSES.NARROW)) {
            return;
        }
        root.classList.toggle(CLASSES.NARROW, narrow);
        if (root.dataset.view === 'day') {
            return;
        }
        const data = lastData.get(root);
        if (data) {
            render(root, data, canPlan, SELECTORS.WEEKREGION).catch(Notification.exception);
        } else {
            reload(root, canPlan, Promise.resolve(), 'viewloaded');
        }
    });
    observer.observe(root);
};

/**
 * Starts the planner.
 *
 * @param {String} rootId Id of the root element.
 * @param {Boolean} canPlan Whether the user may plan activities.
 */
export const init = (rootId, canPlan) => {
    const root = document.getElementById(rootId);
    if (!root) {
        return;
    }
    forget();
    registerClicks(root, canPlan);
    registerCourseSelection(root, canPlan);
    if (canPlan) {
        registerDragAndDrop(root, canPlan);
    }
    registerNarrowLayout(root, canPlan);
};
