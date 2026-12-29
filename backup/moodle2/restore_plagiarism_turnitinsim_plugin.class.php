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
 * Restore code for plagiarism/turnitinsim.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2018 Turnitin
 * @author    John McGettrick <jmcgettrick@turnitin.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/turnitinsim/lib.php');

/**
 * Used when restoring data created by the plugin.
 */
class restore_plagiarism_turnitinsim_plugin extends restore_plagiarism_plugin {

    /**
     * Submission columns that are taken from the backup as-is. Every other column is either rebuilt
     * from the restore (cm, userid, submitter, itemid, identifier) or left at its default.
     */
    const RESTORED_SUBMISSION_FIELDS = array(
        'turnitinid', 'status', 'submittedtime', 'togenerate', 'generationtime', 'overallscore',
        'requestedtime', 'errormessage'
    );

    /**
     * Return the paths of the module data along with the function used for restoring that data.
     */
    protected function define_module_plugin_structure() {
        $paths = array();
        $paths[] = new restore_path_element('turnitinsim_mods', $this->get_pathfor('turnitinsim_mods/turnitinsim_mod'));
        $paths[] = new restore_path_element('turnitinsim_subs', $this->get_pathfor('turnitinsim_subs/turnitinsim_sub'));
        $paths[] = new restore_path_element('turnitinsim_usrs', $this->get_pathfor('turnitinsim_usrs/turnitinsim_usr'));

        return $paths;
    }

    /**
     * Restore the Turnitin settings for this module.
     *
     * @param object $data object The data we are restoring.
     * @throws dml_exception
     */
    public function process_turnitinsim_mods($data) {
        global $DB;

        $data = (object)$data;
        $data->cm = $this->task->get_moduleid();

        $DB->insert_record('plagiarism_turnitinsim_mod', $data);
    }

    /**
     * Restore the links to Turnitin submissions.
     * This will only be done if the module is from the same site from where it was backed up
     * and if the Turnitin submission does not currently exist in the database.
     *
     * @param object $data The data we are restoring.
     * @throws dml_exception
     */
    public function process_turnitinsim_subs($data) {
        global $DB, $SESSION;

        if ($this->task->is_samesite()) {
            $data = (object)$data;

            if (!empty($data->turnitinid) &&
                !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $data->turnitinid)) {
                return;
            }

            $turnitinid = $data->turnitinid ?? null;
            $params = array('turnitinid' => $turnitinid, 'cm' => $this->task->get_moduleid());
            $recordexists = (!empty($turnitinid)) ? $DB->record_exists('plagiarism_turnitinsim_sub', $params) : false;

            // Only restore submissions for users that are part of this restore.
            $userid = $this->get_mappingid('user', $data->userid ?? 0);
            if (empty($userid)) {
                return;
            }

            // At this point Moodle has not restored the necessary submission files so we can not relink them.
            // This means we will have to relink the submissions in the after_restore_module method below.
            // The rows of every module in the restore are collected here, so record which module each row belongs to.
            if (!$recordexists) {
                $data->cm = $this->task->get_moduleid();
                $data->oldcm = $this->task->get_old_moduleid();
                $data->userid = $userid;

                $SESSION->tsrestore[] = $data;
            }
        }
    }

    /**
     * Restore the Turnitin users.
     * This will only be done if the module is from the same site from where it was backed up
     * and if the Turnitin user id does not currently exist in the database.
     *
     * @param object $data The data we are restoring.
     * @throws dml_exception
     */
    public function process_turnitinsim_usrs($data) {
        global $DB;

        if ($this->task->is_samesite()) {
            $data = (object)$data;
            $recordexists = (!empty($data->turnitinid)) ?
                $DB->record_exists('plagiarism_turnitinsim_users', array('turnitinid' => $data->turnitinid)) : false;

            if (!$recordexists) {
                $DB->insert_record('plagiarism_turnitinsim_users', $data);
            }
        }
    }

    /**
     * Restore the links to submissions that have been sent to Turnitin.
     */
    public function after_restore_module() {
        global $DB, $SESSION;

        if (!isset($SESSION->tsrestore)) {
            return;
        }

        foreach ($SESSION->tsrestore as $data) {
            $record = $this->build_restored_submission($data);
            if ($record) {
                $DB->insert_record('plagiarism_turnitinsim_sub', $record);
            }
        }

        unset($SESSION->tsrestore);
    }

    /**
     * Build the submission record to insert for a restored backup row.
     *
     * The row is relinked to a file or text item inside the restored module. Rows of an unknown type, or
     * whose file or text can not be found in the restored module, are not restored.
     *
     * @param object $data The backup row, with cm, oldcm and userid set by process_turnitinsim_subs.
     * @return stdClass|null The record to insert, or null if the row should not be restored.
     * @throws dml_exception
     */
    protected function build_restored_submission($data) {
        global $DB;

        $type = $data->type ?? null;
        if ($type !== TURNITINSIM_SUBMISSION_TYPE_FILE && $type !== TURNITINSIM_SUBMISSION_TYPE_CONTENT) {
            return null;
        }

        $cm = get_coursemodule_from_id('', $data->cm);
        if (!$cm || empty($data->userid)) {
            return null;
        }

        $record = new stdClass();
        $record->cm = $cm->id;
        $record->userid = $data->userid;
        $record->submitter = $data->userid;
        $record->type = $type;
        foreach (self::RESTORED_SUBMISSION_FIELDS as $field) {
            if (isset($data->$field)) {
                $record->$field = $data->$field;
            }
        }

        if ($type == TURNITINSIM_SUBMISSION_TYPE_FILE) {
            // Get new itemid for files, from the files restored into this module.
            if (empty($data->contenthash)) {
                return null;
            }

            $filerecord = $DB->get_records_select(
                'files',
                'contextid = ? AND contenthash = ? AND filename <> ?',
                array(context_module::instance($cm->id)->id, $data->contenthash, '.'),
                'id DESC',
                'id, itemid, pathnamehash',
                0,
                1
            );

            $file = current($filerecord);
            if (!$file) {
                return null;
            }

            $record->itemid = $file->itemid;
            $record->identifier = $file->pathnamehash;
        } else {
            // Get the text from the module that was backed up. It must be the same kind of module.
            $oldcm = !empty($data->oldcm) ? get_coursemodule_from_id('', $data->oldcm) : false;
            if (!$oldcm || $oldcm->modname !== $cm->modname) {
                return null;
            }

            $moduleclass = 'plagiarism_turnitinsim_'.$cm->modname;
            if (!class_exists($moduleclass)) {
                return null;
            }
            $moduleobject = new $moduleclass;

            $onlinetext = $moduleobject->get_onlinetext($data->itemid ?? 0, $oldcm->instance);

            // If there's no text, skip it.
            if (empty($onlinetext)) {
                return null;
            }

            // Get new item id, from the same user's text in the restored module.
            $params = new stdClass();
            $params->moduleid = $cm->instance;
            $params->userid = $data->userid;
            $params->onlinetext = $onlinetext;
            $itemid = $moduleobject->get_itemid($params);
            if (empty($itemid)) {
                return null;
            }

            $record->itemid = $itemid;
            $record->identifier = sha1($onlinetext);
        }

        return $record;
    }
}