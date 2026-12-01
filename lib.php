<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * mod_journal lib file
 *
 * @package    mod_journal
 * @copyright  2014 David Monllao <david.monllao@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** Event type of the calendar event for the opening of a journal. */
define('JOURNAL_EVENT_TYPE_OPEN', 'open');

/** Event type of the calendar event for the closing of a journal. */
define('JOURNAL_EVENT_TYPE_CLOSE', 'close');

/**
 * Given an object containing all the necessary data,
 * (defined by the form in mod.html) this function
 * will create a new instance and return the id number
 * of the new instance.
 * @param object $journal Object containing required journal properties
 * @return int Journal ID
 */
function journal_add_instance($journal) {
    global $DB;

    $journal->timemodified = time();

    $journal->notifyteachers = journal_clean_notify_teachers($journal->notifyteachers ?? null);
    $journal->minwords = max(0, (int) ($journal->minwords ?? 0));
    $journal->maxwords = max(0, (int) ($journal->maxwords ?? 0));
    $journal->remindbefore = max(0, (int) ($journal->remindbefore ?? 0));
    // Checkbox handling: Use !empty to ensure 0 is saved as 0.
    $journal->notifystudents = !empty($journal->notifystudents) ? 1 : 0;

    $journal->id = $DB->insert_record('journal', $journal);

    journal_grade_item_update($journal);
    journal_set_events($journal);

    $completiontimeexpected = !empty($journal->completionexpected) ? $journal->completionexpected : null;
    \core_completion\api::update_completion_date_event(
        $journal->coursemodule,
        'journal',
        $journal->id,
        $completiontimeexpected
    );

    return $journal->id;
}

/**
 * Given an object containing all the necessary data,
 * (defined by the form in mod.html) this function
 * will update an existing instance with new data.
 * @param object $journal Object containing required journal properties
 * @return boolean True if successful
 */
function journal_update_instance($journal) {
    global $DB;

    $journal->timemodified = time();
    $journal->id = $journal->instance;

    $journal->notifyteachers = journal_clean_notify_teachers($journal->notifyteachers ?? null);
    $journal->minwords = max(0, (int) ($journal->minwords ?? 0));
    $journal->maxwords = max(0, (int) ($journal->maxwords ?? 0));
    $journal->remindbefore = max(0, (int) ($journal->remindbefore ?? 0));
    // Checkbox handling: Use !empty to ensure 0 is saved as 0.
    $journal->notifystudents = !empty($journal->notifystudents) ? 1 : 0;

    $result = $DB->update_record('journal', $journal);

    journal_grade_item_update($journal);
    journal_set_events($journal);

    journal_update_grades($journal, 0, false);

    $completiontimeexpected = !empty($journal->completionexpected) ? $journal->completionexpected : null;
    \core_completion\api::update_completion_date_event(
        $journal->coursemodule,
        'journal',
        $journal->id,
        $completiontimeexpected
    );

    return $result;
}

/**
 * Given an ID of an instance of this module,
 * this function will permanently delete the instance
 * nd any data that depends on it.
 * @param int $id Journal ID
 * @return boolean True if successful
 */
function journal_delete_instance($id) {
    global $DB;

    $result = true;

    if (!$journal = $DB->get_record('journal', ['id' => $id])) {
        return false;
    }

    // Delete grade item from Gradebook.
    journal_grade_item_delete($journal);

    // Delete the completion date event and the area files associated with module context.
    if ($cm = get_coursemodule_from_instance('journal', $id)) {
        \core_completion\api::update_completion_date_event($cm->id, 'journal', $id, null);
        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'mod_journal', 'feedback');
        $fs->delete_area_files($context->id, 'mod_journal', 'entry');
    }

    $DB->delete_records('event', ['modulename' => 'journal', 'instance' => $journal->id]);

    if (!$DB->delete_records('journal_entries', ['journal' => $journal->id])) {
        $result = false;
    }

    if (!$DB->delete_records('journal', ['id' => $journal->id])) {
        $result = false;
    }

    return $result;
}

/**
 * List of feature supported
 *
 * @param int $feature Feature constant
 * @return bool|null True if feature is supported, falsy if it is not
 */
function journal_supports($feature) {
    if (
        defined('FEATURE_MOD_PURPOSE')
        && defined('MOD_PURPOSE_COLLABORATION')
        && $feature === FEATURE_MOD_PURPOSE
    ) {
        return MOD_PURPOSE_COLLABORATION;
    }

    // For versions of Moodle prior to 5.1, we need to define that constant here.
    if (!defined('FEATURE_MOD_OTHERPURPOSE')) {
        define('FEATURE_MOD_OTHERPURPOSE', 'mod_otherpurpose');
    }

    switch ($feature) {
        case FEATURE_MOD_INTRO:
            return true;
        case FEATURE_GRADE_HAS_GRADE:
            return true;
        case FEATURE_GRADE_OUTCOMES:
            return false;
        case FEATURE_RATE:
            return false;
        case FEATURE_GROUPS:
            return true;
        case FEATURE_GROUPINGS:
            return true;
        case FEATURE_COMPLETION_TRACKS_VIEWS:
            return true;
        case FEATURE_COMPLETION_HAS_RULES:
            return true;
        case FEATURE_BACKUP_MOODLE2:
            return true;
        case FEATURE_SHOW_DESCRIPTION:
            return true;
        case FEATURE_MOD_OTHERPURPOSE:
            return MOD_PURPOSE_ASSESSMENT;
        default:
            return null;
    }
}

/**
 * Return list of actions for the view
 *
 * @return array Array of actions
 */
function journal_get_view_actions() {
    return ['view', 'view all', 'view responses'];
}

/**
 * Return list of actions for the post method
 *
 * @return array Array of actions
 */
function journal_get_post_actions() {
    return ['add entry', 'update entry', 'update feedback'];
}


/**
 * User outline
 *
 * @param stdClass $course Course object
 * @param stdClass $user User object
 * @param stdClass $mod Mod object
 * @param stdClass $journal Journal object
 * @return stdClass|null User outline object or null
 */
function journal_user_outline($course, $user, $mod, $journal) {
    global $DB;

    if ($entry = $DB->get_record('journal_entries', ['userid' => $user->id, 'journal' => $journal->id])) {
        // Cast to string to prevent PHP 8.1 null deprecation notice in preg_split.
        $text = isset($entry->text) ? (string) $entry->text : '';

        $result = new \stdClass();
        $result->info = journal_get_printable_count($text);
        $result->time = $entry->modified;
        return $result;
    }
    return null;
}

/**
 * User complete check
 *
 * @param stdClass $course Course object
 * @param stdClass $user User object
 * @param stdClass $mod Mod object
 * @param stdClass $journal Journal object
 * @return void
 */
function journal_user_complete($course, $user, $mod, $journal) {
    global $DB, $OUTPUT;

    if ($entry = $DB->get_record('journal_entries', ['userid' => $user->id, 'journal' => $journal->id])) {
        echo $OUTPUT->box_start();

        if ($entry->modified) {
            echo html_writer::tag('p', get_string('lastedited') . ': ' . userdate($entry->modified), ['class' => 'small']);
        }
        if ($entry->text) {
            echo journal_format_entry_text($entry, $course, $mod);
        }
        if ($entry->teacher) {
            $grades = make_grades_menu($journal->grade);
            journal_print_feedback($course, $entry, $grades);
        }

        echo $OUTPUT->box_end();
    } else {
        print_string('noentry', 'journal');
    }
}

/**
 * Given a course and a time, this module should find recent activity
 * that has occurred in journal activities and print it out.
 * Return true if there was output, or false if there was none.
 *
 * @param stdClass $course
 * @param bool $viewfullnames
 * @param int $timestart
 * @return bool
 */
function journal_print_recent_activity($course, $viewfullnames, $timestart) {
    global $CFG, $USER, $DB, $OUTPUT;

    if (!get_config('journal', 'showrecentactivity')) {
        return false;
    }

    $dbparams = [$timestart, $course->id, 'journal'];
    $userfieldsapi = \core_user\fields::for_userpic();
    $namefields = $userfieldsapi->get_sql('u', false, '', 'userid', false)->selects;
    $sql = "SELECT je.id, je.modified, cm.id AS cmid, $namefields
         FROM {journal_entries} je
              JOIN {journal} j         ON j.id = je.journal
              JOIN {course_modules} cm ON cm.instance = j.id
              JOIN {modules} md        ON md.id = cm.module
              JOIN {user} u            ON u.id = je.userid
         WHERE je.modified > ? AND
               j.course = ? AND
               md.name = ?
         ORDER BY je.modified ASC
    ";

    $newentries = $DB->get_records_sql($sql, $dbparams);

    if (empty($newentries)) {
        return false;
    }

    $modinfo = get_fast_modinfo($course);
    $show = [];

    foreach ($newentries as $anentry) {
        if (!array_key_exists($anentry->cmid, $modinfo->get_cms())) {
            continue;
        }
        $cm = $modinfo->get_cm($anentry->cmid);

        if (!$cm->uservisible) {
            continue;
        }
        if ($anentry->userid == $USER->id) {
            $show[] = $anentry;
            continue;
        }
        $context = \context_module::instance($anentry->cmid);

        // Only teachers can see other students entries.
        if (!has_capability('mod/journal:manageentries', $context)) {
            continue;
        }

        $groupmode = groups_get_activity_groupmode($cm, $course);

        if (
            $groupmode == SEPARATEGROUPS &&
            !has_capability('moodle/site:accessallgroups', $context)
        ) {
            if (isguestuser()) {
                // Shortcut - guest user does not belong into any group.
                continue;
            }

            // This will be slow - show only users that share group with me in this cm.
            if (!$modinfo->get_groups($cm->groupingid)) {
                continue;
            }
            $usersgroups = groups_get_all_groups($course->id, $anentry->userid, $cm->groupingid);
            if (is_array($usersgroups)) {
                $usersgroups = array_keys($usersgroups);
                $intersect = array_intersect($usersgroups, $modinfo->get_groups($cm->groupingid));
                if (empty($intersect)) {
                    continue;
                }
            }
        }
        $show[] = $anentry;
    }

    if (empty($show)) {
        return false;
    }

    echo $OUTPUT->heading(get_string('newjournalentries', 'journal') . ':', 3);

    foreach ($show as $submission) {
        $cm = $modinfo->get_cm($submission->cmid);
        $context = \context_module::instance($submission->cmid);
        if (has_capability('mod/journal:manageentries', $context)) {
            $link = $CFG->wwwroot . '/mod/journal/report.php?id=' . $cm->id;
        } else {
            $link = $CFG->wwwroot . '/mod/journal/view.php?id=' . $cm->id;
        }
        print_recent_activity_note(
            $submission->modified,
            $submission,
            $cm->name,
            $link,
            false,
            $viewfullnames
        );
    }
    return true;
}

/**
 * This function returns true if a scale is being used by one journal
 * @param int $journalid Journal ID
 * @param int $scaleid Scale ID
 * @return boolean True if a scale is being used by one journal
 */
function journal_scale_used($journalid, $scaleid) {
    global $DB;
    $return = false;

    $rec = $DB->get_record('journal', ['id' => $journalid, 'grade' => -$scaleid]);

    if (!empty($rec) && !empty($scaleid)) {
        $return = true;
    }

    return $return;
}

/**
 * Checks if scale is being used by any instance of journal
 * This is used to find out if scale used anywhere
 * @param int $scaleid Scale id
 * @return boolean True if the scale is used by any journal
 */
function journal_scale_used_anywhere($scaleid) {
    global $DB;

    if ($scaleid && $DB->get_records('journal', ['grade' => -$scaleid])) {
        return true;
    } else {
        return false;
    }
}

/**
 * Implementation of the function for printing the form elements that control
 * whether the course reset functionality affects the journal.
 *
 * @param object $mform form passed by reference
 */
function journal_reset_course_form_definition(&$mform) {
    $mform->addElement('header', 'journalheader', get_string('modulenameplural', 'journal'));
    $mform->addElement('advcheckbox', 'reset_journal', get_string('removemessages', 'journal'));
}

/**
 * Course reset form defaults.
 *
 * @param object $course Course object
 * @return array Array with defaults
 */
function journal_reset_course_form_defaults($course) {
    return ['reset_journal' => 1];
}

/**
 * Removes all entries
 *
 * @param object $data Data array
 */
function journal_reset_userdata($data) {
    global $CFG, $DB;

    $status = [];
    if (!empty($data->reset_journal)) {
        $module = $DB->get_record('modules', ['name' => 'journal']);
        $fs = get_file_storage();

        $sql = 'SELECT j.id
                FROM {journal} j
                WHERE j.course = :courseid';
        $params = ['courseid' => $data->courseid];

        $cmids = $DB->get_fieldset_select(
            'course_modules',
            'id',
            'module = :moduleid AND instance IN (' . $sql . ')',
            array_merge($params, ['moduleid' => $module->id])
        );
        $DB->delete_records_select('journal_entries', "journal IN ($sql)", $params);

        foreach ($cmids as $cmid) {
            $context = \context_module::instance($cmid);
            $fs->delete_area_files($context->id, 'mod_journal', 'feedback');
            $fs->delete_area_files($context->id, 'mod_journal', 'entry');
        }

        // Remove the grades of the deleted entries, unless the whole gradebook is reset anyway.
        if (empty($data->reset_gradebook_grades)) {
            journal_reset_gradebook($data->courseid);
        }

        $status[] = [
            'component' => get_string('modulenameplural', 'journal'),
            'item' => get_string('removeentries', 'journal'),
            'error' => false,
        ];
    }

    // Updating dates - shift may be negative too.
    if (!empty($data->timeshift)) {
        // Any changes to the list of dates that needs to be rolled should be same during course restore and course reset.
        shift_course_mod_dates('journal', ['timeopen', 'timeclose'], $data->timeshift, $data->courseid);
        journal_refresh_events($data->courseid);
        $status[] = [
            'component' => get_string('modulenameplural', 'journal'),
            'item' => get_string('date'),
            'error' => false,
        ];
    }

    return $status;
}

/**
 * Removes all grades from the gradebook of the journals in a course.
 *
 * @param int $courseid Course ID
 */
function journal_reset_gradebook($courseid) {
    global $DB;

    $sql = 'SELECT j.*, cm.idnumber AS cmidnumber
              FROM {journal} j
              JOIN {course_modules} cm ON cm.instance = j.id
              JOIN {modules} m ON m.id = cm.module
             WHERE m.name = :modname AND j.course = :courseid';
    $journals = $DB->get_records_sql($sql, ['modname' => 'journal', 'courseid' => $courseid]);
    foreach ($journals as $journal) {
        journal_grade_item_update($journal, 'reset');
    }
}

/**
 * Get user grade
 *
 * @param stdClass $journal Journal object
 * @param integer $userid User id
 * @return array Array of grades
 */
function journal_get_user_grades($journal, $userid = 0) {
    global $DB;

    $params = [];

    if ($userid) {
        $userstr = 'AND userid = :uid';
        $params['uid'] = $userid;
    } else {
        $userstr = '';
    }

    if (!$journal) {
        return false;
    } else {
        $sql = 'SELECT userid, modified as datesubmitted,
                rating as rawgrade, entrycomment as feedback, teacher as usermodifier, timemarked as dategraded
                FROM {journal_entries}
                WHERE journal = :jid ' . $userstr;
        $params['jid'] = $journal->id;

        $grades = $DB->get_records_sql($sql, $params);

        if ($grades) {
            foreach ($grades as $key => $grade) {
                $grades[$key]->id = $grade->userid;
                // Feedback is always saved from an HTML editor, whatever the format of the entry text.
                $grades[$key]->feedbackformat = FORMAT_HTML;
                if ($grade->rawgrade == -1) {
                    $grades[$key]->rawgrade = null;
                }
            }
        } else {
            return false;
        }

        return $grades;
    }
}


/**
 * Update journal grades in 1.9 gradebook
 *
 * @param object   $journal      if is null, all journals
 * @param int      $userid       if is false al users
 * @param boolean  $nullifnone   return null if grade does not exist
 */
function journal_update_grades($journal = null, $userid = 0, $nullifnone = true) {
    global $CFG, $DB;

    // Workaround for buggy PHP versions.
    if (!function_exists('grade_update')) {
        require_once($CFG->libdir . '/gradelib.php');
    }

    if ($journal != null) {
        if ($grades = journal_get_user_grades($journal, $userid)) {
            journal_grade_item_update($journal, $grades);
        } else if ($userid && $nullifnone) {
            $grade = new \stdClass();
            $grade->userid = $userid;
            $grade->rawgrade = null;
            journal_grade_item_update($journal, $grade);
        } else {
            journal_grade_item_update($journal);
        }
    } else {
        $sql = 'SELECT j.*, cm.idnumber as cmidnumber
                FROM {course_modules} cm
                JOIN {modules} m ON m.id = cm.module
                JOIN {journal} j ON cm.instance = j.id
                WHERE m.name = \'journal\'';
        if ($recordset = $DB->get_records_sql($sql)) {
            foreach ($recordset as $journal) {
                if ($journal->grade != false) {
                    journal_update_grades($journal);
                } else {
                    journal_grade_item_update($journal);
                }
            }
        }
    }
}


/**
 * Create grade item for given journal
 *
 * @param object $journal object with extra cmidnumber
 * @param mixed $grades optional array/object of grade(s); 'reset' means reset grades in gradebook
 * @return int 0 if ok, error code otherwise
 */
function journal_grade_item_update($journal, $grades = null) {
    global $CFG;
    // Workaround for buggy PHP versions.
    if (!function_exists('grade_update')) {
        require_once($CFG->libdir . '/gradelib.php');
    }

    if (property_exists($journal, 'cmidnumber')) {
        $params = ['itemname' => $journal->name, 'idnumber' => $journal->cmidnumber];
    } else {
        $params = ['itemname' => $journal->name];
    }

    if ($journal->grade > 0) {
        $params['gradetype'] = GRADE_TYPE_VALUE;
        $params['grademax'] = $journal->grade;
        $params['grademin'] = 0;
        $params['multfactor'] = 1.0;
    } else if ($journal->grade < 0) {
        $params['gradetype'] = GRADE_TYPE_SCALE;
        $params['scaleid'] = -$journal->grade;
    } else {
        $params['gradetype'] = GRADE_TYPE_NONE;
        $params['multfactor'] = 1.0;
    }

    if ($grades === 'reset') {
        $params['reset'] = true;
        $grades = null;
    }

    return grade_update(
        'mod/journal',
        $journal->course,
        'mod',
        'journal',
        $journal->id,
        0,
        $grades,
        $params
    );
}


/**
 * Delete grade item for given journal
 *
 * @param   object   $journal
 * @return  int   Returns GRADE_UPDATE_OK, GRADE_UPDATE_FAILED, GRADE_UPDATE_MULTIPLE or GRADE_UPDATE_ITEM_LOCKE
 */
function journal_grade_item_delete($journal) {
    global $CFG;

    require_once($CFG->libdir . '/gradelib.php');

    return grade_update(
        'mod/journal',
        $journal->course,
        'mod',
        'journal',
        $journal->id,
        0,
        null,
        ['deleted' => 1],
    );
}

/**
 * Return array of users who completed journal
 *
 * @param stdClass $journal Journal object
 * @param int $currentgroup Group id
 * @return array Array of users
 */
function journal_get_users_done($journal, $currentgroup) {
    global $DB;

    $params = [];

    $sql = 'SELECT u.* FROM {journal_entries} j
            JOIN {user} u ON j.userid = u.id ';

    // Group users.
    if ($currentgroup != 0) {
        $sql .= 'JOIN {groups_members} gm ON gm.userid = u.id AND gm.groupid = ?';
        $params[] = $currentgroup;
    }

    $sql .= ' WHERE j.journal=? ORDER BY j.modified DESC';
    $params[] = $journal->id;
    $journals = $DB->get_records_sql($sql, $params);

    $cm = journal_get_coursemodule($journal->id);
    if (!$journals || !$cm) {
        return null;
    }

    $context = \context_module::instance($cm->id);
    $canadd = get_users_by_capability($context, 'mod/journal:addentries', 'u.id');
    $entriesmanager = get_users_by_capability($context, 'mod/journal:manageentries', 'u.id');

    // Remove unenrolled participants and Teachers/Managers.
    foreach ($journals as $key => $user) {
        // Exclude users who can manage entries (Teachers, Admins, Managers) from the completed list.
        if (isset($entriesmanager[$user->id]) || !isset($canadd[$user->id])) {
            unset($journals[$key]);
        }
    }

    return $journals;
}

/**
 * Counts all the journal entries (optionally in a given group)
 * @param stdClass $journal Journal object
 * @param boolean|int|array $groupids Group id or array of ids. 0 or false = see all.
 * @param bool $needsgrading Only count the entries that need grading
 * @return int Number of entries
 */
function journal_count_entries($journal, $groupids = 0, bool $needsgrading = false) {
    global $DB;

    $needsgradingsql = $needsgrading ? ' AND (j.timemarked = 0 OR j.modified > j.timemarked)' : '';

    $cm = journal_get_coursemodule($journal->id);
    $context = \context_module::instance($cm->id);
    $journals = null;

    // Convert single group id to an array containing the group id to
    // process it later in the function.
    if (!is_array($groupids) && $groupids) {
        $groupids = [$groupids];
    }

    if (is_array($groupids) && !empty($groupids)) {
        // How many in a particular group?
        $params = [$journal->id];
        $sqlin = $DB->get_in_or_equal($groupids);

        $sql = "SELECT DISTINCT u.id FROM {journal_entries} j
                JOIN {groups_members} g ON g.userid = j.userid
                JOIN {user} u ON u.id = g.userid
                WHERE j.journal = ? AND g.groupid $sqlin[0]" . $needsgradingsql;
        $journals = $DB->get_records_sql($sql, array_merge($params, $sqlin[1]));
    } else if ($groupids === 0 || $groupids === false) {
        // Count all the entries from the whole course.
        $sql = 'SELECT DISTINCT u.id FROM {journal_entries} j
                JOIN {user} u ON u.id = j.userid
                WHERE j.journal = ?' . $needsgradingsql;
        $journals = $DB->get_records_sql($sql, [$journal->id]);
    }

    if (!$journals) {
        return 0;
    }

    $canadd = get_users_by_capability($context, 'mod/journal:addentries', 'u.id');
    $entriesmanager = get_users_by_capability($context, 'mod/journal:manageentries', 'u.id');

    // Remove unenrolled participants and Managers.
    foreach ($journals as $userid => $notused) {
        // Exclude users who can manage entries from the count.
        if (isset($entriesmanager[$userid])) {
            unset($journals[$userid]);
            continue;
        }

        if (!isset($canadd[$userid])) {
            unset($journals[$userid]);
        }
    }

    return count($journals);
}

/**
 * Returns whether an entry needs grading, because it was never graded or was edited since it was graded.
 *
 * @param stdClass|null $entry Journal entry, null if the user has not written one
 * @return bool True if the entry needs grading
 */
function journal_entry_needs_grading($entry): bool {
    return !empty($entry) && (empty($entry->timemarked) || $entry->modified > $entry->timemarked);
}

/**
 * Returns the options of how long before the closing time of a journal students are reminded.
 *
 * @return string[] The option names, by time in seconds, 0 for no reminder
 */
function journal_get_remind_before_options(): array {
    $options = [0 => get_string('never')];
    foreach ([DAYSECS, 2 * DAYSECS, 3 * DAYSECS, WEEKSECS] as $time) {
        $options[$time] = format_time($time);
    }
    return $options;
}

/**
 * Returns the options of the notify teachers setting of a journal.
 *
 * @return string[] The option names, by manager::NOTIFY_ constant
 */
function journal_get_notify_teachers_options(): array {
    return [
        \mod_journal\manager::NOTIFY_NEVER => get_string('notifyteachersnever', 'journal'),
        \mod_journal\manager::NOTIFY_NEEDSGRADING => get_string('notifyteachersneedsgrading', 'journal'),
        \mod_journal\manager::NOTIFY_ALWAYS => get_string('notifyteachersalways', 'journal'),
    ];
}

/**
 * Returns a valid value for the notify teachers setting of a journal.
 *
 * @param mixed $value The submitted value, null or empty if the setting is off
 * @return int One of the manager::NOTIFY_ constants
 */
function journal_clean_notify_teachers($value): int {
    $value = (int) $value;
    return array_key_exists($value, journal_get_notify_teachers_options()) ? $value : \mod_journal\manager::NOTIFY_ALWAYS;
}

/**
 * Returns whether an entry has a grade or feedback to show to its author.
 *
 * @param stdClass|null $entry Journal entry, null if the user has not written one
 * @return bool True if the entry has a grade, including a grade of 0, or a feedback
 */
function journal_entry_has_feedback($entry): bool {
    return !empty($entry) && (!empty($entry->entrycomment) || (isset($entry->rating) && $entry->rating != -1));
}

/**
 * Returns a text as plain text, as edited in the textareas of the mobile app.
 *
 * @param string|null $text The text
 * @param int $format The format of the text
 * @param context $context The context of the text
 * @return string
 */
function journal_get_plain_text($text, $format, context $context): string {
    $html = format_text((string) $text, $format, ['context' => $context, 'filter' => false, 'para' => false]);
    // Keep the case of bold text, headings and table headers, which html_to_text writes in capitals.
    $html = preg_replace(
        ['~<(/?)(?:b|strong)\b[^>]*>~i', '~<(/?)h[1-6]\b[^>]*>~i', '~<(/?)th\b[^>]*>~i'],
        ['<$1span>', '<$1p>', '<$1td>'],
        $html
    );
    return journal_normalise_plain_text(html_to_text($html, 0, false));
}

/**
 * Normalises the line breaks, spaces and surrounding whitespace of a plain text.
 *
 * @param string $text The plain text
 * @return string
 */
function journal_normalise_plain_text(string $text): string {
    return trim(str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text));
}

/**
 * Get list of graded unmailed users
 *
 * @param int $cutofftime Timestamp
 * @return array Array of users
 */
function journal_get_unmailed_graded($cutofftime) {
    global $DB;

    // Added j.notifystudents to the select list.
    $sql = 'SELECT je.*, j.course, j.name, j.notifystudents
            FROM {journal_entries} je
            JOIN {journal} j ON je.journal = j.id
            WHERE je.mailed = 0 AND je.timemarked < ? AND je.timemarked > 0
            AND (je.rating <> -1 OR je.entrycomment IS NOT NULL)';
    $entries = $DB->get_records_sql($sql, [$cutofftime]);

    // Text columns cannot be compared in SQL on all databases, so blank feedback is skipped here.
    return array_filter($entries, function ($entry) {
        return ($entry->rating !== null && $entry->rating != -1) || trim((string) $entry->entrycomment) !== '';
    });
}

/**
 * Returns the journal instance course_module id
 *
 * @param integer $journalid Journal id
 * @return object Course module object
 */
function journal_get_coursemodule($journalid) {
    global $DB;

    return $DB->get_record_sql('SELECT cm.id FROM {course_modules} cm
                                JOIN {modules} m ON m.id = cm.module
                                WHERE cm.instance = ? AND m.name = \'journal\'', [$journalid]);
}

/**
 * Print user entry
 *
 * @param object $course Course object
 * @param object $user User object
 * @param object $entry Entry object
 * @param array $teachers Teachers array
 * @param array $grades Grades array
 * @param array $cmid Course module id for the specific journal
 * @return void
 */
function journal_print_user_entry($course, $user, $entry, $teachers, $grades, $cmid) {
    global $USER, $OUTPUT, $DB, $CFG;

    require_once($CFG->dirroot . '/lib/gradelib.php');

    $context = context_module::instance($cmid);

    $entryid = 'entry-' . $user->id;
    $content = html_writer::start_div('journaluserentrywrapper');
    // Native disclosure controls work with both Bootstrap versions and without JavaScript.
    $content .= html_writer::start_tag('details', ['class' => 'journalentry', 'open' => 'open']);

    // Keep the participant and grading status visible when the entry is collapsed.
    $content .= html_writer::start_tag('summary', ['class' => 'journalentryheading']);
    $content .= html_writer::span(
        $OUTPUT->user_picture($user, ['courseid' => $course->id, 'alttext' => true]),
        'userpix'
    );

    $userfullname = html_writer::tag('strong', fullname($user));
    if (journal_entry_needs_grading($entry)) {
        // Bootstrap 4 and 5 badge classes, for Moodle 4.x and 5.x.
        $userfullname .= ' ' . html_writer::span(
            get_string('needsgrading', 'journal'),
            'badge badge-warning bg-warning text-dark needsgrading'
        );
    }
    if ($entry) {
        $userfullname .= ' ' . html_writer::tag(
            'span',
            get_string('lastedited') . ': ' . userdate($entry->modified),
            ['class' => 'lastedit']
        );
        if (has_capability('mod/journal:deleteentries', $context)) {
            $userfullname .= ' ' . html_writer::link(
                new moodle_url('/mod/journal/delete.php', ['id' => $cmid, 'entryid' => $entry->id]),
                get_string('deleteentry', 'journal'),
                ['class' => 'deleteentry text-danger']
            );
        }
    }
    $content .= html_writer::span($userfullname, 'userfullname');
    $content .= html_writer::end_tag('summary');
    $content .= html_writer::start_tag('table', ['class' => 'journaluserentry table-reboot mb-1', 'id' => $entryid]);

    // Entry content row.
    $content .= html_writer::start_tag('tr');
    $content .= html_writer::tag(
        'td',
        $entry ? journal_format_entry_text($entry, $course) : get_string('noentry', 'journal'),
        ['colspan' => '2']
    );
    $content .= html_writer::end_tag('tr');

    // Capture editor + button output here.
    $feedbackhtml = '';

    // Feedback row if entry exists.
    if ($entry) {
        $content .= html_writer::start_tag('tr');
        $teacher = $teachers[$entry->teacher] ??
            $DB->get_record('user', ['id' => empty($entry->teacher) ? $USER->id : $entry->teacher]);
        $content .= html_writer::tag(
            'td',
            empty($teacher) ? '' : $OUTPUT->user_picture($teacher, ['courseid' => $course->id, 'alttext' => true]),
            ['class' => 'userpix feedbackrow']
        );

        $feedbacksection = get_string('grade', 'journal') . ': ';
        $gradinginfo = grade_get_grades($course->id, 'mod', 'journal', $entry->journal, [$user->id]);

        $attrs = [];
        $hiddengradestr = '';
        $gradebookgradestr = '';
        $feedbackdisabledstr = '';
        // Cast to string for PHP 8.1 safety.
        $feedbacktext = isset($entry->entrycomment) ? (string) $entry->entrycomment : '';

        // Handling gradebook integration.
        if (!empty($gradinginfo->items[0]->grades[$entry->userid]->str_long_grade)) {
            $gradingdisabled = $gradinginfo->items[0]->grades[$user->id]->locked
                || $gradinginfo->items[0]->grades[$user->id]->overridden;
            if ($gradingdisabled) {
                $attrs['disabled'] = 'disabled';
                $hiddengradestr = html_writer::empty_tag('input', [
                    'type' => 'hidden',
                    'name' => 'r' . $entry->id,
                    'value' => $entry->rating,
                ]);
                $gradebooklink = html_writer::link(
                    $CFG->wwwroot . '/grade/report/grader/index.php?id=' . $course->id,
                    $gradinginfo->items[0]->grades[$user->id]->str_long_grade
                );
                $gradebookgradestr = html_writer::empty_tag('br')
                    . get_string("gradeingradebook", "journal")
                    . ': ' . $gradebooklink;
                $feedbackdisabledstr = 'disabled';
                $feedbacktext = $gradinginfo->items[0]->grades[$user->id]->str_feedback;
            }
        }

        // Grade selector.
        $attrs['id'] = 'r' . $entry->id;
        $gradestring = get_string_manager()->string_exists('gradenoun', 'moodle') ?
            get_string('gradenoun') : get_string('grade');
        $feedbacksection .= html_writer::label(
            fullname($user) . ' ' . $gradestring,
            'r' . $entry->id,
            true,
            ['class' => 'accesshide']
        );

        $feedbacksection .= html_writer::select(
            $grades,
            'r' . $entry->id,
            $entry->rating,
            get_string('nograde') . '...',
            $attrs
        );
        $feedbacksection .= $hiddengradestr;

        if (!empty($entry->timemarked) && $entry->modified > $entry->timemarked) {
            $feedbacksection .= ' ' . html_writer::tag(
                'span',
                get_string('needsregrade', 'journal'),
                ['class' => 'lastedit']
            );
        } else if ($entry->timemarked) {
            $feedbacksection .= ' ' . html_writer::tag(
                'span',
                userdate($entry->timemarked),
                ['class' => 'lastedit']
            );
        }
        $feedbacksection .= $gradebookgradestr;

        // Finish the Grade Selector table row.
        $content .= html_writer::tag('td', $feedbacksection, ['class' => 'feedbackrow']);
        $content .= html_writer::end_tag('tr');

        // Start capturing the feedback editor + button output.
        ob_start();

        // Feedback text label.
        echo html_writer::label(
            fullname($user) . ' ' . get_string('feedback'),
            'c' . $entry->id . '[text]',
            true,
            ['class' => 'accesshide']
        );

        $draftitemid = 0;
        $feedbacktext = file_prepare_draft_area(
            $draftitemid,
            $context->id,
            'mod_journal',
            'feedback',
            $entry->id,
            [],
            $feedbacktext
        );

        $options = [
            'text' => $feedbacktext,
            'context' => $context,
            'format' => FORMAT_HTML,
            'autosave' => false,
            'enable_filemanagement' => true,
            'draftitemid' => $draftitemid,
            'return_types' => FILE_INTERNAL | FILE_EXTERNAL | FILE_REFERENCE,
            'maxbytes' => 0,
            'maxfiles' => EDITOR_UNLIMITED_FILES,
            'areamaxbytes' => -1,
        ];

        $args = new stdClass();
        $args->accepted_types = ['image'];
        $args->return_types = (FILE_INTERNAL | FILE_EXTERNAL);
        $args->context = $options['context'];
        $args->env = 'filepicker';

        $imageoptions = initialise_filepicker($args);
        $imageoptions->context = $options['context'];
        $imageoptions->client_id = uniqid();
        $imageoptions->maxbytes = $options['maxfiles'];
        $imageoptions->env = 'editor';
        $imageoptions->itemid = $draftitemid;

        $args->accepted_types = ['video', 'audio'];
        $mediaoptions = initialise_filepicker($args);
        $mediaoptions->context = $options['context'];
        $mediaoptions->client_id = uniqid();
        $mediaoptions->maxbytes = $options['maxfiles'];
        $mediaoptions->env = 'editor';
        $mediaoptions->itemid = $draftitemid;

        $args->accepted_types = '*';
        $linkoptions = initialise_filepicker($args);
        $linkoptions->context = $options['context'];
        $linkoptions->client_id = uniqid();
        $linkoptions->maxbytes = $options['maxfiles'];
        $linkoptions->env = 'editor';
        $linkoptions->itemid = $draftitemid;

        $fpoptions['image'] = $imageoptions;
        $fpoptions['media'] = $mediaoptions;
        $fpoptions['link'] = $linkoptions;

        $editor = editors_get_preferred_editor(FORMAT_HTML);
        $editor->use_editor(
            'c' . $entry->id . '[text]',
            $options,
            $fpoptions
        );
        echo "<p><div>" . get_string('feedback', 'journal') .
            ":</div><textarea id=\"c$entry->id[text]\" name=\"c$entry->id[text]\" rows=\"7\" $feedbackdisabledstr>";
        p($feedbacktext);
        echo '</textarea></p>';

        echo html_writer::empty_tag(
            'input',
            ['type' => 'hidden', 'name' => 'c' . $entry->id . '[itemid]', 'value' => $draftitemid]
        );

        if ($feedbackdisabledstr != '') {
            echo html_writer::empty_tag('input', [
                'type' => 'hidden',
                'name' => 'c' . $entry->id,
                'value' => $feedbacktext,
            ]);
        }

        // Feedback save button, unless the grade is locked or overridden in the gradebook.
        if ($feedbackdisabledstr == '') {
            echo html_writer::tag('p', html_writer::empty_tag('input', [
                'type' => 'button',
                'data-cmid' => $cmid,
                'data-entryid' => $entry->id,
                'data-userid' => $user->id,
                'data-fullname' => fullname($user),
                'data-itemid' => $draftitemid,
                'value' => get_string('savefeedback', 'journal'),
                'class' => 'saveindividualfeedback btn btn-secondary mt-1 m-t-1',
            ]), ['class' => 'feedbacksave']);
        }

        $feedbackhtml = ob_get_clean();

        // Add the Feedback Editor as a NEW ROW inside the table.
        if (!empty($feedbackhtml)) {
            $content .= html_writer::start_tag('tr');
            // We use padding class 'p-3' here on the TD to give the editor space.
            $content .= html_writer::tag('td', $feedbackhtml, ['colspan' => '2', 'class' => 'p-3']);
            $content .= html_writer::end_tag('tr');
        }
    }

    $content .= html_writer::end_tag('table');
    $content .= html_writer::end_tag('details');
    $content .= html_writer::end_div();

    echo $content;
}

/**
 * Print feedback
 *
 * @param object $course Course object
 * @param object $entry Entry object
 * @param array $grades Grades array
 * @return void
 */
function journal_print_feedback($course, $entry, $grades) {
    global $CFG, $DB, $OUTPUT;

    require_once($CFG->dirroot . '/lib/gradelib.php');

    // The grader is unknown if they were not restored with the entry.
    $teacher = $DB->get_record('user', ['id' => $entry->teacher]);

    $module = $DB->get_record('modules', ['name' => 'journal']);
    $cmid = $DB->get_field('course_modules', 'id', ['module' => $module->id, 'instance' => $entry->journal]);
    $context = \context_module::instance($cmid);

    echo '<table class="feedbackbox table table-reboot">';

    echo '<tr>';
    echo '<td class="left picture">';
    if ($teacher) {
        echo $OUTPUT->user_picture($teacher, ['courseid' => $course->id, 'alttext' => true]);
    }
    echo '</td>';
    echo '<td class="entryheader">';
    if ($teacher) {
        echo '<span class="author">' . fullname($teacher) . '</span>&nbsp;&nbsp;';
    }
    if ($entry->timemarked) {
        echo '<span class="time">' . userdate($entry->timemarked) . '</span>';
    }
    echo '</td>';
    echo '</tr>';

    echo '<tr>';
    echo '<td class="side">&nbsp;</td>';
    echo '<td class="entrycontent">';

    echo '<div class="grade">';

    // Gradebook preference.
    $gradinginfo = grade_get_grades($course->id, 'mod', 'journal', $entry->journal, [$entry->userid]);
    if (!empty($gradinginfo->items[0]->grades[$entry->userid]->str_long_grade)) {
        $gradestring = get_string_manager()->string_exists('gradenoun', 'moodle') ? get_string('gradenoun') : get_string('grade');
        echo $gradestring . ': ';
        echo $gradinginfo->items[0]->grades[$entry->userid]->str_long_grade;
    } else {
        print_string('nograde');
    }
    echo '</div>';

    // Cast to string for PHP 8.1 safety.
    $entry->entrycomment = isset($entry->entrycomment) ? (string) $entry->entrycomment : '';
    $entry->entrycomment = file_rewrite_pluginfile_urls(
        $entry->entrycomment,
        'pluginfile.php',
        $context->id,
        'mod_journal',
        'feedback',
        $entry->id
    );

    // Feedback text.
    echo format_text($entry->entrycomment, FORMAT_HTML);
    echo '</td></tr></table>';
}

/**
 * Serves the journal files.
 *
 * @package  mod_journal
 * @category files
 * @param stdClass $course course object
 * @param stdClass $cm course module object
 * @param stdClass $context context object
 * @param string $filearea file area
 * @param array $args extra arguments
 * @param bool $forcedownload whether or not force download
 * @param array $options additional options affecting the file serving
 * @return bool false if file not found, does not return if found - just send the file
 */
function journal_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    global $DB, $USER;

    if ($context->contextlevel != CONTEXT_MODULE) {
        return false;
    }

    require_course_login($course, true, $cm);

    if (!$course->visible && !has_capability('moodle/course:viewhiddencourses', $context)) {
        return false;
    }

    // Args[0] should be the entry id.
    $entryid = intval(array_shift($args));
    if (!$entryid) {
        return false;
    }
    $entry = $DB->get_record('journal_entries', ['id' => $entryid], 'id, userid', MUST_EXIST);

    $canmanage = has_capability('mod/journal:manageentries', $context);
    if (!$canmanage && !has_capability('mod/journal:addentries', $context)) {
        // Even if it is your own entry.
        return false;
    }

    // Students can only see their own entry.
    if (!$canmanage && $USER->id != $entry->userid) {
        return false;
    }

    // Graders can only see entries of users in groups they have access to.
    if ($canmanage && $USER->id != $entry->userid && !groups_user_groups_visible($course, $entry->userid, $cm)) {
        return false;
    }

    if ($filearea !== 'entry' && $filearea !== 'feedback') {
        return false;
    }

    $fs = get_file_storage();
    $relativepath = implode('/', $args);
    $fullpath = "/$context->id/mod_journal/$filearea/$entryid/$relativepath";
    $file = $fs->get_file_by_hash(sha1($fullpath));
    if (!$file || $file->is_directory()) {
        return false;
    }

    // Finally send the file.
    send_stored_file($file, null, 0, $forcedownload, $options);
}

/**
 * Format entry text
 *
 * @param object $entry Entry object
 * @param object $course Course object
 * @param object $cm Course module object
 * @return string Formatted text
 */
function journal_format_entry_text($entry, $course = false, $cm = false) {
    if (!$cm) {
        if ($course) {
            $courseid = $course->id;
        } else {
            $courseid = 0;
        }
        $cm = get_coursemodule_from_instance('journal', $entry->journal, $courseid);
    }

    $context = \context_module::instance($cm->id);

    // Cast to string for PHP 8.1 safety.
    $entrytext = isset($entry->text) ? (string) $entry->text : '';
    $entrytext = file_rewrite_pluginfile_urls(
        $entrytext,
        'pluginfile.php',
        $context->id,
        'mod_journal',
        'entry',
        $entry->id
    );

    $formatoptions = [
        'context' => $context,
        'noclean' => false,
        'trusted' => false,
    ];
    return format_text($entrytext, $entry->format, $formatoptions);
}


/**
 * This function receives a calendar event and returns the action associated with it, or null if there is none.
 *
 * This is used by block_myoverview in order to display the event appropriately. If null is returned then the event
 * is not displayed on the block.
 *
 * @param calendar_event $event
 * @param \core_calendar\action_factory $factory
 * @param int $userid User id to use for all capability checks, etc. Set to 0 for current user (default).
 * @return \core_calendar\local\event\entities\action_interface|null
 */
function mod_journal_core_calendar_provide_event_action(
    calendar_event $event,
    \core_calendar\action_factory $factory,
    int $userid = 0
): ?\core_calendar\local\event\entities\action_interface {
    global $USER;

    if (empty($userid)) {
        $userid = $USER->id;
    }

    $cm = get_fast_modinfo($event->courseid, $userid)->instances['journal'][$event->instance];

    if (!$cm->uservisible) {
        // The module is not visible to the user for any reason.
        return null;
    }

    $context = \context_module::instance($cm->id);

    if (!has_capability('mod/journal:addentries', $context, $userid)) {
        return null;
    }

    if ($event->eventtype == JOURNAL_EVENT_TYPE_OPEN || $event->eventtype == JOURNAL_EVENT_TYPE_CLOSE) {
        return journal_provide_open_close_event_action($cm, $factory, $userid);
    }

    $completion = new \completion_info($cm->get_course());

    $completiondata = $completion->get_data($cm, false, $userid);

    if ($completiondata->completionstate != COMPLETION_INCOMPLETE) {
        return null;
    }

    return $factory->create_instance(
        get_string('view'),
        new \moodle_url('/mod/journal/view.php', ['id' => $cm->id]),
        1,
        true
    );
}

/**
 * Returns the action of the opening or closing event of a journal for a user who can add entries.
 *
 * @param cm_info $cm Course module of the journal
 * @param \core_calendar\action_factory $factory The factory to create the action
 * @param int $userid User ID
 * @return \core_calendar\local\event\entities\action_interface|null The action, null if there is none
 */
function journal_provide_open_close_event_action(
    cm_info $cm,
    \core_calendar\action_factory $factory,
    int $userid
): ?\core_calendar\local\event\entities\action_interface {
    global $DB;

    if (has_capability('mod/journal:manageentries', $cm->context, $userid)) {
        // Teachers are not participants who write entries.
        return null;
    }

    $now = time();
    if (!empty($cm->customdata['timeclose']) && $cm->customdata['timeclose'] <= $now) {
        // The journal has closed so the user can no longer edit their entry.
        return null;
    }

    if ($DB->record_exists('journal_entries', ['journal' => $cm->instance, 'userid' => $userid])) {
        // There is no action left if the user has written an entry.
        return null;
    }

    return $factory->create_instance(
        get_string('startoredit', 'journal'),
        new \moodle_url('/mod/journal/view.php', ['id' => $cm->id]),
        1,
        empty($cm->customdata['timeopen']) || $cm->customdata['timeopen'] <= $now
    );
}

/**
 * Sort the users in regards to the sort criterion
 *
 * @param array $users The user's array
 * @param string $sortby The sort criterion
 * @param array $entrybyuser The sorted array
 */
function mod_journal_sort_users(array &$users, $sortby, array $entrybyuser) {
    $compare = function ($a, $b) use ($sortby, $entrybyuser) {
        switch ($sortby) {
            case 'firstnamedesc':
                return $b->firstname <=> $a->firstname;
            case 'firstnameasc':
                return $a->firstname <=> $b->firstname;
            case 'lastnamedesc':
                return $b->lastname <=> $a->lastname;
            case 'lastnameasc':
                return $a->lastname <=> $b->lastname;
        }

        // Users without an entry come last.
        $amodified = $entrybyuser[$a->id]->modified ?? null;
        $bmodified = $entrybyuser[$b->id]->modified ?? null;
        if ($amodified === null || $bmodified === null) {
            return ($amodified === null) <=> ($bmodified === null);
        }
        return $sortby === 'datedesc' ? $bmodified <=> $amodified : $amodified <=> $bmodified;
    };
    // Users who compare equal are sorted by ID, so that they keep their order from one page to the next.
    uasort($users, function ($a, $b) use ($compare) {
        return $compare($a, $b) ?: $a->id <=> $b->id;
    });
}

/**
 * Adds custom completion info to the course module info
 *
 * @param cm_info $cm
 * @return cached_cm_info|null
 */
function journal_get_coursemodule_info($cm): ?cached_cm_info {
    global $DB;

    // Fetch necessary fields including intro/format for description display.
    $fields = 'id, name, intro, introformat, timeopen, timeclose, completion_create_entry';
    if (!$journal = $DB->get_record('journal', ['id' => $cm->instance], $fields)) {
        return null;
    }

    $result = new cached_cm_info();
    $result->name = $journal->name;

    if ($cm->showdescription) {
        // Convert intro to html. Do not filter yet.
        $result->content = format_module_intro('journal', $journal, $cm->id, false);
    }

    if ($cm->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $result->customdata['customcompletionrules']['completion_create_entry'] = $journal->completion_create_entry;
    }

    // Populate the dates shown on the course page and in the activity header.
    if ($journal->timeopen) {
        $result->customdata['timeopen'] = $journal->timeopen;
    }
    if ($journal->timeclose) {
        $result->customdata['timeclose'] = $journal->timeclose;
    }

    return $result;
}

/**
 * Returns the count of words or characters and the appropriate string.
 *
 * @param string $text The text to count.
 * @return string The formatted string (e.g. "5 words" or "20 characters").
 */
function journal_get_printable_count($text) {
    $text = isset($text) ? (string) $text : '';
    $count = journal_count_words($text);

    if (journal_counts_characters($text)) {
        return get_string('numchars', 'journal', $count);
    }
    return get_string('numwords', 'moodle', $count);
}

/**
 * Returns whether the characters of a text are counted instead of its words, as in Chinese and Japanese.
 *
 * @param string $text The text, in HTML
 * @return bool
 */
function journal_counts_characters(string $text): bool {
    return (bool) preg_match("/\p{Han}|\p{Hiragana}|\p{Katakana}/u", strip_tags($text));
}

/**
 * Returns the number of words of a text, or of characters in Chinese and Japanese.
 *
 * @param string $text The text, in HTML
 * @return int
 */
function journal_count_words(string $text): int {
    if (journal_counts_characters($text)) {
        return mb_strlen(strip_tags($text), 'UTF-8');
    }
    // Words in separate paragraphs are only told apart before removing the tags.
    return count_words($text);
}

/**
 * Returns the period in which entries of the journal can be edited.
 *
 * Journals with an opening or closing time are open between these times. Otherwise, only journals in
 * courses in weekly format with a number of days available have an editing period, starting with the
 * week of their section. All other journals are always open.
 *
 * @param stdClass $journal Journal record
 * @param stdClass $course Course record
 * @param stdClass|cm_info $cm Course module of the journal
 * @return int[]|null The start and end time of the editing period, each 0 if there is no limit,
 *     or null if the journal is always open
 */
function journal_get_editing_period($journal, $course, $cm): ?array {
    if (!empty($journal->timeopen) || !empty($journal->timeclose)) {
        return [(int) ($journal->timeopen ?? 0), (int) ($journal->timeclose ?? 0)];
    }

    if ($course->format != 'weeks' || empty($journal->days)) {
        return null;
    }

    $sectionnum = get_fast_modinfo($course)->get_section_info_by_id($cm->section)->section;
    $timestart = $course->startdate + (($sectionnum - 1) * WEEKSECS);
    return [$timestart, $timestart + ((int) $journal->days * DAYSECS)];
}

/**
 * Returns whether entries of the journal can be edited at the given time.
 *
 * @param stdClass $journal Journal record
 * @param stdClass $course Course record
 * @param stdClass|cm_info $cm Course module of the journal
 * @param int|null $timenow Time to check, defaults to now
 * @return bool True if the journal is open for editing
 */
function journal_is_open($journal, $course, $cm, $timenow = null): bool {
    $period = journal_get_editing_period($journal, $course, $cm);
    if (!$period) {
        return true;
    }

    $timenow = $timenow ?? time();
    return $timenow >= $period[0] && (!$period[1] || $timenow < $period[1]);
}

/**
 * Creates, updates or deletes the calendar events of the opening and closing of a journal.
 *
 * @param stdClass $journal Journal record, with the course module ID in coursemodule if known
 */
function journal_set_events($journal) {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/calendar/lib.php');

    if (!isset($journal->coursemodule)) {
        $journal->coursemodule = get_coursemodule_from_instance('journal', $journal->id, $journal->course, false, MUST_EXIST)->id;
    }

    $events = [
        JOURNAL_EVENT_TYPE_OPEN => ['time' => $journal->timeopen ?? 0, 'name' => 'calendaropen'],
        JOURNAL_EVENT_TYPE_CLOSE => ['time' => $journal->timeclose ?? 0, 'name' => 'calendarclose'],
    ];
    foreach ($events as $eventtype => $settings) {
        $eventid = $DB->get_field('event', 'id', [
            'modulename' => 'journal',
            'instance' => $journal->id,
            'eventtype' => $eventtype,
        ]);

        if (empty($settings['time'])) {
            // The event is no longer needed.
            if ($eventid) {
                calendar_event::load($eventid)->delete();
            }
            continue;
        }

        $event = (object) [
            'name' => get_string($settings['name'], 'journal', $journal->name),
            'description' => format_module_intro('journal', $journal, $journal->coursemodule, false),
            'format' => FORMAT_HTML,
            // The opening is only shown on the timeline if there is no closing time.
            'type' => ($eventtype == JOURNAL_EVENT_TYPE_CLOSE || empty($journal->timeclose)) ?
                CALENDAR_EVENT_TYPE_ACTION : CALENDAR_EVENT_TYPE_STANDARD,
            'timestart' => $settings['time'],
            'timesort' => $settings['time'],
            'timeduration' => 0,
            'visible' => instance_is_visible('journal', $journal),
        ];

        if ($eventid) {
            calendar_event::load($eventid)->update($event, false);
        } else {
            $event->eventtype = $eventtype;
            $event->courseid = $journal->course;
            $event->groupid = 0;
            $event->userid = 0;
            $event->modulename = 'journal';
            $event->instance = $journal->id;
            calendar_event::create($event, false);
        }
    }
}

/**
 * Updates the calendar events of journals.
 *
 * This is called by the refresh events scheduled task and when dates of journals are shifted.
 *
 * @param int $courseid Course ID, 0 for all courses
 * @param int|stdClass|null $instance Journal ID or record, to only update the events of this journal
 * @param stdClass|cm_info|null $cm Course module of the journal
 * @return bool
 */
function journal_refresh_events($courseid = 0, $instance = null, $cm = null) {
    global $DB;

    if (isset($instance)) {
        if (!is_object($instance)) {
            $instance = $DB->get_record('journal', ['id' => $instance], '*', MUST_EXIST);
        }
        if (isset($cm)) {
            $instance->coursemodule = $cm->id;
        }
        journal_set_events($instance);
        return true;
    }

    $journals = $DB->get_records('journal', $courseid ? ['course' => $courseid] : []);
    foreach ($journals as $journal) {
        if (get_coursemodule_from_instance('journal', $journal->id, $journal->course)) {
            journal_set_events($journal);
        }
    }
    return true;
}

/**
 * Returns whether a rating can be given to an entry of the journal.
 *
 * Valid ratings are -1 for no grade and the grades of the menu teachers pick them from.
 *
 * @param stdClass $journal Journal record
 * @param int $rating Rating to check
 * @return bool True if the rating is valid
 */
function journal_is_valid_grade($journal, int $rating): bool {
    return $rating == -1 || array_key_exists($rating, make_grades_menu($journal->grade));
}

/**
 * Obtains the automatic completion state for this journal based on the rule
 * on its completion settings.
 *
 * @param stdClass $course Course
 * @param cm_info|stdClass $cm Course-module
 * @param int $userid User ID
 * @param bool $type Type of comparison (or/and; can be used as return value if no conditions are met)
 * @return bool True if completed, false if not, $type if conditions not met.
 */
function journal_get_completion_state($course, $cm, $userid, $type) {
    global $DB;

    // No need to check for the 'view' condition, completion_info_custom::get_state
    // already checks for the 'view' rule before calling this function.

    if ($type == COMPLETION_AND) {
        $journal = $DB->get_record('journal', ['id' => $cm->instance]);
        if (!$journal) {
            return $type;
        }

        if ($journal->completion_create_entry) {
            return $DB->record_exists('journal_entries', ['journal' => $journal->id, 'userid' => $userid]);
        }
    }

    return $type;
}
