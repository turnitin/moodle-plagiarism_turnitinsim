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
 * Tests for plagiarism_turnitinsim_submission::require_access().
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2026 Turnitin
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/turnitinsim/lib.php');
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Tests for submission access control used by the AJAX endpoints.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(plagiarism_turnitinsim_submission::class)]
final class submission_access_test extends advanced_testcase {

    /** @var stdClass Course containing the assignment. */
    private $course;

    /** @var stdClass The assignment course module. */
    private $cm;

    /** @var stdClass Submission owner. */
    private $owner;

    /** @var stdClass Student in the same course who does not own the submission. */
    private $classmate;

    /** @var stdClass Student in the owner's group. */
    private $groupmember;

    /** @var stdClass Editing teacher of the course. */
    private $teacher;

    /** @var stdClass Non-editing teacher of the course. */
    private $noneditingteacher;

    /** @var stdClass Student enrolled only in another course. */
    private $outsider;

    /** @var stdClass The owner's group. */
    private $group;

    /**
     * Create a course, assignment, users and plugin settings.
     */
    public function setUp(): void {
        global $DB;
        parent::setUp();

        $this->resetAfterTest();

        set_config('turnitinmodenabledassign', 1, 'plagiarism_turnitinsim');

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $othercourse = $generator->create_course();

        $assign = $generator->create_module('assign', ['course' => $this->course->id]);
        $this->cm = get_coursemodule_from_instance('assign', $assign->id);

        $this->owner = $generator->create_and_enrol($this->course, 'student');
        $this->classmate = $generator->create_and_enrol($this->course, 'student');
        $this->groupmember = $generator->create_and_enrol($this->course, 'student');
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->noneditingteacher = $generator->create_and_enrol($this->course, 'teacher');
        $this->outsider = $generator->create_and_enrol($othercourse, 'student');

        $this->group = $generator->create_group(['courseid' => $this->course->id]);
        $generator->create_group_member(['groupid' => $this->group->id, 'userid' => $this->owner->id]);
        $generator->create_group_member(['groupid' => $this->group->id, 'userid' => $this->groupmember->id]);

        $DB->insert_record('plagiarism_turnitinsim_mod', (object)[
            'cm' => $this->cm->id,
            'turnitinenabled' => 1,
            'accessstudents' => 1,
        ]);
    }

    /**
     * Insert a completed submission.
     *
     * @param array $overrides Field overrides.
     * @return int The submission id.
     */
    private function create_submission(array $overrides = []): int {
        global $DB;

        return $DB->insert_record('plagiarism_turnitinsim_sub', (object)array_merge([
            'cm' => $this->cm->id,
            'userid' => $this->owner->id,
            'submitter' => $this->owner->id,
            'groupid' => null,
            'turnitinid' => '0ec9141f-3390-460e-8d2f-a4080080e749',
            'status' => TURNITINSIM_SUBMISSION_STATUS_COMPLETE,
            'identifier' => 'PATHNAMEHASH',
            'itemid' => 1,
            'type' => 'file',
        ], $overrides));
    }

    /**
     * Set accessstudents for the assignment.
     *
     * @param int $value The new value.
     */
    private function set_access_students(int $value): void {
        global $DB;
        $DB->set_field('plagiarism_turnitinsim_mod', 'accessstudents', $value, ['cm' => $this->cm->id]);
    }

    /**
     * A caller who is not logged in is rejected.
     */
    public function test_not_logged_in_denied(): void {
        $id = $this->create_submission();
        $this->setUser(null);

        $this->expectException(require_login_exception::class);
        plagiarism_turnitinsim_submission::require_access($id);
    }

    /**
     * The guest user is rejected, even when accessstudents is enabled.
     */
    public function test_guest_denied(): void {
        $id = $this->create_submission();
        $this->setGuestUser();

        $this->expectException(require_login_exception::class);
        plagiarism_turnitinsim_submission::require_access($id);
    }

    /**
     * A student from an unrelated course cannot get past require_login.
     */
    public function test_outsider_is_denied(): void {
        $id = $this->create_submission();
        $this->setUser($this->outsider);

        $this->expectException(require_login_exception::class);
        plagiarism_turnitinsim_submission::require_access($id);
    }

    /**
     * The owner is denied when students may not view reports.
     */
    public function test_owner_denied_when_accessstudents_disabled(): void {
        $id = $this->create_submission();
        $this->set_access_students(0);
        $this->setUser($this->owner);

        $this->expectException(required_capability_exception::class);
        plagiarism_turnitinsim_submission::require_access($id);
    }

    /**
     * The owner may view when students may view reports.
     */
    public function test_owner_allowed_when_accessstudents_enabled(): void {
        $id = $this->create_submission();
        $this->setUser($this->owner);

        $submission = plagiarism_turnitinsim_submission::require_access($id);
        $this->assertEquals($id, $submission->getid());
    }

    /**
     * The submitter (not the userid) may view.
     */
    public function test_submitter_allowed(): void {
        $id = $this->create_submission(['userid' => $this->classmate->id]);
        $this->setUser($this->owner);

        $submission = plagiarism_turnitinsim_submission::require_access($id);
        $this->assertEquals($id, $submission->getid());
    }

    /**
     * A member of the submission's group may view.
     */
    public function test_group_member_allowed(): void {
        $id = $this->create_submission(['groupid' => $this->group->id]);
        $this->setUser($this->groupmember);

        $submission = plagiarism_turnitinsim_submission::require_access($id);
        $this->assertEquals($id, $submission->getid());
    }

    /**
     * A classmate who does not own the submission is denied.
     */
    public function test_classmate_denied(): void {
        $id = $this->create_submission();
        $this->setUser($this->classmate);

        $this->expectException(required_capability_exception::class);
        plagiarism_turnitinsim_submission::require_access($id);
    }

    /**
     * An editing teacher may view.
     */
    public function test_teacher_allowed_to_view(): void {
        $id = $this->create_submission();
        $this->set_access_students(0);
        $this->setUser($this->teacher);

        $submission = plagiarism_turnitinsim_submission::require_access($id);
        $this->assertEquals($id, $submission->getid());
    }

    /**
     * A non-editing teacher without viewfullreport is denied.
     */
    public function test_noneditingteacher_denied(): void {
        $id = $this->create_submission();
        $this->setUser($this->noneditingteacher);

        $this->expectException(required_capability_exception::class);
        plagiarism_turnitinsim_submission::require_access($id);
    }

    /**
     * The owner cannot perform management actions.
     */
    public function test_owner_denied_manage(): void {
        $id = $this->create_submission();
        $this->setUser($this->owner);

        $this->expectException(required_capability_exception::class);
        plagiarism_turnitinsim_submission::require_access($id, plagiarism_turnitinsim_submission::ACCESS_MANAGE);
    }

    /**
     * An editing teacher may perform management actions.
     */
    public function test_teacher_allowed_manage(): void {
        $id = $this->create_submission();
        $this->setUser($this->teacher);

        $submission = plagiarism_turnitinsim_submission::require_access($id,
            plagiarism_turnitinsim_submission::ACCESS_MANAGE);
        $this->assertEquals($id, $submission->getid());
    }

    /**
     * A zero submission id is rejected.
     */
    public function test_zero_id_rejected(): void {
        $this->setUser($this->teacher);

        $this->expectException(moodle_exception::class);
        plagiarism_turnitinsim_submission::require_access(0);
    }

    /**
     * A nonexistent submission id is rejected.
     */
    public function test_missing_id_rejected(): void {
        $id = $this->create_submission();
        $this->setUser($this->teacher);

        $this->expectException(dml_missing_record_exception::class);
        plagiarism_turnitinsim_submission::require_access($id + 1000);
    }

    /**
     * Access is denied when Turnitin is disabled for the activity.
     */
    public function test_plugin_disabled_denied(): void {
        global $DB;

        $id = $this->create_submission();
        $DB->set_field('plagiarism_turnitinsim_mod', 'turnitinenabled', 0, ['cm' => $this->cm->id]);
        $this->setUser($this->teacher);

        $this->expectException(moodle_exception::class);
        $this->expectExceptionMessage(get_string('nopermissions', 'error', 'turnitinsim'));
        plagiarism_turnitinsim_submission::require_access($id);
    }

    /**
     * The owner is denied when the activity is hidden from students.
     */
    public function test_hidden_cm_denied(): void {
        $id = $this->create_submission();
        set_coursemodule_visible($this->cm->id, 0);
        $this->setUser($this->owner);

        $this->expectException(require_login_exception::class);
        plagiarism_turnitinsim_submission::require_access($id);
    }
}
