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
 * Unit tests for the plagiarism_turnitinsim digital receipt messages.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2026 Turnitin
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_turnitinsim\message;

/**
 * Tests that digital receipt messages escape every interpolated value.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(receipt_formatter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(receipt_student::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(receipt_instructor::class)]
final class receipt_test extends \advanced_testcase {

    /** HTML payload with an event handler. */
    const PAYLOAD = '<img src=x onerror=alert(1)>';

    /**
     * Build receipt input where every field holds the payload.
     *
     * @return array
     */
    private function malicious_input(): array {
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        return [
            'firstname' => 'First' . self::PAYLOAD,
            'lastname' => 'Last' . self::PAYLOAD,
            'submission_title' => 'Title' . self::PAYLOAD,
            'module_name' => 'Module' . self::PAYLOAD,
            'course_fullname' => 'Course' . self::PAYLOAD,
            'submission_date' => 'Date' . self::PAYLOAD,
            'submission_id' => 'Id"><script>alert(2)</script>',
            'cmid' => $module->cmid,
            'courseid' => $course->id,
        ];
    }

    /**
     * Assert that a message has no executable injected markup.
     *
     * With formatstringstriptags off, format_string() may keep purified tags such as
     * <img src="x" alt="x" />, but never scripts or event handlers.
     *
     * @param string $message The built message.
     */
    private function assert_no_injected_html(string $message): void {
        $this->assertStringNotContainsString('<script', $message);
        $this->assertDoesNotMatchRegularExpression('/<[^>]*\son\w+\s*=/i', $message);
        if (get_config('core', 'formatstringstriptags')) {
            $this->assertStringNotContainsString('<img', $message);
        }
    }

    /**
     * Data provider for the site setting that decides how format_string() treats tags.
     *
     * @return array
     */
    public static function striptags_provider(): array {
        return [
            'format_string strips tags' => [1],
            'format_string cleans HTML' => [0],
        ];
    }

    /**
     * Test that the student receipt escapes every field.
     *
     * @dataProvider striptags_provider
     * @param int $striptags Value for $CFG->formatstringstriptags.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('striptags_provider')]
    public function test_student_build_message_escapes_all_fields(int $striptags): void {
        $this->resetAfterTest();
        set_config('formatstringstriptags', $striptags);

        $message = (new receipt_student())->build_message($this->malicious_input());

        $this->assert_no_injected_html($message);
        // The lang string's own markup is kept.
        $this->assertStringContainsString('<strong>', $message);
        // Plain-text fields are escaped, not dropped.
        $this->assertStringContainsString('First&lt;img src=x onerror=alert(1)&gt;', $message);
        $this->assertStringContainsString('Title&lt;img src=x onerror=alert(1)&gt;', $message);
        $this->assertStringContainsString('Id&quot;&gt;&lt;script&gt;', $message);
    }

    /**
     * Test that the instructor receipt escapes every field.
     *
     * @dataProvider striptags_provider
     * @param int $striptags Value for $CFG->formatstringstriptags.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('striptags_provider')]
    public function test_instructor_build_message_escapes_all_fields(int $striptags): void {
        $this->resetAfterTest();
        set_config('formatstringstriptags', $striptags);

        $message = (new receipt_instructor())->build_message($this->malicious_input());

        $this->assert_no_injected_html($message);
        $this->assertStringContainsString('<strong>', $message);
        $this->assertStringContainsString('Title&lt;img src=x onerror=alert(1)&gt;', $message);
        $this->assertStringContainsString('Id&quot;&gt;&lt;script&gt;', $message);
    }

    /**
     * Test that ampersands in names are encoded once, not twice.
     */
    public function test_build_message_does_not_double_encode(): void {
        $this->resetAfterTest();

        $input = $this->malicious_input();
        $input['module_name'] = 'Essays & Reports';
        $input['course_fullname'] = 'History & Politics';
        $input['submission_title'] = 'Q&A.docx';

        $message = (new receipt_student())->build_message($input);

        $this->assertStringContainsString('Essays &amp; Reports', $message);
        $this->assertStringContainsString('History &amp; Politics', $message);
        $this->assertStringContainsString('Q&amp;A.docx', $message);
        $this->assertStringNotContainsString('&amp;amp;', $message);
    }

    /**
     * Test that build_message still works when no context ids are supplied.
     */
    public function test_build_message_without_context_ids(): void {
        $this->resetAfterTest();

        $input = $this->malicious_input();
        unset($input['cmid'], $input['courseid']);

        $message = (new receipt_instructor())->build_message($input);

        $this->assert_no_injected_html($message);
        $this->assertStringContainsString('Module', $message);
    }

    /**
     * Test that receipts sent to the student and instructors escape stored HTML end to end.
     *
     * The activity name, course name and Turnitin id are written straight to the database,
     * as a course restore would, so no form cleaning is applied.
     */
    public function test_send_digital_receipts_escapes_html(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/plagiarism/turnitinsim/lib.php');
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_user();
        $instructor = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $generator->enrol_user($instructor->id, $course->id, 'editingteacher');

        $module = $generator->create_module('assign', ['course' => $course->id]);
        $DB->set_field('assign', 'name', 'Module' . self::PAYLOAD, ['id' => $module->id]);
        $DB->set_field('course', 'fullname', 'Course' . self::PAYLOAD, ['id' => $course->id]);

        $tssubmission = new \plagiarism_turnitinsim_submission(new \plagiarism_turnitinsim_request());
        $tssubmission->setcm($module->cmid);
        $tssubmission->setuserid($student->id);
        $tssubmission->setsubmitter($student->id);
        $tssubmission->setturnitinid('Id"><script>alert(2)</script>');
        $tssubmission->setsubmittedtime(time());

        $sink = $this->redirectMessages();
        $tssubmission->send_digital_receipts('Title' . self::PAYLOAD . '.txt');
        $messages = $sink->get_messages();
        $sink->close();

        // One receipt for the student, one for the instructor.
        $this->assertCount(2, $messages);
        $recipients = array_map(fn($m) => (int) $m->useridto, $messages);
        $this->assertContains((int) $student->id, $recipients);
        $this->assertContains((int) $instructor->id, $recipients);

        foreach ($messages as $message) {
            $this->assert_no_injected_html($message->fullmessagehtml);
            $this->assertStringContainsString('Title&lt;img src=x onerror=alert(1)&gt;.txt', $message->fullmessagehtml);
            // The plain-text body has no HTML markup.
            $this->assertStringNotContainsString('<strong>', $message->fullmessage);
            // html_to_text() decodes escaped user input, so fullmessage must not be declared as HTML.
            $this->assertEquals(FORMAT_PLAIN, $message->fullmessageformat);
        }
    }
}
