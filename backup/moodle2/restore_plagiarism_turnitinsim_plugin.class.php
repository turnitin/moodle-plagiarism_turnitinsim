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
     * For each supported module, the restore mapping of the item stored as the submission itemid,
     * and the component/filearea pairs holding the files that can be submitted for that item.
     */
    const SUBMISSION_FILE_ITEMS = array(
        'assign' => array(
            'mapping' => 'submission',
            'areas' => array(array('assignsubmission_file', 'submission_files')),
        ),
        'forum' => array(
            'mapping' => 'forum_post',
            'areas' => array(array('mod_forum', 'attachment'), array('mod_forum', 'post')),
        ),
        'workshop' => array(
            'mapping' => 'workshop_submission',
            'areas' => array(array('mod_workshop', 'submission_attachment'), array('mod_workshop', 'submission_content')),
        ),
        'quiz' => array(
            'mapping' => 'quiz_attempt',
            'areas' => array(array('question', 'response_attachments')),
        ),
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
     * This will only be done if the module is from the same site from where it was backed up,
     * if the Turnitin submission belongs to the same user in the backed-up module on this site,
     * and if the Turnitin submission does not currently exist in the restored module.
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

            // The backup file can be edited, so only trust a Turnitin id that this site already holds for the
            // same user in the backed-up module. Otherwise the restored row could open another user's report.
            if (!empty($data->turnitinid) && !$DB->record_exists('plagiarism_turnitinsim_sub', array(
                    'turnitinid' => $data->turnitinid,
                    'cm' => $this->task->get_old_moduleid(),
                    'userid' => $data->userid ?? 0,
                ))) {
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
     * This will only be done if the module is from the same site from where it was backed up,
     * if the user is part of this restore and has no Turnitin user yet,
     * and if the Turnitin user id is not already in use.
     *
     * @param object $data The data we are restoring.
     * @throws dml_exception
     */
    public function process_turnitinsim_usrs($data) {
        global $DB;

        if (!$this->task->is_samesite()) {
            return;
        }

        $data = (object)$data;
        if (empty($data->turnitinid)) {
            return;
        }

        $userid = $this->get_mappingid('user', $data->userid ?? 0);
        if (empty($userid)) {
            return;
        }

        if ($DB->record_exists('plagiarism_turnitinsim_users', array('userid' => $userid)) ||
                $DB->record_exists('plagiarism_turnitinsim_users', array('turnitinid' => $data->turnitinid))) {
            return;
        }

        $DB->insert_record('plagiarism_turnitinsim_users', array('userid' => $userid, 'turnitinid' => $data->turnitinid));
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
            // Get the restored item through the restore mappings, then the restored copy of the file within it.
            if (empty($data->contenthash) || empty($data->itemid) || !isset(self::SUBMISSION_FILE_ITEMS[$cm->modname])) {
                return null;
            }

            $itemid = $this->get_mappingid(self::SUBMISSION_FILE_ITEMS[$cm->modname]['mapping'], $data->itemid);
            if (empty($itemid)) {
                return null;
            }

            $file = $this->find_restored_file($data, $cm, $itemid);
            if (!$file) {
                return null;
            }

            $record->itemid = $itemid;
            $record->identifier = $file->pathnamehash;
            if ($cm->modname === 'quiz') {
                $record->quizanswer = $this->get_quiz_step_answer($file->itemid);
                if (empty($record->quizanswer)) {
                    return null;
                }
            }
        } else {
            // Get the text from the module that was backed up. It must be the same kind of module.
            $oldcm = !empty($data->oldcm) ? get_coursemodule_from_id('', $data->oldcm) : false;
            if (!$oldcm || $oldcm->modname !== $cm->modname) {
                return null;
            }

            if ($cm->modname === 'quiz') {
                return $this->build_restored_quiz_answer($data, $oldcm, $cm, $record);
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

    /**
     * Find the restored copy of a backed-up submission file.
     *
     * Only files with the same content in the module's submission areas of the restored item are considered.
     * If there are several, the one with the same path and name as the original file is preferred.
     *
     * @param object $data The backup row.
     * @param stdClass $cm The restored course module.
     * @param int $itemid The restored item, as stored in the submission itemid.
     * @return stdClass|null The file record, or null if no restored copy is found.
     * @throws dml_exception
     */
    protected function find_restored_file($data, $cm, $itemid) {
        global $DB;

        $params = array(
            'contextid' => context_module::instance($cm->id)->id,
            'contenthash' => $data->contenthash,
            'directory' => '.',
            'itemid' => $itemid,
        );

        $areas = array();
        foreach (self::SUBMISSION_FILE_ITEMS[$cm->modname]['areas'] as $i => list($component, $filearea)) {
            $areas[] = "(component = :component{$i} AND filearea = :filearea{$i})";
            $params['component'.$i] = $component;
            $params['filearea'.$i] = $filearea;
        }

        if ($cm->modname === 'quiz') {
            // Quiz files belong to the question attempt steps of the quiz attempt rather than to the attempt itself.
            $itemsql = 'itemid IN (SELECT qas.id
                                     FROM {question_attempt_steps} qas
                                     JOIN {question_attempts} qa ON qa.id = qas.questionattemptid
                                     JOIN {quiz_attempts} quiza ON quiza.uniqueid = qa.questionusageid
                                    WHERE quiza.id = :itemid)';
        } else {
            $itemsql = 'itemid = :itemid';
        }

        $files = $DB->get_records_select(
            'files',
            'contextid = :contextid AND contenthash = :contenthash AND filename <> :directory AND ' . $itemsql .
                ' AND (' . implode(' OR ', $areas) . ')',
            $params,
            'id ASC',
            'id, itemid, filepath, filename, pathnamehash'
        );
        if (empty($files)) {
            return null;
        }

        $oldfile = !empty($data->identifier) ?
            $DB->get_record('files', array('pathnamehash' => $data->identifier), 'filepath, filename') : false;
        if ($oldfile) {
            foreach ($files as $file) {
                if ($file->filepath === $oldfile->filepath && $file->filename === $oldfile->filename) {
                    return $file;
                }
            }
        }

        return reset($files);
    }

    /**
     * Complete the record for a restored quiz text answer.
     *
     * Quiz answers are stored against the quiz attempt, with the answer identified by "<usage id>-<slot>".
     * The answer slot is found by matching the backed-up identifier against the original attempt's answers,
     * either by that answer key or, for rows created before answer keys were used, by the answer text.
     *
     * @param object $data The backup row.
     * @param stdClass $oldcm The backed-up course module.
     * @param stdClass $cm The restored course module.
     * @param stdClass $record The record being built.
     * @return stdClass|null The record to insert, or null if the answer is not found in the restored attempt.
     * @throws dml_exception
     */
    protected function build_restored_quiz_answer($data, $oldcm, $cm, $record) {
        global $DB;

        if (empty($data->itemid) || empty($data->identifier)) {
            return null;
        }

        $attemptid = $this->get_mappingid('quiz_attempt', $data->itemid);
        $attempt = !empty($attemptid) ?
            $DB->get_record('quiz_attempts', array('id' => $attemptid, 'quiz' => $cm->instance), 'id, uniqueid') : false;
        if (!$attempt) {
            return null;
        }

        $oldusageid = $DB->get_field('quiz_attempts', 'uniqueid', array('id' => $data->itemid, 'quiz' => $oldcm->instance));
        $answers = $DB->get_records('question_attempts', array('questionusageid' => $attempt->uniqueid), 'slot ASC',
            'id, slot, responsesummary');

        $slot = null;
        foreach ($answers as $answer) {
            if ($oldusageid && $data->identifier === sha1($oldusageid.'-'.$answer->slot)) {
                $slot = $answer->slot;
                break;
            }
        }
        if ($slot === null) {
            foreach ($answers as $answer) {
                if (!empty($answer->responsesummary) && $data->identifier === sha1($answer->responsesummary)) {
                    $slot = $answer->slot;
                    break;
                }
            }
        }
        if ($slot === null) {
            return null;
        }

        $record->itemid = $attempt->id;
        $record->quizanswer = $attempt->uniqueid.'-'.$slot;
        $record->identifier = sha1($record->quizanswer);

        return $record;
    }

    /**
     * Get the quiz answer key, "<usage id>-<slot>", of the answer a question attempt step belongs to.
     *
     * @param int $stepid The question attempt step id.
     * @return string|null The answer key, or null if the step is not found.
     * @throws dml_exception
     */
    protected function get_quiz_step_answer($stepid) {
        global $DB;

        $answer = $DB->get_record_sql('SELECT qa.questionusageid, qa.slot
                                         FROM {question_attempt_steps} qas
                                         JOIN {question_attempts} qa ON qa.id = qas.questionattemptid
                                        WHERE qas.id = ?', array($stepid));

        return $answer ? $answer->questionusageid.'-'.$answer->slot : null;
    }
}