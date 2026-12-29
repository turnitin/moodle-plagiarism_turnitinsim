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
 * Tests for restoring Turnitin submission rows.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2026 Turnitin
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/plagiarism/turnitinsim/lib.php');
require_once($CFG->dirroot . '/plagiarism/turnitinsim/backup/moodle2/restore_plagiarism_turnitinsim_plugin.class.php');
require_once($CFG->dirroot . '/plagiarism/turnitinsim/tests/utilities.php');

/**
 * Tests for restoring Turnitin submission rows.
 */
class restore_plugin_test extends advanced_testcase {

    /** Text of the post that exists in both the original and the restored forum. */
    const POST_TEXT = 'This is a student forum post that was restored.';

    /** @var stdClass The course being restored into. */
    private $course;

    /** @var stdClass A teacher in the course, who runs the restore. */
    private $teacher;

    /** @var stdClass A student in the course. */
    private $student;

    /** @var stdClass The forum that was backed up. */
    private $oldforum;

    /** @var stdClass The forum created by the restore. */
    private $newforum;

    /** @var stdClass The student's post in the original forum. */
    private $oldpost;

    /** @var stdClass The student's post in the restored forum. */
    private $newpost;

    /**
     * Create an original forum and its restored copy, each holding the same student post.
     */
    public function setUp(): void {
        global $SESSION;

        parent::setUp();
        $this->resetAfterTest();

        unset($SESSION->tsrestore);

        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');

        $this->oldforum = $this->getDataGenerator()->create_module('forum', array('course' => $this->course->id));
        $this->newforum = $this->getDataGenerator()->create_module('forum', array('course' => $this->course->id));

        $this->oldpost = $this->create_post($this->course, $this->oldforum, $this->student, self::POST_TEXT);
        $this->newpost = $this->create_post($this->course, $this->newforum, $this->student, self::POST_TEXT);
    }

    /**
     * Create a forum post.
     *
     * @param stdClass $course The course.
     * @param stdClass $forum The forum.
     * @param stdClass $user The author.
     * @param string $message The post text.
     * @return stdClass The post.
     */
    private function create_post($course, $forum, $user, $message) {
        $forumgenerator = $this->getDataGenerator()->get_plugin_generator('mod_forum');

        $record = new stdClass();
        $record->course = $course->id;
        $record->userid = $user->id;
        $record->forum = $forum->id;
        $discussion = $forumgenerator->create_discussion($record);

        $record->discussion = $discussion->id;
        $record->message = $message;

        return $forumgenerator->create_post($record);
    }

    /**
     * Build the restore plugin with a mocked same-site restore of the old forum into the new forum.
     *
     * @param array $usermap Map of backup userid to restored userid.
     * @return restore_plagiarism_turnitinsim_plugin
     */
    private function get_restore_plugin(array $usermap) {
        $task = $this->createMock(restore_activity_task::class);
        $task->method('is_samesite')->willReturn(true);
        $task->method('get_moduleid')->willReturn($this->newforum->cmid);
        $task->method('get_old_moduleid')->willReturn($this->oldforum->cmid);

        $step = $this->createMock(restore_activity_structure_step::class);
        $step->method('get_task')->willReturn($task);
        $step->method('get_mappingid')->willReturnCallback(
            function($itemname, $oldid, $ifnotfound = false) use ($usermap) {
                return ($itemname === 'user' && isset($usermap[$oldid])) ? $usermap[$oldid] : $ifnotfound;
            }
        );

        return new restore_plagiarism_turnitinsim_plugin('plagiarism', 'turnitinsim', $step);
    }

    /**
     * Run the restore of the given backup rows.
     *
     * @param array $rows The turnitinsim_sub rows as they appear in the backup.
     * @param array|null $usermap Map of backup userid to restored userid. Defaults to identity for the test users.
     */
    private function restore_rows(array $rows, $usermap = null) {
        if ($usermap === null) {
            $usermap = array(
                $this->student->id => $this->student->id,
                $this->teacher->id => $this->teacher->id,
            );
        }

        $plugin = $this->get_restore_plugin($usermap);
        foreach ($rows as $row) {
            $plugin->process_turnitinsim_subs($row);
        }
        $plugin->after_restore_module();
    }

    /**
     * Get the submission rows restored into the new forum.
     *
     * @return array
     */
    private function get_restored_rows() {
        global $DB;

        return array_values($DB->get_records('plagiarism_turnitinsim_sub', array('cm' => $this->newforum->cmid)));
    }

    /**
     * A row with a type other than file or content is not restored.
     */
    public function test_restore_skips_unknown_type() {
        $foreigncourse = $this->getDataGenerator()->create_course();
        $foreignforum = $this->getDataGenerator()->create_module('forum', array('course' => $foreigncourse->id));
        $foreignuser = $this->getDataGenerator()->create_and_enrol($foreigncourse, 'student');
        $foreignpost = $this->create_post($foreigncourse, $foreignforum, $foreignuser, 'Private text in another course.');

        $this->restore_rows(array(array(
            'userid' => $this->teacher->id,
            'submitter' => $this->teacher->id,
            'type' => 'x',
            'itemid' => $foreignpost->id,
            'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
        )));

        $this->assertEmpty($this->get_restored_rows());
    }

    /**
     * A content row is rebound to the restored item, and backup-only columns are not trusted.
     */
    public function test_restore_content_rebinds_item_and_ignores_extra_columns() {
        $this->restore_rows(array(array(
            'userid' => $this->student->id,
            'submitter' => $this->teacher->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_CONTENT,
            'itemid' => $this->oldpost->id,
            'identifier' => 'stale',
            'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
            'tiiattempts' => -1000,
            'cm' => 999999,
        )));

        $rows = $this->get_restored_rows();
        $this->assertCount(1, $rows);
        $this->assertEquals($this->newpost->id, $rows[0]->itemid);
        $this->assertEquals(sha1(self::POST_TEXT), $rows[0]->identifier);
        $this->assertEquals($this->student->id, $rows[0]->userid);
        $this->assertEquals($this->student->id, $rows[0]->submitter);
        $this->assertEquals(0, $rows[0]->tiiattempts);
    }

    /**
     * A content row whose itemid points outside the backed-up forum is not restored.
     */
    public function test_restore_content_skips_item_from_other_module() {
        $foreigncourse = $this->getDataGenerator()->create_course();
        $foreignforum = $this->getDataGenerator()->create_module('forum', array('course' => $foreigncourse->id));
        $foreignpost = $this->create_post($foreigncourse, $foreignforum, $this->student, self::POST_TEXT);

        $this->restore_rows(array(array(
            'userid' => $this->student->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_CONTENT,
            'itemid' => $foreignpost->id,
            'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
        )));

        $this->assertEmpty($this->get_restored_rows());
    }

    /**
     * A content row with no matching item in the restored module is not restored with itemid 0.
     */
    public function test_restore_content_skips_when_no_restored_item() {
        global $DB;

        $DB->set_field('forum_posts', 'message', 'Edited after the backup.', array('id' => $this->newpost->id));

        $this->restore_rows(array(array(
            'userid' => $this->student->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_CONTENT,
            'itemid' => $this->oldpost->id,
            'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
        )));

        $this->assertEmpty($this->get_restored_rows());
    }

    /**
     * A row for a user with no restore mapping is not restored.
     */
    public function test_restore_skips_unmapped_user() {
        $this->restore_rows(array(array(
            'userid' => $this->student->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_CONTENT,
            'itemid' => $this->oldpost->id,
            'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
        )), array());

        $this->assertEmpty($this->get_restored_rows());
    }

    /**
     * A file row is rebound to a file in the restored module's context.
     */
    public function test_restore_file_rebinds_to_file_in_restored_context() {
        $oldcontext = context_module::instance($this->oldforum->cmid);
        $newcontext = context_module::instance($this->newforum->cmid);
        $oldfile = create_test_file($this->oldpost->id, $oldcontext->id, 'mod_forum', 'attachment');
        $newfile = create_test_file($this->newpost->id, $newcontext->id, 'mod_forum', 'attachment');

        $this->restore_rows(array(array(
            'userid' => $this->student->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_FILE,
            'itemid' => $this->oldpost->id,
            'identifier' => $oldfile->get_pathnamehash(),
            'contenthash' => $oldfile->get_contenthash(),
            'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
        )));

        $rows = $this->get_restored_rows();
        $this->assertCount(1, $rows);
        $this->assertEquals($newfile->get_pathnamehash(), $rows[0]->identifier);
        $this->assertEquals($this->newpost->id, $rows[0]->itemid);
    }

    /**
     * A file row whose content hash only matches a file outside the restored module is not restored.
     */
    public function test_restore_file_skips_file_outside_restored_context() {
        $foreigncourse = $this->getDataGenerator()->create_course();
        $foreignassign = $this->getDataGenerator()->create_module('assign', array('course' => $foreigncourse->id));
        $foreigncontext = context_module::instance($foreignassign->cmid);
        $foreignfile = create_test_file(1, $foreigncontext->id, 'assignsubmission_file', 'submission_files');

        $this->restore_rows(array(array(
            'userid' => $this->student->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_FILE,
            'itemid' => 1,
            'identifier' => 'nothing',
            'contenthash' => $foreignfile->get_contenthash(),
            'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
        )));

        $this->assertEmpty($this->get_restored_rows());
    }
}
