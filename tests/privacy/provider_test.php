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

namespace local_jomot\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

/**
 * Tests for the local_jomot privacy provider.
 *
 * @package    local_jomot
 * @copyright  2026 Marcus Green
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_jomot\privacy\provider
 */
final class provider_test extends provider_testcase {
    /** @var \stdClass First assignment. */
    private \stdClass $assign1;

    /** @var \stdClass Second assignment. */
    private \stdClass $assign2;

    /** @var \stdClass Student with quizzes on both assignments. */
    private \stdClass $student1;

    /** @var \stdClass Student with a quiz on the first assignment only. */
    private \stdClass $student2;

    /**
     * Sets up two assignments and records generated quizzes for two students.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->assign1  = $generator->create_module('assign', ['course' => $course->id]);
        $this->assign2  = $generator->create_module('assign', ['course' => $course->id]);
        $this->student1 = $generator->create_user();
        $this->student2 = $generator->create_user();

        $this->add_record($this->assign1, $this->student1, 101);
        $this->add_record($this->assign2, $this->student1, 102);
        $this->add_record($this->assign1, $this->student2, 103);
    }

    /**
     * Records a generated quiz for a student on an assignment.
     *
     * @param \stdClass $assign
     * @param \stdClass $user
     * @param int $submissionid
     */
    private function add_record(\stdClass $assign, \stdClass $user, int $submissionid): void {
        global $DB;

        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $assign->course]);
        $DB->insert_record('local_jomot_quizzes', (object) [
            'assignmentid' => $assign->id,
            'submissionid' => $submissionid,
            'userid'       => $user->id,
            'quizid'       => $quiz->id,
            'timecreated'  => time(),
        ]);
    }

    /**
     * Returns the module context of an assignment.
     *
     * @param \stdClass $assign
     * @return \context_module
     */
    private function context(\stdClass $assign): \context_module {
        return \context_module::instance($assign->cmid);
    }

    /**
     * Returns the number of records for an assignment, optionally for one user.
     *
     * @param \stdClass $assign
     * @param \stdClass|null $user
     * @return int
     */
    private function count_records(\stdClass $assign, ?\stdClass $user = null): int {
        global $DB;

        $conditions = ['assignmentid' => $assign->id];
        if ($user) {
            $conditions['userid'] = $user->id;
        }
        return $DB->count_records('local_jomot_quizzes', $conditions);
    }

    /**
     * The metadata describes the table and the external AI service.
     */
    public function test_get_metadata(): void {
        $items = provider::get_metadata(new collection('local_jomot'))->get_collection();

        $names = array_map(fn($item) => $item->get_name(), $items);
        $this->assertContains('local_jomot_quizzes', $names);
        $this->assertContains('ai', $names);
    }

    /**
     * A user's contexts are the assignments they have generated quizzes for.
     */
    public function test_get_contexts_for_userid(): void {
        $contextids = provider::get_contexts_for_userid($this->student1->id)->get_contextids();
        sort($contextids);

        $expected = [$this->context($this->assign1)->id, $this->context($this->assign2)->id];
        sort($expected);
        $this->assertEquals($expected, $contextids);

        $other = $this->getDataGenerator()->create_user();
        $this->assertEmpty(provider::get_contexts_for_userid($other->id)->get_contextids());
    }

    /**
     * The users in an assignment context are those with a generated quiz there.
     */
    public function test_get_users_in_context(): void {
        $userlist = new userlist($this->context($this->assign1), 'local_jomot');
        provider::get_users_in_context($userlist);

        $userids = $userlist->get_userids();
        sort($userids);
        $expected = [(int) $this->student1->id, (int) $this->student2->id];
        sort($expected);
        $this->assertEquals($expected, array_map('intval', $userids));
    }

    /**
     * Export writes the user's generated quizzes under the assignment context.
     */
    public function test_export_user_data(): void {
        $context = $this->context($this->assign1);
        $this->export_context_data_for_user($this->student1->id, $context, 'local_jomot');

        $writer = writer::with_context($context);
        $this->assertTrue($writer->has_any_data());
        $data = $writer->get_data([get_string('privacy:path', 'local_jomot')]);
        $this->assertCount(1, $data->quizzes);
        $this->assertEquals(101, $data->quizzes[0]->submissionid);
    }

    /**
     * Deleting for all users removes every record in that assignment only.
     */
    public function test_delete_data_for_all_users_in_context(): void {
        provider::delete_data_for_all_users_in_context($this->context($this->assign1));

        $this->assertSame(0, $this->count_records($this->assign1));
        $this->assertSame(1, $this->count_records($this->assign2));
    }

    /**
     * Deleting for one user removes only their records in the approved contexts.
     */
    public function test_delete_data_for_user(): void {
        $contextlist = new approved_contextlist($this->student1, 'local_jomot', [$this->context($this->assign1)->id]);
        provider::delete_data_for_user($contextlist);

        $this->assertSame(0, $this->count_records($this->assign1, $this->student1));
        $this->assertSame(1, $this->count_records($this->assign1, $this->student2));
        $this->assertSame(1, $this->count_records($this->assign2, $this->student1));
    }

    /**
     * Deleting for a list of users removes only those users' records.
     */
    public function test_delete_data_for_users(): void {
        $userlist = new approved_userlist($this->context($this->assign1), 'local_jomot', [$this->student2->id]);
        provider::delete_data_for_users($userlist);

        $this->assertSame(1, $this->count_records($this->assign1, $this->student1));
        $this->assertSame(0, $this->count_records($this->assign1, $this->student2));
    }
}
