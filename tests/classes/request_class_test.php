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
 * Unit tests for plagiarism/turnitinsim/classes/callback.class.php.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2017 Turnitin
 * @author    John McGettrick <jmcgettrick@turnitin.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/turnitinsim/lib.php');
require_once($CFG->dirroot . '/plagiarism/turnitinsim/classes/callback.class.php');
require_once($CFG->dirroot . '/plagiarism/turnitinsim/tests/utilities.php');

/**
 * Tests for Turnitin Integrity submission class.
 */
class request_class_test extends advanced_testcase {

    /**
     * Set config for use in the tests.
     */
    public function setUp(): void {
        // Set plugin as enabled in config for this module type.
        set_config('turnitinapiurl', 'https://moodle-phpunit.turnitin.com', 'plagiarism_turnitinsim');
        set_config('turnitinapikey', 1234, 'plagiarism_turnitinsim');
        set_config('turnitinenablelogging', 0, 'plagiarism_turnitinsim');
    }

    /**
     * Test connection test method.
     */
    public function test_connection_test() {
        $this->resetAfterTest();

        // Get the response for a successful connection test.
        $responsesuccess = file_get_contents(__DIR__ . '/../fixtures/get_webhook_success.json');
        $responsefailure = file_get_contents(__DIR__ . '/../fixtures/get_webhook_failure.json');

        // Mock API request class.
        $tsrequest = $this->getMockBuilder(plagiarism_turnitinsim_request::class)
            ->onlyMethods(['send_request'])
            ->setConstructorArgs([TURNITINSIM_ENDPOINT_WEBHOOKS])
            ->getMock();

        // Test connection should return failed if url is missing.
        $result = $tsrequest->test_connection("", "key");
        $responsesuccessparsed = (array)json_decode($result);
        $this->assertEquals(TURNITINSIM_HTTP_BAD_REQUEST, $responsesuccessparsed['connection_status']);

        // Test connection should return failed if key is missing.
        $result = $tsrequest->test_connection("url", "");
        $responsesuccessparsed = (array)json_decode($result);
        $this->assertEquals(TURNITINSIM_HTTP_BAD_REQUEST, $responsesuccessparsed['connection_status']);

        // Test connection should return failed if url is invalid TII url.
        $result = $tsrequest->test_connection("http://abcd.tii.com", "key");
        $responsesuccessparsed = (array)json_decode($result);
        $this->assertEquals(TURNITINSIM_HTTP_BAD_REQUEST, $responsesuccessparsed['connection_status']);

        // Test connection should return failed if url doesn't end with /api.
        $result = $tsrequest->test_connection("http://abcd.turnitin.com", "key");
        $responsesuccessparsed = (array)json_decode($result);
        $this->assertEquals(TURNITINSIM_HTTP_BAD_REQUEST, $responsesuccessparsed['connection_status']);

        // Mock API send request method.
        $tsrequest->expects($this->exactly(6))
            ->method('send_request')
            ->willReturnOnConsecutiveCalls($responsesuccess, $responsesuccess, $responsesuccess, $responsesuccess,
                $responsesuccess, $responsefailure);

        // Test connection.
        $result = $tsrequest->test_connection("https://test.turnitin.com/api", "key");

        // Test that the connection was successful.
        $responsesuccessparsed = (array)json_decode($result);
        $this->assertEquals(TURNITINSIM_HTTP_OK, $responsesuccessparsed['connection_status']);

        // Test connection.
        $result = $tsrequest->test_connection("https://test.turnitin.org/api", "key");

        // Test that the connection was successful.
        $responsesuccessparsed = (array)json_decode($result);
        $this->assertEquals(TURNITINSIM_HTTP_OK, $responsesuccessparsed['connection_status']);

        // Test connection.
        $result = $tsrequest->test_connection("https://test.turnitin.dev/api", "key");

        // Test that the connection was successful.
        $responsesuccessparsed = (array)json_decode($result);
        $this->assertEquals(TURNITINSIM_HTTP_OK, $responsesuccessparsed['connection_status']);

        // Test connection.
        $result = $tsrequest->test_connection("https://test.turnitinuk.com/api", "key");

        // Test that the connection was successful.
        $responsesuccessparsed = (array)json_decode($result);
        $this->assertEquals(TURNITINSIM_HTTP_OK, $responsesuccessparsed['connection_status']);

        // Test connection.
        $result = $tsrequest->test_connection("https://test.tii-sandbox.com/api", "key");

        // Test that the connection was successful.
        $responsesuccessparsed = (array)json_decode($result);
        $this->assertEquals(TURNITINSIM_HTTP_OK, $responsesuccessparsed['connection_status']);

        // Test connection when expecting a failure.
        $result = $tsrequest->test_connection("https://test.turnitin.com/api", "key");

        // Test that the connection failed.
        $responsefailedparsed = (array)json_decode($result);
        $this->assertEquals(TURNITINSIM_HTTP_BAD_REQUEST, $responsefailedparsed['connection_status']);
    }

    /**
     * Test that connection test rejects URLs that previously bypassed the domain check, without sending a request.
     */
    public function test_connection_test_rejects_bypass_urls() {
        $this->resetAfterTest();

        $tsrequest = $this->getMockBuilder(plagiarism_turnitinsim_request::class)
            ->onlyMethods(['send_request'])
            ->getMock();
        $tsrequest->expects($this->never())->method('send_request');

        $urls = [
            'https://evil.com/x.turnitin.com',
            'https://evil.com?a.turnitin.com',
            'https://evil.com#.turnitin.com',
            'https://169.254.169.254/.turnitin.com',
            "https://evil.com\nx.turnitin.com",
            'https://acme.turnitin.com.evil.com',
            'http://test.turnitin.com/api',
            'https://example.com',
        ];
        foreach ($urls as $url) {
            $result = (array)json_decode($tsrequest->test_connection($url, 'key'));
            $this->assertEquals(TURNITINSIM_HTTP_BAD_REQUEST, $result['connection_status'], $url);
        }
    }

    /**
     * Test API URL normalisation.
     *
     * @dataProvider normalise_api_url_provider
     * @param mixed $url The URL to normalise.
     * @param string|false $expected The expected result.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('normalise_api_url_provider')]
    public function test_normalise_api_url($url, $expected) {
        $this->resetAfterTest();

        $this->assertSame($expected, plagiarism_turnitinsim_request::normalise_api_url($url));
    }

    /**
     * Data provider for test_normalise_api_url.
     *
     * @return array
     */
    public static function normalise_api_url_provider(): array {
        return [
            'base url' => ['https://test.turnitin.com', 'https://test.turnitin.com'],
            'trailing slash' => ['https://test.turnitin.com/', 'https://test.turnitin.com'],
            'api suffix' => ['https://test.turnitin.com/api', 'https://test.turnitin.com'],
            'api suffix trailing slash' => ['https://test.turnitin.com/api/', 'https://test.turnitin.com'],
            'surrounding whitespace' => ['  https://test.turnitin.com  ', 'https://test.turnitin.com'],
            'uppercase' => ['HTTPS://Test.Turnitin.COM', 'https://test.turnitin.com'],
            'turnitinuk.com' => ['https://test.turnitinuk.com', 'https://test.turnitinuk.com'],
            'turnitin.net' => ['https://test.turnitin.net', 'https://test.turnitin.net'],
            'turnitin.dev' => ['https://test.turnitin.dev', 'https://test.turnitin.dev'],
            'turnitin.org' => ['https://test.turnitin.org', 'https://test.turnitin.org'],
            'tii-sandbox.com' => ['https://test.tii-sandbox.com', 'https://test.tii-sandbox.com'],
            'nested subdomain' => ['https://a.b.turnitin.com', 'https://a.b.turnitin.com'],
            'bare allowed domain' => ['https://turnitin.com', false],
            'non-turnitin domain' => ['https://example.com', false],
            'allowed domain as prefix' => ['https://acme.turnitin.com.evil.com', false],
            'allowed domain as suffix without dot' => ['https://evil-turnitin.com', false],
            'similar tld' => ['https://test.turnitin.co', false],
            'empty' => ['', false],
            'null' => [null, false],
            'no scheme' => ['test.turnitin.com', false],
            'http' => ['http://test.turnitin.com', false],
            'ftp' => ['ftp://test.turnitin.com', false],
            'credentials' => ['https://user:pass@test.turnitin.com', false],
            'userinfo host spoof' => ['https://test.turnitin.com@evil.com', false],
            'port' => ['https://test.turnitin.com:8443', false],
            'query' => ['https://evil.com?a.turnitin.com', false],
            'empty query' => ['https://test.turnitin.com?', false],
            'fragment' => ['https://evil.com#.turnitin.com', false],
            'other path' => ['https://evil.com/x.turnitin.com', false],
            'api subpath' => ['https://test.turnitin.com/api/v1', false],
            'api in middle' => ['https://test.turnitin.com/api/x/api', false],
            'newline' => ["https://evil.com\nx.turnitin.com", false],
            'internal space' => ['https://test turnitin.com', false],
            'backslash' => ['https://evil.com\\@test.turnitin.com', false],
            'ipv4' => ['https://169.254.169.254', false],
            'ipv4 shorthand' => ['https://0x7f.1', false],
            'ipv6' => ['https://[::1]', false],
            'single label' => ['https://localhost', false],
            'missing host' => ['https:///api', false],
        ];
    }

    /**
     * Test that language and locale are returned as expected.
     */
    public function test_get_language() {
        global $SESSION;

        $this->resetAfterTest();

        // Test that a supported language is returned.
        $SESSION->lang = 'de';

        $tsrequest = new plagiarism_turnitinsim_request();
        $lang = $tsrequest->get_language();
        $this->assertEquals('de', $lang->langcode);
        $this->assertEquals('de-DE', $lang->localecode);

        // Test that English is returned for an unsupported language.
        $SESSION->lang = 'zh';

        $lang = $tsrequest->get_language();
        $this->assertEquals('en', $lang->langcode);
        $this->assertEquals('en-US', $lang->localecode);
    }
}