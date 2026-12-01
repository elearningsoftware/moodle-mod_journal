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

namespace mod_journal\output;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/journal/lib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/filelib.php');
require_once($CFG->libdir . '/weblib.php');

/**
 * Mobile output class for the Moodle App.
 *
 * This class handles the data preparation for the Journal activity in the Moodle App.
 * It provides templates and data for the main view and the edit entry view.
 *
 * @package    mod_journal
 * @copyright  2025 adrian.emanuel.sarmas@gmail.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mobile {
    /**
     * Format the description with file URLs that can be authenticated by the app.
     *
     * @param \stdClass $journal Journal instance
     * @param int $cmid Course module ID
     * @return string Formatted description
     */
    private static function format_intro(\stdClass $journal, int $cmid): string {
        $journal = clone $journal;
        $context = \context_module::instance($cmid);
        $journal->intro = file_rewrite_pluginfile_urls(
            $journal->intro,
            'webservice/pluginfile.php',
            $context->id,
            'mod_journal',
            'intro',
            null
        );

        return format_module_intro('journal', $journal, $cmid);
    }

    /**
     * Returns the template and data for the main course view in the mobile app.
     *
     * This view handles:
     * 1. Displaying the journal description.
     * 2. For Teachers: Showing a list of student submissions with grading forms.
     * 3. For Students: Showing their existing entry (if any) and feedback, or a button to edit.
     *
     * @param array $args Arguments from the mobile app.
     *                    - cmid: Course Module ID.
     *                    - courseid: Course ID.
     * @return array The template data structure required by the Moodle App.
     */
    public static function mobile_course_view($args) {
        global $DB, $USER, $OUTPUT, $CFG;

        $cmid = (int) $args['cmid'];
        $courseid = (int) $args['courseid'];

        // Retrieve course module, course, and journal instance.
        $cm = get_coursemodule_from_id('journal', $cmid, 0, false, MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $journal = $DB->get_record('journal', ['id' => $cm->instance], '*', MUST_EXIST);
        $context = \context_module::instance($cm->id);

        // Ensure proper authentication and context access.
        require_login($course, false, $cm);

        // Base data structure for the template.
        $data = [
            'cmid' => $cmid,
            'courseid' => $courseid,
            'journalid' => $journal->id,
            'intro' => self::format_intro($journal, $cm->id),
            'name' => format_string($journal->name),
            'userid' => $USER->id,
            'format' => FORMAT_HTML,
        ];

        // Check capabilities.
        $canadd = has_capability('mod/journal:addentries', $context);
        $canmanage = has_capability('mod/journal:manageentries', $context);

        // TEACHER VIEW LOGIC.
        if ($canmanage) {
            $data['isteacher'] = true;

            // Determine grouping.
            $currentgroup = groups_get_activity_group($cm, true);

            // Get list of users who have submitted entries.
            // In separate groups mode, a grader who is in no group and cannot access all groups must not see any entries.
            $groupmode = groups_get_activity_groupmode($cm);
            if ($groupmode == SEPARATEGROUPS && !$currentgroup && !has_capability('moodle/site:accessallgroups', $context)) {
                $users = [];
            } else {
                $users = journal_get_users_done($journal, $currentgroup);
            }
            $submissions = [];

            // Prepare grading options for the dropdown.
            $grades = make_grades_menu($journal->grade);

            if ($users) {
                foreach ($users as $student) {
                    $entry = $DB->get_record('journal_entries', ['journal' => $journal->id, 'userid' => $student->id]);
                    if (!$entry) {
                        continue;
                    }

                    // Rewrite pluginfile URLs to ensure images load in the app.
                    $entrytext = file_rewrite_pluginfile_urls(
                        (string) ($entry->text ?? ''),
                        'pluginfile.php',
                        $context->id,
                        'mod_journal',
                        'entry',
                        $entry->id
                    );

                    // Convert HTML feedback to plain text for the simple textarea editor.
                    // The feedback is kept as it is if it is saved unchanged, see mod_journal_save_feedback.
                    $feedbackplain = journal_get_plain_text($entry->entrycomment, FORMAT_HTML, $context);

                    // Format grade options for the Mustache template.
                    $studentgradeoptions = [];
                    foreach ($grades as $val => $label) {
                        $studentgradeoptions[] = [
                            'val' => $val,
                            'label' => $label,
                            'selected' => ($val == $entry->rating) ? 'selected' : '',
                        ];
                    }

                    $submissions[] = [
                        'studentid' => $student->id,
                        'studentname' => fullname($student),
                        'studentpic' => $OUTPUT->user_picture($student, ['size' => 35]),
                        'timemodified' => userdate($entry->modified),
                        'text' => format_text($entrytext, $entry->format, ['context' => $context]),
                        'rating' => $entry->rating,
                        'entryid' => $entry->id,
                        'gradeoptions' => $studentgradeoptions,
                        'rating_minus_one' => ($entry->rating == -1) ? 'selected' : '', // Helper for "No Grade" selection.
                        'feedback_plain' => $feedbackplain, // Plain text for the <textarea>.
                        'journalid' => $journal->id,
                        'commentformat' => FORMAT_PLAIN,
                    ];
                }
            }

            $data['submissions'] = $submissions;
        }

        // STUDENT VIEW LOGIC.
        // Calculate open/close dates.
        $timenow = time();
        $period = journal_get_editing_period($journal, $course, $cm);
        $journalopen = journal_is_open($journal, $course, $cm, $timenow);

        // Populate warning messages if journal is closed or not open yet.
        if ($period && $timenow < $period[0]) {
            $data['warning'] = get_string('notopenuntil', 'journal') . ': ' . userdate($period[0]);
        } else if ($period && $period[1] && $timenow >= $period[1]) {
            $data['warning'] = get_string('editingended', 'journal') . ': ' . userdate($period[1]);
        }

        // Fetch student entry.
        $entry = $DB->get_record('journal_entries', ['userid' => $USER->id, 'journal' => $journal->id]);

        if ($entry) {
            $data['hasentry'] = true;
            $data['lastedited'] = userdate($entry->modified);

            // Rewrite files for display.
            $text = file_rewrite_pluginfile_urls(
                (string) $entry->text,
                'pluginfile.php',
                $context->id,
                'mod_journal',
                'entry',
                $entry->id
            );
            $data['text'] = format_text($text, $entry->format, ['context' => $context]);

            // Check for feedback.
            if (journal_entry_has_feedback($entry)) {
                $data['hasfeedback'] = true;

                $feedbacktext = file_rewrite_pluginfile_urls(
                    (string) $entry->entrycomment,
                    'pluginfile.php',
                    $context->id,
                    'mod_journal',
                    'feedback',
                    $entry->id
                );
                $data['feedbacktext'] = format_text($feedbacktext, FORMAT_HTML, ['context' => $context]);

                if ($teacher = $DB->get_record('user', ['id' => $entry->teacher])) {
                    $data['teachername'] = fullname($teacher);
                    $data['feedbackdate'] = userdate($entry->timemarked);
                    $data['teacherpic'] = $OUTPUT->user_picture($teacher, ['size' => 35]);
                }

                if (isset($entry->rating) && $entry->rating != -1) {
                    $gradinginfo = grade_get_grades($course->id, 'mod', 'journal', $entry->journal, [$USER->id]);
                    if (!empty($gradinginfo->items[0]->grades[$USER->id]->str_long_grade)) {
                        $data['grade'] = $gradinginfo->items[0]->grades[$USER->id]->str_long_grade;
                    }
                }
            }
        } else {
            $data['hasentry'] = false;
        }

        // Determine if editing is allowed.
        $data['canedit'] = $canadd && $journalopen;
        if ($data['canedit'] && $period && $period[1]) {
            $data['info'] = get_string('editingends', 'journal') . ': ' . userdate($period[1]);
        }

        // JS INJECTION:
        // ionViewWillEnter is a lifecycle hook in Ionic. We hook into it to force a content refresh
        // when the user navigates back to this page (e.g. from the Edit page).
        // This ensures the student sees their updated entry immediately.
        $js = '
            this.ionViewWillEnter = function() {
                this.refreshContent(false);
            };
        ';

        return [
            'templates' => [
                [
                    'id' => 'main',
                    'html' => $OUTPUT->render_from_template('mod_journal/mobile_view', $data),
                ],
            ],
            'javascript' => $js,
            'otherdata' => json_encode([]),
        ];
    }

    /**
     * Student entry editor page.
     *
     * This page is opened via core-site-plugins-new-content from the main view.
     * It provides a simple textarea for the student to write their entry.
     *
     * @param array $args Arguments from the mobile app.
     *                    - cmid: Course Module ID.
     *                    - courseid: Course ID.
     * @return array The template data structure.
     */
    public static function mobile_entry_edit($args) {
        global $DB, $USER, $OUTPUT;

        $cmid = (int) $args['cmid'];
        $courseid = (int) $args['courseid'];

        $cm = get_coursemodule_from_id('journal', $cmid, 0, false, MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $journal = $DB->get_record('journal', ['id' => $cm->instance], '*', MUST_EXIST);
        $context = \context_module::instance($cm->id);

        require_login($course, false, $cm);

        $canadd = has_capability('mod/journal:addentries', $context);

        // Calculate timing to ensure edit capability is still valid.
        $timenow = time();
        $period = journal_get_editing_period($journal, $course, $cm);
        $journalopen = journal_is_open($journal, $course, $cm, $timenow);

        $data = [
            'cmid' => $cmid,
            'courseid' => $courseid,
            // The entry is kept as it is if it is saved unchanged, see mod_journal_set_text.
            'format' => FORMAT_PLAIN,
            'name' => format_string($journal->name),
            'intro' => self::format_intro($journal, $cm->id),
            'canedit' => $canadd && $journalopen,
            'text_plain' => '',
            'journalid' => $journal->id, // The mod_journal_set_text web service expects the journal instance ID.
        ];

        // Warnings logic.
        if ($period && $timenow < $period[0]) {
            $data['warning'] = get_string('notopenuntil', 'journal') . ': ' . userdate($period[0]);
        } else if ($period && $period[1] && $timenow >= $period[1]) {
            $data['warning'] = get_string('editingended', 'journal') . ': ' . userdate($period[1]);
        }

        if ($data['canedit'] && $period && $period[1]) {
            $data['info'] = get_string('editingends', 'journal') . ': ' . userdate($period[1]);
        }
        if ($data['canedit']) {
            $wordlimit = \mod_journal\manager::create_from_coursemodule($cm)->get_word_limit();
            if ($wordlimit) {
                $data['wordlimit'] = get_string('wordlimit', 'journal') . ': ' . $wordlimit;
            }
        }

        // Load existing entry.
        $entry = $DB->get_record('journal_entries', ['userid' => $USER->id, 'journal' => $journal->id]);
        if ($entry) {
            // Convert the entry to plain text for the <textarea>.
            $data['text_plain'] = journal_get_plain_text($entry->text, $entry->format, $context);
        }

        // JS INJECTION:
        // Define 'goBack' on the component scope so the Cancel button works.
        // window.history.back() is the standard way to navigate back in the App.
        $js = '
            this.goBack = function() {
                window.history.back();
            };
        ';

        return [
            'templates' => [
                [
                    'id' => 'main',
                    'html' => $OUTPUT->render_from_template('mod_journal/mobile_edit_entry', $data),
                ],
            ],
            'javascript' => $js,
            'otherdata' => json_encode([]),
        ];
    }
}
