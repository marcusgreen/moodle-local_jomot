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
 * Privacy provider.
 *
 * @package    local_jomot
 * @copyright  2026 Marcus Green
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_jomot\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider for local_jomot.
 *
 * The plugin records which quiz was generated for each student submission
 * (local_jomot_quizzes). That data belongs to the assignment's module context.
 * Submission text is sent to an external AI service to generate the questions.
 * The generated quiz and its attempts are covered by mod_quiz's own provider.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Describes the personal data the plugin stores or sends elsewhere.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_jomot_quizzes', [
            'assignmentid' => 'privacy:metadata:local_jomot_quizzes:assignmentid',
            'submissionid' => 'privacy:metadata:local_jomot_quizzes:submissionid',
            'userid'       => 'privacy:metadata:local_jomot_quizzes:userid',
            'quizid'       => 'privacy:metadata:local_jomot_quizzes:quizid',
            'timecreated'  => 'privacy:metadata:local_jomot_quizzes:timecreated',
        ], 'privacy:metadata:local_jomot_quizzes');

        $collection->add_external_location_link('ai', [
            'submissiontext' => 'privacy:metadata:ai:submissiontext',
        ], 'privacy:metadata:ai');

        return $collection;
    }

    /**
     * Returns the assignment contexts in which a user has a generated quiz.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $sql = "SELECT ctx.id
                  FROM {local_jomot_quizzes} jq
                  JOIN {course_modules} cm ON cm.instance = jq.assignmentid
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE jq.userid = :userid";

        $contextlist = new contextlist();
        $contextlist->add_from_sql($sql, [
            'modname'      => 'assign',
            'contextlevel' => CONTEXT_MODULE,
            'userid'       => $userid,
        ]);
        return $contextlist;
    }

    /**
     * Adds the users with a generated quiz in an assignment context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        $assignmentid = self::get_assignment_id($userlist->get_context());
        if (!$assignmentid) {
            return;
        }

        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {local_jomot_quizzes} WHERE assignmentid = :assignmentid',
            ['assignmentid' => $assignmentid]
        );
    }

    /**
     * Exports the generated-quiz records for a user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            $assignmentid = self::get_assignment_id($context);
            if (!$assignmentid) {
                continue;
            }

            $records = $DB->get_records(
                'local_jomot_quizzes',
                ['assignmentid' => $assignmentid, 'userid' => $userid],
                'timecreated, id'
            );
            if (!$records) {
                continue;
            }

            $quizzes = [];
            foreach ($records as $record) {
                $quizzes[] = (object) [
                    'submissionid' => $record->submissionid,
                    'quizid'       => $record->quizid,
                    'quizname'     => format_string((string) $DB->get_field('quiz', 'name', ['id' => $record->quizid])),
                    'timecreated'  => transform::datetime($record->timecreated),
                ];
            }

            writer::with_context($context)->export_data(
                [get_string('privacy:path', 'local_jomot')],
                (object) ['quizzes' => $quizzes]
            );
        }
    }

    /**
     * Deletes every user's generated-quiz records in a context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;

        $assignmentid = self::get_assignment_id($context);
        if ($assignmentid) {
            $DB->delete_records('local_jomot_quizzes', ['assignmentid' => $assignmentid]);
        }
    }

    /**
     * Deletes a user's generated-quiz records in the given contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            $assignmentid = self::get_assignment_id($context);
            if ($assignmentid) {
                $DB->delete_records('local_jomot_quizzes', ['assignmentid' => $assignmentid, 'userid' => $userid]);
            }
        }
    }

    /**
     * Deletes generated-quiz records for several users in one context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;

        $assignmentid = self::get_assignment_id($userlist->get_context());
        if (!$assignmentid || !$userlist->get_userids()) {
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);
        $params['assignmentid'] = $assignmentid;
        $DB->delete_records_select('local_jomot_quizzes', "assignmentid = :assignmentid AND userid $insql", $params);
    }

    /**
     * Returns the assignment instance id for an assignment module context.
     *
     * @param \context $context
     * @return int The assign id, or 0 when the context is not an assignment.
     */
    private static function get_assignment_id(\context $context): int {
        if ($context->contextlevel != CONTEXT_MODULE) {
            return 0;
        }
        $cm = get_coursemodule_from_id('assign', $context->instanceid);
        return $cm ? (int) $cm->instance : 0;
    }
}
