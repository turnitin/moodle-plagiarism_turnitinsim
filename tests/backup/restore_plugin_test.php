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
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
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
     * Build the restore plugin with a mocked same-site restore of one module into another.
     *
     * @param array $usermap Map of backup userid to restored userid.
     * @param array $itemmap Map of restore mapping name to a map of backup id to restored id.
     * @param int $newcmid The restored course module id.
     * @param int $oldcmid The backed-up course module id.
     * @return restore_plagiarism_turnitinsim_plugin
     */
    private function get_restore_plugin(array $usermap, array $itemmap, $newcmid, $oldcmid) {
        $task = $this->createMock(restore_activity_task::class);
        $task->method('is_samesite')->willReturn(true);
        $task->method('get_moduleid')->willReturn($newcmid);
        $task->method('get_old_moduleid')->willReturn($oldcmid);

        $step = $this->createMock(restore_activity_structure_step::class);
        $step->method('get_task')->willReturn($task);
        $step->method('get_mappingid')->willReturnCallback(
            function($itemname, $oldid, $ifnotfound = false) use ($usermap, $itemmap) {
                $map = ($itemname === 'user') ? $usermap : ($itemmap[$itemname] ?? array());
                return isset($map[$oldid]) ? $map[$oldid] : $ifnotfound;
            }
        );

        return new restore_plagiarism_turnitinsim_plugin('plagiarism', 'turnitinsim', $step);
    }

    /**
     * Run the restore of the given backup rows.
     *
     * @param array $rows The turnitinsim_sub rows as they appear in the backup.
     * @param array|null $usermap Map of backup userid to restored userid. Defaults to identity for the test users.
     * @param array|null $itemmap Map of restore mapping name to a map of backup id to restored id.
     *                            Defaults to the old forum post mapped to the new forum post.
     * @param int|null $newcmid The restored course module id. Defaults to the new forum.
     * @param int|null $oldcmid The backed-up course module id. Defaults to the old forum.
     */
    private function restore_rows(array $rows, $usermap = null, $itemmap = null, $newcmid = null, $oldcmid = null) {
        if ($usermap === null) {
            $usermap = array(
                $this->student->id => $this->student->id,
                $this->teacher->id => $this->teacher->id,
            );
        }
        if ($itemmap === null) {
            $itemmap = array('forum_post' => array($this->oldpost->id => $this->newpost->id));
        }

        $plugin = $this->get_restore_plugin($usermap, $itemmap, $newcmid ?? $this->newforum->cmid,
            $oldcmid ?? $this->oldforum->cmid);
        foreach ($rows as $row) {
            $plugin->process_turnitinsim_subs($row);
        }
        $plugin->after_restore_module();
    }

    /**
     * Get the submission rows restored into a module.
     *
     * @param int|null $cmid The course module id. Defaults to the new forum.
     * @return array
     */
    private function get_restored_rows($cmid = null) {
        global $DB;

        return array_values($DB->get_records('plagiarism_turnitinsim_sub', array('cm' => $cmid ?? $this->newforum->cmid),
            'id ASC'));
    }

    /**
     * Create a file with the given name and content.
     *
     * @param int $contextid The context id.
     * @param string $component The component.
     * @param string $filearea The file area.
     * @param int $itemid The item id.
     * @param string $filename The file name.
     * @param string $content The file content.
     * @return stored_file
     */
    private function create_file($contextid, $component, $filearea, $itemid, $filename, $content = 'Same content.') {
        return get_file_storage()->create_file_from_string(array(
            'contextid' => $contextid,
            'component' => $component,
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
        ), $content);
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
     * A row's Turnitin id is only restored if this site holds it for the same user in the backed-up module.
     */
    public function test_restore_requires_turnitinid_of_same_user_in_backed_up_module() {
        global $DB;

        $studentid = '11111111-2222-4333-8444-555555555555';
        $teacherid = '66666666-7777-4888-9999-000000000000';
        foreach (array($this->student->id => $studentid, $this->teacher->id => $teacherid) as $userid => $turnitinid) {
            $DB->insert_record('plagiarism_turnitinsim_sub', array(
                'cm' => $this->oldforum->cmid,
                'userid' => $userid,
                'turnitinid' => $turnitinid,
                'type' => TURNITINSIM_SUBMISSION_TYPE_CONTENT,
            ));
        }

        $row = array(
            'userid' => $this->student->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_CONTENT,
            'itemid' => $this->oldpost->id,
            'status' => TURNITINSIM_SUBMISSION_STATUS_COMPLETE,
        );

        // A made-up id, and another user's id, are not restored.
        $this->restore_rows(array(
            array_merge($row, array('turnitinid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee')),
            array_merge($row, array('turnitinid' => $teacherid)),
        ));
        $this->assertEmpty($this->get_restored_rows());

        // The same user's id from the backed-up module is restored.
        $this->restore_rows(array(array_merge($row, array('turnitinid' => $studentid))));
        $rows = $this->get_restored_rows();
        $this->assertCount(1, $rows);
        $this->assertEquals($studentid, $rows[0]->turnitinid);
    }

    /**
     * Turnitin user rows are restored against the mapped user, and never replace or reuse an existing link.
     */
    public function test_restore_users_maps_user_and_skips_existing_links() {
        global $DB;

        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $DB->insert_record('plagiarism_turnitinsim_users', array('userid' => $this->teacher->id, 'turnitinid' => 'teacher-tii'));
        $DB->insert_record('plagiarism_turnitinsim_users', array('userid' => $other->id, 'turnitinid' => 'other-tii'));

        $backupstudentid = 900001;
        $plugin = $this->get_restore_plugin(
            array($backupstudentid => $this->student->id, $this->teacher->id => $this->teacher->id),
            array(), $this->newforum->cmid, $this->oldforum->cmid
        );

        // Unmapped user, user that already has a link, and a Turnitin id that's already in use.
        $plugin->process_turnitinsim_usrs(array('userid' => $other->id, 'turnitinid' => 'new-tii'));
        $plugin->process_turnitinsim_usrs(array('userid' => $this->teacher->id, 'turnitinid' => 'new-tii'));
        $plugin->process_turnitinsim_usrs(array('userid' => $backupstudentid, 'turnitinid' => 'other-tii'));
        $this->assertFalse($DB->record_exists('plagiarism_turnitinsim_users', array('turnitinid' => 'new-tii')));
        $this->assertFalse($DB->record_exists('plagiarism_turnitinsim_users', array('userid' => $this->student->id)));

        $plugin->process_turnitinsim_usrs(array(
            'userid' => $backupstudentid,
            'turnitinid' => 'student-tii',
            'lasteulaaccepted' => 'v1',
        ));
        $restored = $DB->get_record('plagiarism_turnitinsim_users', array('turnitinid' => 'student-tii'), '*', MUST_EXIST);
        $this->assertEquals($this->student->id, $restored->userid);
        $this->assertEmpty($restored->lasteulaaccepted);
        $this->assertEquals('teacher-tii',
            $DB->get_field('plagiarism_turnitinsim_users', 'turnitinid', array('userid' => $this->teacher->id)));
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

    /**
     * Identical files submitted by different users are each rebound to the file of that user's restored item.
     */
    public function test_restore_file_rebinds_identical_files_to_each_users_item() {
        $otherstudent = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $otheroldpost = $this->create_post($this->course, $this->oldforum, $otherstudent, 'Other post.');
        $othernewpost = $this->create_post($this->course, $this->newforum, $otherstudent, 'Other post.');

        $oldcontextid = context_module::instance($this->oldforum->cmid)->id;
        $newcontextid = context_module::instance($this->newforum->cmid)->id;
        $oldfile = $this->create_file($oldcontextid, 'mod_forum', 'attachment', $this->oldpost->id, 'essay.txt');
        $otheroldfile = $this->create_file($oldcontextid, 'mod_forum', 'attachment', $otheroldpost->id, 'essay.txt');
        $newfile = $this->create_file($newcontextid, 'mod_forum', 'attachment', $this->newpost->id, 'essay.txt');
        $othernewfile = $this->create_file($newcontextid, 'mod_forum', 'attachment', $othernewpost->id, 'essay.txt');

        $rows = array();
        foreach (array(array($this->student, $this->oldpost, $oldfile), array($otherstudent, $otheroldpost, $otheroldfile))
                 as list($user, $post, $file)) {
            $rows[] = array(
                'userid' => $user->id,
                'type' => TURNITINSIM_SUBMISSION_TYPE_FILE,
                'itemid' => $post->id,
                'identifier' => $file->get_pathnamehash(),
                'contenthash' => $file->get_contenthash(),
                'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
            );
        }
        $this->restore_rows($rows, array($this->student->id => $this->student->id, $otherstudent->id => $otherstudent->id),
            array('forum_post' => array($this->oldpost->id => $this->newpost->id, $otheroldpost->id => $othernewpost->id)));

        $restored = $this->get_restored_rows();
        $this->assertCount(2, $restored);
        $this->assertEquals($this->student->id, $restored[0]->userid);
        $this->assertEquals($this->newpost->id, $restored[0]->itemid);
        $this->assertEquals($newfile->get_pathnamehash(), $restored[0]->identifier);
        $this->assertEquals($otherstudent->id, $restored[1]->userid);
        $this->assertEquals($othernewpost->id, $restored[1]->itemid);
        $this->assertEquals($othernewfile->get_pathnamehash(), $restored[1]->identifier);
    }

    /**
     * A file row is not rebound to a file with the same content outside the module's submission areas.
     */
    public function test_restore_file_skips_file_outside_submission_areas() {
        $oldcontextid = context_module::instance($this->oldforum->cmid)->id;
        $newcontextid = context_module::instance($this->newforum->cmid)->id;
        $oldfile = $this->create_file($oldcontextid, 'mod_forum', 'attachment', $this->oldpost->id, 'essay.txt');
        $this->create_file($newcontextid, 'mod_forum', 'intro', $this->newpost->id, 'essay.txt');

        $this->restore_rows(array(array(
            'userid' => $this->student->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_FILE,
            'itemid' => $this->oldpost->id,
            'identifier' => $oldfile->get_pathnamehash(),
            'contenthash' => $oldfile->get_contenthash(),
            'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
        )));

        $this->assertEmpty($this->get_restored_rows());
    }

    /**
     * Identical files in one item are each rebound to the restored file with the original name.
     */
    public function test_restore_file_prefers_file_with_original_name() {
        $oldcontextid = context_module::instance($this->oldforum->cmid)->id;
        $newcontextid = context_module::instance($this->newforum->cmid)->id;
        $oldfirst = $this->create_file($oldcontextid, 'mod_forum', 'attachment', $this->oldpost->id, 'first.txt');
        $oldsecond = $this->create_file($oldcontextid, 'mod_forum', 'attachment', $this->oldpost->id, 'second.txt');
        $newfirst = $this->create_file($newcontextid, 'mod_forum', 'attachment', $this->newpost->id, 'first.txt');
        $newsecond = $this->create_file($newcontextid, 'mod_forum', 'attachment', $this->newpost->id, 'second.txt');

        $rows = array();
        foreach (array($oldsecond, $oldfirst) as $file) {
            $rows[] = array(
                'userid' => $this->student->id,
                'type' => TURNITINSIM_SUBMISSION_TYPE_FILE,
                'itemid' => $this->oldpost->id,
                'identifier' => $file->get_pathnamehash(),
                'contenthash' => $file->get_contenthash(),
                'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
            );
        }
        $this->restore_rows($rows);

        $restored = $this->get_restored_rows();
        $this->assertCount(2, $restored);
        $this->assertEquals($newsecond->get_pathnamehash(), $restored[0]->identifier);
        $this->assertEquals($newfirst->get_pathnamehash(), $restored[1]->identifier);
    }

    /**
     * A quiz file row is rebound to the restored attempt and to the file of one of that attempt's steps.
     */
    public function test_restore_quiz_file_rebinds_to_restored_attempt() {
        $otherstudent = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $quiz = $this->getDataGenerator()->create_module('quiz', array('course' => $this->course->id));
        $contextid = context_module::instance($quiz->cmid)->id;

        $attempt = $this->create_quiz_attempt($quiz->id, $this->student->id, 9001);
        $otherattempt = $this->create_quiz_attempt($quiz->id, $otherstudent->id, 9002);
        $file = $this->create_file($contextid, 'question', 'response_attachments', $attempt->stepid, 'essay.txt');
        $this->create_file($contextid, 'question', 'response_attachments', $otherattempt->stepid, 'essay.txt');

        $oldattemptid = 555;
        $this->restore_rows(array(array(
            'userid' => $this->student->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_FILE,
            'itemid' => $oldattemptid,
            'identifier' => 'deleted',
            'contenthash' => $file->get_contenthash(),
            'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
        )), null, array('quiz_attempt' => array($oldattemptid => $attempt->id)), $quiz->cmid, $quiz->cmid);

        $restored = $this->get_restored_rows($quiz->cmid);
        $this->assertCount(1, $restored);
        $this->assertEquals($attempt->id, $restored[0]->itemid);
        $this->assertEquals($file->get_pathnamehash(), $restored[0]->identifier);
        $this->assertEquals('9001-1', $restored[0]->quizanswer);
    }

    /**
     * Quiz text answers are rebound to the restored attempt and the same answer slot, matched by answer key
     * or, for older rows, by answer text, where attempt, usage and question attempt ids all differ.
     */
    public function test_restore_quiz_answer_rebinds_to_restored_attempt_slot() {
        $oldquiz = $this->getDataGenerator()->create_module('quiz', array('course' => $this->course->id));
        $newquiz = $this->getDataGenerator()->create_module('quiz', array('course' => $this->course->id));
        $answers = array(1 => 'First answer.', 2 => 'Second answer.');
        $oldattempt = $this->create_quiz_attempt($oldquiz->id, $this->student->id, 9001, $answers);
        $newattempt = $this->create_quiz_attempt($newquiz->id, $this->student->id, 9002, $answers);

        $this->assertNotEquals($oldattempt->id, $oldattempt->uniqueid);
        $this->assertNotContains($oldattempt->id, $oldattempt->questionattemptids);
        $this->assertNotEquals($newattempt->id, $newattempt->uniqueid);
        $this->assertNotContains($newattempt->id, $newattempt->questionattemptids);

        $row = array(
            'userid' => $this->student->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_CONTENT,
            'itemid' => $oldattempt->id,
            'status' => TURNITINSIM_SUBMISSION_STATUS_QUEUED,
        );
        $this->restore_rows(array(
            array_merge($row, array('identifier' => sha1('9001-2'))),
            array_merge($row, array('identifier' => sha1('First answer.'))),
        ), null, array('quiz_attempt' => array($oldattempt->id => $newattempt->id)), $newquiz->cmid, $oldquiz->cmid);

        $restored = $this->get_restored_rows($newquiz->cmid);
        $this->assertCount(2, $restored);
        $this->assertEquals($newattempt->id, $restored[0]->itemid);
        $this->assertEquals('9002-2', $restored[0]->quizanswer);
        $this->assertEquals(sha1('9002-2'), $restored[0]->identifier);
        $this->assertEquals($newattempt->id, $restored[1]->itemid);
        $this->assertEquals('9002-1', $restored[1]->quizanswer);
        $this->assertEquals(sha1('9002-1'), $restored[1]->identifier);
    }

    /**
     * A file submission row survives a real course backup and restore, rebound to the restored submission file.
     */
    public function test_backup_and_restore_course_restores_file_submission() {
        global $CFG, $DB, $USER;

        $this->setAdminUser();
        $CFG->backup_file_logger_level = backup::LOG_NONE;

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $group = $this->getDataGenerator()->create_group(array('courseid' => $course->id));
        $assign = $this->getDataGenerator()->create_module('assign', array(
            'course' => $course->id,
            'assignsubmission_file_enabled' => 1,
            'assignsubmission_file_maxfiles' => 1,
            'assignsubmission_file_maxsizebytes' => 1024 * 1024,
        ));

        // Create the submission before the plugin is enabled, so its observers don't act on it.
        $this->getDataGenerator()->get_plugin_generator('mod_assign')->create_submission(array(
            'userid' => $student->id,
            'cmid' => $assign->cmid,
            'file' => 'plagiarism/turnitinsim/tests/fixtures/create_submission_success.json',
        ));
        $oldsubmission = $DB->get_record('assign_submission', array('assignment' => $assign->id, 'userid' => $student->id));
        $oldfiles = get_file_storage()->get_area_files(context_module::instance($assign->cmid)->id,
            'assignsubmission_file', 'submission_files', $oldsubmission->id, 'id', false);
        $this->assertCount(1, $oldfiles);
        $oldfile = reset($oldfiles);

        set_config('enableplagiarism', 1);
        set_config('enabled', 1, 'plagiarism_turnitinsim');
        $DB->insert_record('plagiarism_turnitinsim_mod', array('cm' => $assign->cmid, 'turnitinenabled' => 1));
        $turnitinid = '11111111-2222-4333-8444-555555555555';
        $DB->insert_record('plagiarism_turnitinsim_sub', array(
            'cm' => $assign->cmid,
            'userid' => $student->id,
            'submitter' => $teacher->id,
            'groupid' => $group->id,
            'turnitinid' => $turnitinid,
            'status' => TURNITINSIM_SUBMISSION_STATUS_COMPLETE,
            'identifier' => $oldfile->get_pathnamehash(),
            'itemid' => $oldsubmission->id,
            'type' => TURNITINSIM_SUBMISSION_TYPE_FILE,
            'overallscore' => 42,
        ));

        $bc = new backup_controller(backup::TYPE_1COURSE, $course->id, backup::FORMAT_MOODLE, backup::INTERACTIVE_NO,
            backup::MODE_IMPORT, $USER->id);
        $bc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value(true);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $modulexml = simplexml_load_file(make_backup_temp_directory($backupid) .
            '/activities/assign_' . $assign->cmid . '/module.xml');
        $backedup = $modulexml->xpath('//turnitinsim_subs/turnitinsim_sub');
        $this->assertCount(1, $backedup);
        $this->assertEquals($teacher->id, (string)$backedup[0]->submitter);
        $this->assertEquals($group->id, (string)$backedup[0]->groupid);
        $this->assertEquals($oldfile->get_contenthash(), (string)$backedup[0]->contenthash);

        $newcourseid = restore_dbops::create_new_course($course->fullname, $course->shortname . '_2', $course->category);
        $rc = new restore_controller($backupid, $newcourseid, backup::INTERACTIVE_NO, backup::MODE_GENERAL, $USER->id,
            backup::TARGET_NEW_COURSE);
        $rc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value(true);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        $newcms = get_fast_modinfo($newcourseid)->get_instances_of('assign');
        $this->assertCount(1, $newcms);
        $newcm = reset($newcms);
        $newsubmission = $DB->get_record('assign_submission', array('assignment' => $newcm->instance, 'userid' => $student->id));
        $newfiles = get_file_storage()->get_area_files(context_module::instance($newcm->id)->id,
            'assignsubmission_file', 'submission_files', $newsubmission->id, 'id', false);
        $this->assertCount(1, $newfiles);
        $newfile = reset($newfiles);

        $restored = $this->get_restored_rows($newcm->id);
        $this->assertCount(1, $restored);
        $this->assertEquals($student->id, $restored[0]->userid);
        $this->assertEquals($newsubmission->id, $restored[0]->itemid);
        $this->assertEquals($newfile->get_pathnamehash(), $restored[0]->identifier);
        $this->assertEquals($turnitinid, $restored[0]->turnitinid);
        $this->assertEquals(TURNITINSIM_SUBMISSION_STATUS_COMPLETE, $restored[0]->status);
        $this->assertEquals(42, $restored[0]->overallscore);
    }

    /**
     * Create a quiz attempt with one question attempt, and one step, per answer.
     *
     * @param int $quizid The quiz id.
     * @param int $userid The user id.
     * @param int $usageid The question usage id.
     * @param array $answers Map of slot to response summary.
     * @return stdClass The quiz attempt, with the first step id in stepid and question attempt ids by slot in
     *                  questionattemptids.
     */
    private function create_quiz_attempt($quizid, $userid, $usageid, array $answers = array(1 => null)) {
        global $DB;

        $stepid = null;
        $questionattemptids = array();
        foreach ($answers as $slot => $responsesummary) {
            $questionattemptids[$slot] = $DB->insert_record('question_attempts', (object)array(
                'questionusageid' => $usageid,
                'slot' => $slot,
                'questionid' => 1,
                'maxmark' => 1,
                'minfraction' => 0,
                'timemodified' => time(),
                'responsesummary' => $responsesummary,
            ));
            $step = $DB->insert_record('question_attempt_steps', (object)array(
                'questionattemptid' => $questionattemptids[$slot],
                'sequencenumber' => 1,
                'state' => 'complete',
                'timecreated' => time(),
                'userid' => $userid,
            ));
            $stepid = $stepid ?? $step;
        }

        $attempt = (object)array(
            'quiz' => $quizid,
            'userid' => $userid,
            'attempt' => 1,
            'uniqueid' => $usageid,
            'layout' => '1,0',
            'currentpage' => 0,
            'preview' => 0,
            'state' => 'finished',
            'timestart' => time(),
            'timefinish' => time(),
            'timemodified' => time(),
            'timemodifiedoffline' => time(),
        );
        $attempt->id = $DB->insert_record('quiz_attempts', $attempt);
        $attempt->stepid = $stepid;
        $attempt->questionattemptids = $questionattemptids;

        return $attempt;
    }
}
