<?php
/**
 * Tests for resending submissions to Turnitin.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2026 Turnitin
 * @author    Isaac Xiong <ixiong@turnitin.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/turnitinsim/lib.php');

/**
 * Tests for plagiarism_turnitinsim_submission::is_resendable() and requeue_for_resend().
 */
#[\PHPUnit\Framework\Attributes\CoversClass(plagiarism_turnitinsim_submission::class)]
final class submission_resend_test extends advanced_testcase {

    /**
     * Reset the database after each test.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Insert a submission record and load it.
     *
     * @param string $status The submission status.
     * @param string|null $errormessage The stored error message.
     * @return plagiarism_turnitinsim_submission
     */
    private function create_submission(string $status, ?string $errormessage = null): plagiarism_turnitinsim_submission {
        global $DB;

        $id = $DB->insert_record('plagiarism_turnitinsim_sub', (object)[
            'cm' => 1,
            'userid' => 2,
            'submitter' => 2,
            'turnitinid' => '0ec9141f-3390-460e-8d2f-a4080080e749',
            'status' => $status,
            'identifier' => 'PATHNAMEHASH',
            'itemid' => 1,
            'type' => 'file',
            'errormessage' => $errormessage,
            'tiiattempts' => 3,
            'tiiretrytime' => time() + 3600,
        ]);

        return new plagiarism_turnitinsim_submission(new plagiarism_turnitinsim_request(), $id);
    }

    /**
     * Data provider of statuses that must never be resent.
     *
     * @return array
     */
    public static function non_resendable_provider(): array {
        return [
            'eula not accepted' => [TURNITINSIM_SUBMISSION_STATUS_EULA_NOT_ACCEPTED, null],
            'complete' => [TURNITINSIM_SUBMISSION_STATUS_COMPLETE, null],
            'queued' => [TURNITINSIM_SUBMISSION_STATUS_QUEUED, null],
            'created' => [TURNITINSIM_SUBMISSION_STATUS_CREATED, null],
            'uploaded' => [TURNITINSIM_SUBMISSION_STATUS_UPLOADED, null],
            'requested' => [TURNITINSIM_SUBMISSION_STATUS_REQUESTED, null],
            'processing' => [TURNITINSIM_SUBMISSION_STATUS_PROCESSING, null],
            'empty or deleted' => [TURNITINSIM_SUBMISSION_STATUS_EMPTY_DELETED, null],
            'unknown status' => ['nonconstantstring', null],
            'error: cannot extract text' => [TURNITINSIM_SUBMISSION_STATUS_ERROR,
                TURNITINSIM_SUBMISSION_STATUS_CANNOT_EXTRACT_TEXT],
            'error: too large' => [TURNITINSIM_SUBMISSION_STATUS_ERROR, TURNITINSIM_SUBMISSION_STATUS_TOO_LARGE],
            'error: corrupt file' => [TURNITINSIM_SUBMISSION_STATUS_ERROR, TURNITINSIM_SUBMISSION_STATUS_CORRUPT_FILE],
        ];
    }

    /**
     * Data provider of statuses that may be resent.
     *
     * @return array
     */
    public static function resendable_provider(): array {
        return [
            'not sent' => [TURNITINSIM_SUBMISSION_STATUS_NOT_SENT, null],
            'error: generic' => [TURNITINSIM_SUBMISSION_STATUS_ERROR, 'random_string_that_is_not_a_constant'],
            'error: no message' => [TURNITINSIM_SUBMISSION_STATUS_ERROR, null],
        ];
    }

    /**
     * Submissions in a non-resendable state are left untouched.
     *
     * @param string $status The submission status.
     * @param string|null $errormessage The stored error message.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('non_resendable_provider')]
    public function test_requeue_rejected(string $status, ?string $errormessage): void {
        global $DB;

        $submission = $this->create_submission($status, $errormessage);
        $before = $DB->get_record('plagiarism_turnitinsim_sub', ['id' => $submission->getid()]);

        $this->assertFalse($submission->is_resendable());
        $this->assertFalse($submission->requeue_for_resend());
        $this->assertEquals($before, $DB->get_record('plagiarism_turnitinsim_sub', ['id' => $submission->getid()]));
    }

    /**
     * Submissions in a resendable state are queued with retry counters and error cleared.
     *
     * @param string $status The submission status.
     * @param string|null $errormessage The stored error message.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('resendable_provider')]
    public function test_requeue_allowed(string $status, ?string $errormessage): void {
        global $DB;

        $submission = $this->create_submission($status, $errormessage);

        $this->assertTrue($submission->is_resendable());
        $this->assertTrue($submission->requeue_for_resend());

        $record = $DB->get_record('plagiarism_turnitinsim_sub', ['id' => $submission->getid()]);
        $this->assertEquals(TURNITINSIM_SUBMISSION_STATUS_QUEUED, $record->status);
        $this->assertEquals(0, $record->tiiattempts);
        $this->assertEquals(0, $record->tiiretrytime);
        $this->assertEquals('', (string)$record->errormessage);
        $this->assertEquals(TURNITINSIM_SUBMISSION_STATUS_QUEUED, $submission->getstatus());
    }

    /**
     * A submission whose stored state changed after it was loaded is not re-queued.
     */
    public function test_requeue_rejected_when_state_changed_concurrently(): void {
        global $DB;

        $submission = $this->create_submission(TURNITINSIM_SUBMISSION_STATUS_NOT_SENT);
        $DB->set_field('plagiarism_turnitinsim_sub', 'status', TURNITINSIM_SUBMISSION_STATUS_COMPLETE,
            ['id' => $submission->getid()]);

        $this->assertFalse($submission->requeue_for_resend());
        $this->assertEquals(TURNITINSIM_SUBMISSION_STATUS_COMPLETE,
            $DB->get_field('plagiarism_turnitinsim_sub', 'status', ['id' => $submission->getid()]));
    }

    /**
     * A second resend of the same submission is rejected.
     */
    public function test_requeue_twice_rejected(): void {
        $submission = $this->create_submission(TURNITINSIM_SUBMISSION_STATUS_ERROR, 'random_string_that_is_not_a_constant');

        $this->assertTrue($submission->requeue_for_resend());
        $reloaded = new plagiarism_turnitinsim_submission(new plagiarism_turnitinsim_request(), $submission->getid());
        $this->assertFalse($reloaded->requeue_for_resend());
    }
}
