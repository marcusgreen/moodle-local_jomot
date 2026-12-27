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

namespace local_jomot\task;

use advanced_testcase;

/**
 * Tests for the adhoc task: quiz placement on the course page and replacing a student's quiz.
 *
 * @package    local_jomot
 * @copyright  2026 Marcus Green
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_jomot\task\create_quiz_adhoc
 */
final class create_quiz_adhoc_test extends advanced_testcase {
    /** @var \stdClass Course used by every test. */
    private \stdClass $course;

    /** @var \stdClass Student whose submission triggers the quiz. */
    private \stdClass $student;

    /**
     * Sets up a course with sections and a student.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $this->course  = $generator->create_course(['numsections' => 3]);
        $this->student = $generator->create_user(['firstname' => 'Sam', 'lastname' => 'Jones']);
    }

    /**
     * Runs the adhoc task for an assignment and returns the generated quiz's cm.
     *
     * @param int $contextid Assignment module context id (0 = none).
     * @return \cm_info
     */
    private function run_task(int $contextid): \cm_info {
        global $DB;

        $this->execute_task($contextid, 0);

        $quiz = $DB->get_record('quiz', ['course' => $this->course->id], '*', MUST_EXIST);
        return get_fast_modinfo($this->course->id)->get_instances_of('quiz')[$quiz->id];
    }

    /**
     * Executes the adhoc task for a submission.
     *
     * The submission id need not exist: with no online text or files the
     * extracted text is empty, so no AI request is made.
     *
     * @param int $contextid Assignment module context id (0 = none).
     * @param int $submissionid Submission id (0 = never replaces an earlier quiz).
     * @param int|null $userid Submitting student (default: the test student).
     */
    private function execute_task(int $contextid, int $submissionid, ?int $userid = null): void {
        $task = new create_quiz_adhoc();
        $task->set_custom_data([
            'courseid'       => $this->course->id,
            'assignmentid'   => 0,
            'userid'         => $userid ?? $this->student->id,
            'assignmentname' => 'Essay',
            'contextid'      => $contextid,
            'submissionid'   => $submissionid,
            'numquestions'   => 1,
            'templatequiz'   => 0,
        ]);
        // The task calls mtrace(); capture it so the test is not flagged risky.
        ob_start();
        $task->execute();
        ob_end_clean();
    }

    /**
     * Returns the ordered cm ids in a section.
     *
     * @param int $sectionnum
     * @return int[]
     */
    private function section_sequence(int $sectionnum): array {
        return array_map('intval', get_fast_modinfo($this->course->id)->sections[$sectionnum] ?? []);
    }

    /**
     * Moves a course module to the end of a section.
     *
     * cmactions::move_end_section() only exists from Moodle 5.2, which deprecates
     * moveto_module(), so use whichever this Moodle version provides.
     *
     * @param int $cmid
     * @param int $sectionnum
     */
    private function move_cm_to_section_end(int $cmid, int $sectionnum): void {
        $section = get_fast_modinfo($this->course->id)->get_section_info($sectionnum);
        $cmactions = \core_courseformat\formatactions::cm($this->course);
        if (method_exists($cmactions, 'move_end_section')) {
            $cmactions->move_end_section($cmid, (int) $section->id);
        } else {
            moveto_module(get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST), $section);
        }
    }

    /**
     * Deletes a course module.
     *
     * cmactions::delete() only exists from Moodle 5.2, which deprecates
     * course_delete_module(), so use whichever this Moodle version provides.
     *
     * @param int $cmid
     */
    private function delete_cm(int $cmid): void {
        $cmactions = \core_courseformat\formatactions::cm($this->course);
        if (method_exists($cmactions, 'delete')) {
            $cmactions->delete($cmid);
        } else {
            course_delete_module($cmid);
        }
    }

    /**
     * The quiz goes in the assignment's section, directly after it.
     */
    public function test_quiz_placed_directly_after_assignment(): void {
        $generator = $this->getDataGenerator();
        $assign = $generator->create_module('assign', ['course' => $this->course->id, 'section' => 2]);
        $page   = $generator->create_module('page', ['course' => $this->course->id, 'section' => 2]);

        $quizcm = $this->run_task((int) \context_module::instance($assign->cmid)->id);

        $this->assertSame(2, (int) $quizcm->sectionnum);
        $this->assertSame([(int) $assign->cmid, (int) $quizcm->id, (int) $page->cmid], $this->section_sequence(2));
    }

    /**
     * When the assignment is last in its section, the quiz is appended after it.
     */
    public function test_quiz_appended_when_assignment_is_last(): void {
        $generator = $this->getDataGenerator();
        $page   = $generator->create_module('page', ['course' => $this->course->id, 'section' => 1]);
        $assign = $generator->create_module('assign', ['course' => $this->course->id, 'section' => 1]);

        $quizcm = $this->run_task((int) \context_module::instance($assign->cmid)->id);

        $this->assertSame([(int) $page->cmid, (int) $assign->cmid, (int) $quizcm->id], $this->section_sequence(1));
    }

    /**
     * An assignment inside a subsection gets its quiz in that subsection.
     */
    public function test_quiz_placed_in_subsection(): void {
        $generator = $this->getDataGenerator();
        $subsection = $generator->create_module('subsection', ['course' => $this->course->id, 'section' => 1]);
        $delegated = get_fast_modinfo($this->course->id)
            ->get_section_info_by_component('mod_subsection', $subsection->id);
        $assign = $generator->create_module('assign', [
            'course'  => $this->course->id,
            'section' => $delegated->section,
        ]);

        $quizcm = $this->run_task((int) \context_module::instance($assign->cmid)->id);

        $this->assertSame((int) $delegated->section, (int) $quizcm->sectionnum);
        $this->assertSame([(int) $assign->cmid, (int) $quizcm->id], $this->section_sequence($delegated->section));
    }

    /**
     * The quiz follows the assignment's current position, not where it was
     * when the task was queued.
     */
    public function test_quiz_follows_assignment_moved_before_task_runs(): void {
        $generator = $this->getDataGenerator();
        $assign = $generator->create_module('assign', ['course' => $this->course->id, 'section' => 1]);
        $contextid = (int) \context_module::instance($assign->cmid)->id;

        $this->move_cm_to_section_end((int) $assign->cmid, 3);

        $quizcm = $this->run_task($contextid);

        $this->assertSame(3, (int) $quizcm->sectionnum);
    }

    /**
     * Without a resolvable assignment the quiz falls back to the General section.
     */
    public function test_quiz_falls_back_to_general_section(): void {
        $quizcm = $this->run_task(0);

        $this->assertSame(0, (int) $quizcm->sectionnum);
    }

    /**
     * A deleted assignment does not stop the quiz being created.
     */
    public function test_quiz_falls_back_when_assignment_deleted(): void {
        $generator = $this->getDataGenerator();
        $assign = $generator->create_module('assign', ['course' => $this->course->id, 'section' => 2]);
        $contextid = (int) \context_module::instance($assign->cmid)->id;
        $this->delete_cm((int) $assign->cmid);

        $quizcm = $this->run_task($contextid);

        $this->assertSame(0, (int) $quizcm->sectionnum);
    }

    /**
     * Returns the student's current quiz id.
     *
     * The task data has no assignmentid and the submission ids are fake, so
     * the task files every quiz under assignment 0.
     *
     * @param int|null $userid Student (default: the test student).
     * @return int|null
     */
    private function current_quiz(?int $userid = null): ?int {
        return create_quiz_adhoc::current_quiz_id(0, $userid ?? (int) $this->student->id);
    }

    /**
     * Records a real (non-preview) attempt on a quiz by the test student.
     *
     * @param int $quizid
     */
    private function add_attempt(int $quizid): void {
        global $DB;

        $DB->insert_record('quiz_attempts', (object) [
            'quiz'         => $quizid,
            'userid'       => $this->student->id,
            'attempt'      => 1,
            'uniqueid'     => 900000 + $quizid,
            'layout'       => '',
            'currentpage'  => 0,
            'preview'      => 0,
            'state'        => 'finished',
            'timestart'    => time(),
            'timefinish'   => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Saving the same submission again replaces the unattempted quiz.
     */
    public function test_resubmission_replaces_quiz(): void {
        global $DB;

        $this->execute_task(0, 1001);
        $first = $this->current_quiz();
        $this->execute_task(0, 1001);
        $second = $this->current_quiz();

        $this->assertNotEquals($first, $second);
        $this->assertFalse($DB->record_exists('quiz', ['id' => $first]));
        $this->assertSame(1, $DB->count_records('quiz', ['course' => $this->course->id]));
        $this->assertSame(1, $DB->count_records('local_jomot_quizzes'));
    }

    /**
     * A new submission attempt (new submission id) also replaces the quiz.
     */
    public function test_new_attempt_replaces_quiz(): void {
        global $DB;

        $this->execute_task(0, 1001);
        $first = $this->current_quiz();
        $this->execute_task(0, 1002);

        $this->assertNotEquals($first, $this->current_quiz());
        $this->assertSame(1, $DB->count_records('quiz', ['course' => $this->course->id]));
        $this->assertSame(1002, (int) $DB->get_field('local_jomot_quizzes', 'submissionid', []));
    }

    /**
     * A quiz the student has attempted is kept, and the new quiz is added beside it.
     */
    public function test_attempted_quiz_is_kept(): void {
        global $DB;

        $this->execute_task(0, 1001);
        $first = $this->current_quiz();
        $this->add_attempt($first);

        $this->execute_task(0, 1001);
        $second = $this->current_quiz();

        $this->assertNotEquals($first, $second);
        $this->assertTrue($DB->record_exists('quiz', ['id' => $first]));
        $this->assertSame(2, $DB->count_records('quiz', ['course' => $this->course->id]));
        $this->assertSame(2, $DB->count_records('local_jomot_quizzes', ['submissionid' => 1001]));
    }

    /**
     * Another student's submission never replaces this student's quiz.
     */
    public function test_other_student_quiz_untouched(): void {
        global $DB;

        $other = $this->getDataGenerator()->create_user();

        $this->execute_task(0, 1001);
        $mine = $this->current_quiz();
        $this->execute_task(0, 2001, (int) $other->id);

        $this->assertSame($mine, $this->current_quiz());
        $this->assertNotNull($this->current_quiz((int) $other->id));
        $this->assertSame(2, $DB->count_records('quiz', ['course' => $this->course->id]));
    }

    /**
     * A quiz deleted by a teacher is forgotten, and the next submission creates a new one.
     */
    public function test_deleted_quiz_is_regenerated(): void {
        global $DB;

        $this->execute_task(0, 1001);
        $first = $this->current_quiz();
        $this->delete_cm((int) get_coursemodule_from_instance('quiz', $first)->id);

        $this->assertNull($this->current_quiz());

        $this->execute_task(0, 1001);
        $second = $this->current_quiz();

        $this->assertNotNull($second);
        $this->assertNotEquals($first, $second);
        $this->assertSame(1, $DB->count_records('local_jomot_quizzes'));
    }
}
