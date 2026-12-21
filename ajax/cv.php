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
 * Ajax functionality related to Turnitin Cloud Viewer.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2017 Turnitin
 * @author    John McGettrick <jmcgettrick@turnitin.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__."/../../../config.php");
require_once(__DIR__."/../lib.php");

require_login();

$action = required_param('action', PARAM_ALPHAEXT);
$submissionid = required_param('submissionid', PARAM_INT);

require_sesskey();

@header('Content-Type: application/json; charset=utf-8');

switch ($action) {
    case "request_cv_launch":
        $tssubmission = plagiarism_turnitinsim_submission::require_access(
            $submissionid,
            plagiarism_turnitinsim_submission::ACCESS_VIEW
        );

        if ($tssubmission->getstatus() !== TURNITINSIM_SUBMISSION_STATUS_COMPLETE
                || empty($tssubmission->getturnitinid())) {
            throw new moodle_exception('submissiondisplaystatus:pending', 'plagiarism_turnitinsim');
        }

        $response = $tssubmission->request_cv_launch_url();
        if (empty($response)) {
            throw new moodle_exception('taskoutputfailedcvlaunchurl', 'plagiarism_turnitinsim', '',
                $tssubmission->getturnitinid());
        }
        echo $response;
        break;

    default:
        throw new moodle_exception('invalidparameter', 'debug');
}
