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
 * Endpoint for handling callbacks from Turnitin.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2017 Turnitin
 * @author    John McGettrick <jmcgettrick@turnitin.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Webhook callbacks are unauthenticated machine requests; do not start or write a session.
define('NO_MOODLE_COOKIES', true);

// @codingStandardsIgnoreLine
require_once(__DIR__."/../../config.php");
require_once(__DIR__."/lib.php");
require_once(__DIR__."/locallib.php");
require_once(__DIR__."/classes/callback.class.php");

$PAGE->set_context(context_system::instance());

$tscallback = new plagiarism_turnitinsim_callback();

// Get headers and body from request.
$reqheaders = array_change_key_case(plagiarism_turnitinsim_get_request_headers(), CASE_LOWER);
$requeststring = file_get_contents('php://input');

// Verify that callback is genuine before any logging, parsing or outbound calls. Exit if not.
$signature = $reqheaders['x-turnitin-signature'] ?? '';
if (!$tscallback->is_valid_signature($requeststring, $signature)) {
    $tscallback->report_invalid_signature();

    http_response_code(401);
    echo get_string('webhookincorrectsignature', 'plagiarism_turnitinsim');
    exit;
}

$logger = new plagiarism_turnitinsim_logger();
$params = (object)json_decode($requeststring, true);

$pluginconfig = get_config('plagiarism_turnitinsim');

// Log out webhook request.
if ($pluginconfig->turnitinenablelogging) {
    $logger->info('-------- WEBHOOK START --------');
    $logger->info('WEBHOOK HEADERS: ', $reqheaders);

    $logger->info('WEBHOOK REQUEST: '.$requeststring);
}

$eventtype = isset($reqheaders['x-turnitin-eventtype']) ? $reqheaders['x-turnitin-eventtype'] : '';

// Only handle callbacks for submissions owned by this Moodle instance, as an API scope may have multiple webhook URLs.
$idfields = array(
    TURNITINSIM_SUBMISSION_COMPLETE => 'id',
    TURNITINSIM_SIMILARITY_COMPLETE => 'submission_id',
    TURNITINSIM_SIMILARITY_UPDATED => 'submission_id',
);
if (isset($idfields[$eventtype])) {
    $idfield = $idfields[$eventtype];
    $turnitinid = (isset($params->$idfield) && is_scalar($params->$idfield)) ? (string)$params->$idfield : '';

    $submission = false;
    if ($turnitinid !== '') {
        $submission = $DB->get_record('plagiarism_turnitinsim_sub', array('turnitinid' => $turnitinid));
    }

    $ignorereason = '';
    if ($turnitinid === '') {
        $ignorereason = 'missing '.$idfield.' in payload';
    } else if (!$submission) {
        $ignorereason = 'ignored non-owned callback';
    } else if ($eventtype == TURNITINSIM_SUBMISSION_COMPLETE &&
        $submission->status !== TURNITINSIM_SUBMISSION_STATUS_UPLOADED) {
        $ignorereason = 'duplicate or stale callback (local status '.$submission->status.')';
    }

    if ($ignorereason !== '') {
        if ($pluginconfig->turnitinenablelogging) {
            $logger->info('WEBHOOK IGNORED: '.$ignorereason.'. Event type: '.$eventtype.', submission id: '.$turnitinid);
            $logger->info('-------- WEBHOOK END --------');
        }
        http_response_code(200);
        exit;
    }
}

// Handle Submission complete callback.
if ($eventtype == TURNITINSIM_SUBMISSION_COMPLETE) {
    $tssubmission = new plagiarism_turnitinsim_submission( new plagiarism_turnitinsim_request(), $submission->id );

    // If webhook comes after submission response then no need to handle it.
    if ($tssubmission->getstatus() == TURNITINSIM_SUBMISSION_STATUS_UPLOADED) {
        $tssubmission->handle_upload_response($params, $params->title);
    }

    // Request report to be generated if required.
    if ($tssubmission->gettogenerate() == 1 && $tssubmission->getgenerationtime() <= time()) {
        $tssubmission->request_turnitin_report_generation();
    }
}

// Handle Similarity complete callback.
if ($eventtype == TURNITINSIM_SIMILARITY_COMPLETE || $eventtype == TURNITINSIM_SIMILARITY_UPDATED) {
    $tssubmission = new plagiarism_turnitinsim_submission( new plagiarism_turnitinsim_request(), $submission->id );

    $tssubmission->handle_similarity_response($params);
}

if ($pluginconfig->turnitinenablelogging) {
    $logger->info('-------- WEBHOOK END --------');
}
