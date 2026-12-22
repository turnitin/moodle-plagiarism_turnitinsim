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
 * Tests for plagiarism_turnitinsim_submission::is_resendable().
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
     * Submissions in a non-resendable state are rejected.
     *
     * @param string $status The submission status.
     * @param string|null $errormessage The stored error message.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('non_resendable_provider')]
    public function test_not_resendable(string $status, ?string $errormessage): void {
        $this->assertFalse($this->create_submission($status, $errormessage)->is_resendable());
    }

    /**
     * Submissions in a resendable state are accepted.
     *
     * @param string $status The submission status.
     * @param string|null $errormessage The stored error message.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('resendable_provider')]
    public function test_resendable(string $status, ?string $errormessage): void {
        $this->assertTrue($this->create_submission($status, $errormessage)->is_resendable());
    }
}
