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
 * Adhoc task: create a quiz named after a submitting student.
 *
 * @package    local_jomot
 * @copyright  2026 Marcus Green
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_jomot\task;

/**
 * Creates a quiz in a course named after the student who triggered the task.
 *
 * Custom data keys:
 *   - courseid (int): the course to create the quiz in
 *   - assignmentid (int): the assignment instance
 *   - userid   (int): the student whose full name becomes the quiz name
 *   - contextid (int): the assignment module context; the quiz is placed directly after it
 *   - submissionid (int): the submission the quiz is generated from
 *
 * Each student has one current quiz per assignment. A later submission
 * replaces it, unless the student has already attempted it: then it is kept
 * (with its attempts and grade) and the new quiz is added alongside it.
 */
class create_quiz_adhoc extends \core\task\adhoc_task {
    /**
     * Get the human-readable task name shown in the admin UI.
     *
     * @return string Human-readable task name shown in the admin UI.
     */
    public function get_name(): string {
        return get_string('task_create_quiz', 'local_jomot');
    }

    /**
     * Creates the quiz. Runs as the admin user under cron.
     */
    public function execute(): void {
        global $DB;

        $data = $this->get_custom_data();

        $user = $DB->get_record('user', ['id' => $data->userid], '*', MUST_EXIST);
        $submissionid = (int) ($data->submissionid ?? 0);

        if (!$submissionid) {
            // Without a submission there is no earlier quiz to replace.
            $this->create_quiz($data, $user);
            return;
        }

        $assignmentid = self::assignment_id($data, $submissionid);

        // Serialise runs for the same student and assignment so two tasks cannot
        // both pick the same previous quiz and leave an extra one behind.
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_jomot');
        $lock = $lockfactory->get_lock("quiz_{$assignmentid}_{$user->id}", 60);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }

        try {
            $previous = self::current_quiz_id($assignmentid, (int) $user->id);

            // Create the new quiz before removing the old one, so a failed
            // generation leaves the student with their previous quiz.
            $quizid = $this->create_quiz($data, $user);

            $DB->insert_record('local_jomot_quizzes', (object) [
                'assignmentid' => $assignmentid,
                'submissionid' => $submissionid,
                'userid'       => (int) $user->id,
                'quizid'       => $quizid,
                'timecreated'  => time(),
            ]);

            if ($previous) {
                self::remove_unattempted_quiz((int) $data->courseid, $previous);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Returns the assignment id for the task, falling back to the submission's
     * assignment for tasks queued before assignmentid was part of the custom data.
     *
     * @param \stdClass $data Task custom data.
     * @param int $submissionid
     * @return int The assign id, or 0 when it cannot be found.
     */
    private static function assignment_id(\stdClass $data, int $submissionid): int {
        global $DB;

        if (!empty($data->assignmentid)) {
            return (int) $data->assignmentid;
        }
        return (int) $DB->get_field('assign_submission', 'assignment', ['id' => $submissionid]);
    }

    /**
     * Returns the student's current (most recently generated) quiz for an assignment.
     *
     * Records whose quiz has since been deleted are removed along the way.
     *
     * @param int $assignmentid
     * @param int $userid
     * @return int|null Quiz instance id, or null when there is none.
     */
    public static function current_quiz_id(int $assignmentid, int $userid): ?int {
        global $DB;

        $records = $DB->get_records(
            'local_jomot_quizzes',
            ['assignmentid' => $assignmentid, 'userid' => $userid],
            'id DESC'
        );
        foreach ($records as $record) {
            $cm = get_coursemodule_from_instance('quiz', $record->quizid);
            if ($cm && !$cm->deletioninprogress) {
                return (int) $record->quizid;
            }
            $DB->delete_records('local_jomot_quizzes', ['id' => $record->id]);
        }
        return null;
    }

    /**
     * Deletes a replaced quiz unless the student has attempted it.
     *
     * Failures are logged, not thrown: the new quiz already exists, and a retry
     * of the task would generate yet another one.
     *
     * @param int $courseid
     * @param int $quizid
     */
    private static function remove_unattempted_quiz(int $courseid, int $quizid): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        if (quiz_has_attempts($quizid)) {
            mtrace("local_jomot: keeping previous quiz {$quizid}, it has attempts.");
            return;
        }

        try {
            $cm = get_coursemodule_from_instance('quiz', $quizid, $courseid, false, MUST_EXIST);
            // The cm actions API replaces course_delete_module() from Moodle 5.2.
            $cmactions = \core_courseformat\formatactions::cm($courseid);
            if (method_exists($cmactions, 'delete')) {
                $cmactions->delete((int) $cm->id);
            } else {
                course_delete_module((int) $cm->id);
            }
            $DB->delete_records('local_jomot_quizzes', ['quizid' => $quizid]);
            mtrace("local_jomot: replaced previous quiz {$quizid}.");
        } catch (\Throwable $e) {
            mtrace("local_jomot: WARNING could not delete previous quiz {$quizid}: " . $e->getMessage());
        }
    }

    /**
     * Extracts the submission and creates the quiz.
     *
     * @param \stdClass $data Task custom data.
     * @param \stdClass $user The submitting student.
     * @return int The new quiz instance id.
     */
    private function create_quiz(\stdClass $data, \stdClass $user): int {
        mtrace("local_jomot: creating quiz for '{$user->email}' in course {$data->courseid}");

        // Extract submission content (online text plus supported files) now, under
        // cron, where slow document conversion is acceptable.
        $extractor = new \local_jomot\submission_extractor();
        $result = $extractor->extract((int) $data->contextid, (int) $data->submissionid, (int) $user->id);
        foreach ($result['skippedfiles'] as $skipped) {
            mtrace("local_jomot: WARNING file '{$skipped['filename']}' excluded ({$skipped['reason']}).");
        }

        $overrides = self::placement_after_assignment((int) $data->courseid, (int) $data->contextid) + [
            'questionsperpage' => \local_jomot\constants::DEFAULT_QUESTIONSPERPAGE,
            'templatequiz'     => (int) ($data->templatequiz ?? 0),
            'useremail'        => $user->email,
            'visible'          => (int) ($data->quizvisible ?? 0),
            'prompt'           => (string) ($data->prompt ?? ''),
            'questionmark'     => (float) ($data->questionmark ?? 1),
        ];
        // Only override the grade when the teacher set one; otherwise the template
        // quiz grade (or the plugin default) applies.
        if (isset($data->quizgrade)) {
            $overrides['grade'] = (float) $data->quizgrade;
        }

        $quiz = \local_jomot\external\create_quiz::create(
            (int) $data->courseid,
            $data->assignmentname,
            $overrides,
            $result['text'],
            (int) ($data->numquestions ?? \local_jomot\constants::DEFAULT_NUMQUESTIONS)
        );

        mtrace("local_jomot: quiz created successfully");
        return (int) $quiz['quizid'];
    }

    /**
     * Works out where to put the quiz so it sits directly after its assignment,
     * in the same section (or subsection), as a duplicated activity would.
     *
     * Resolved at run time rather than when the task is queued, so the quiz
     * follows the assignment if a teacher moved it in the meantime. Returns no
     * overrides, leaving the quiz in the General section, when the assignment
     * can no longer be found.
     *
     * @param int $courseid
     * @param int $contextid The assignment's module context id.
     * @return array{sectionnum?: int, beforemod?: int|null}
     */
    private static function placement_after_assignment(int $courseid, int $contextid): array {
        $context = $contextid ? \context::instance_by_id($contextid, IGNORE_MISSING) : false;
        if (!$context || $context->contextlevel != CONTEXT_MODULE) {
            return [];
        }

        $modinfo = get_fast_modinfo($courseid);
        $cm = $modinfo->cms[$context->instanceid] ?? null;
        if (!$cm || $cm->deletioninprogress) {
            return [];
        }

        // Insert before whatever follows the assignment; null appends to the section.
        $sequence = array_values($modinfo->sections[$cm->sectionnum] ?? []);
        $position = array_search($cm->id, $sequence);
        $next = $position === false ? null : ($sequence[$position + 1] ?? null);

        return [
            'sectionnum' => (int) $cm->sectionnum,
            'beforemod'  => $next === null ? null : (int) $next,
        ];
    }
}
