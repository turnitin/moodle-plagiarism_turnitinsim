<?php

/**
 * Tests for forum page JavaScript loading.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2026 Turnitin
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/turnitinsim/lib.php');

/**
 * Tests the registered footer hook and shared JavaScript loader.
 */
class hook_callbacks_test extends advanced_testcase {
    /**
     * Dispatch the plugin's registered footer hook.
     */
    private function dispatch_footer_hook(): void {
        global $PAGE;

        $manager = \core\hook\manager::phpunit_get_instance([
            'plagiarism_turnitinsim' => __DIR__ . '/../db/hooks.php',
        ]);
        $manager->dispatch(new \core\hook\output\before_footer_html_generation($PAGE->get_renderer('core')));
    }

    /**
     * Ensure enabled forums load exactly one copy of each initializer, even after synchronous get_links.
     */
    public function test_enabled_forum_loads_handlers_once(): void {
        global $CFG, $DB, $PAGE, $COURSE;

        $this->resetAfterTest();
        $oldpage = $PAGE;
        $oldcourse = $COURSE;
        try {
            $course = $this->getDataGenerator()->create_course();
            $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);
            $cm = get_coursemodule_from_instance('forum', $forum->id);
            $DB->insert_record('plagiarism_turnitinsim_mod', ['cm' => $cm->id, 'turnitinenabled' => 1]);
            set_config('enableplagiarism', 1);
            plagiarism_plugin_turnitinsim::enable_plugin(1);
            set_config('turnitinmodenabledforum', 1, 'plagiarism_turnitinsim');
            set_config('turnitinapiurl', 'https://moodle-phpunit.turnitin.com', 'plagiarism_turnitinsim');
            set_config('turnitinapikey', 'test-key', 'plagiarism_turnitinsim');

            $PAGE = new moodle_page();
            $PAGE->set_cm($cm, $course);
            $this->dispatch_footer_hook();
            $this->dispatch_footer_hook();
            (new plagiarism_plugin_turnitinsim())->get_links(['cmid' => $cm->id, 'file' => []]);
            $output = $PAGE->requires->get_end_code();

            foreach (['cv_launch', 'resend_submission', 'eula_response'] as $module) {
                $this->assertSame(1, substr_count($output, "require(['plagiarism_turnitinsim/{$module}']"));
            }
        } finally {
            $PAGE = $oldpage;
            $COURSE = $oldcourse;
        }
    }

    /**
     * Only configured and enabled forum pages should load handlers from the hook.
     */
    public function test_hook_skips_unneeded_pages(): void {
        global $CFG, $DB, $PAGE, $COURSE;

        $this->resetAfterTest();
        $oldpage = $PAGE;
        $oldcourse = $COURSE;
        try {
            $course = $this->getDataGenerator()->create_course();
            $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);
            $assignment = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
            $forumcm = get_coursemodule_from_instance('forum', $forum->id);
            $assigncm = get_coursemodule_from_instance('assign', $assignment->id);
            $settingsid = $DB->insert_record('plagiarism_turnitinsim_mod', [
                'cm' => $forumcm->id,
                'turnitinenabled' => 1,
            ]);

            $cases = [
                'no course module',
                'other activity',
                'plagiarism disabled',
                'plugin disabled',
                'forum type disabled',
                'forum disabled',
                'forum settings missing',
                'API URL missing',
                'API key missing',
            ];
            foreach ($cases as $case) {
                set_config('enableplagiarism', $case === 'plagiarism disabled' ? 0 : 1);
                plagiarism_plugin_turnitinsim::enable_plugin($case === 'plugin disabled' ? 0 : 1);
                set_config('turnitinmodenabledforum', $case === 'forum type disabled' ? 0 : 1, 'plagiarism_turnitinsim');
                set_config('turnitinapiurl', $case === 'API URL missing' ? '' : 'https://moodle-phpunit.turnitin.com', 'plagiarism_turnitinsim');
                set_config('turnitinapikey', $case === 'API key missing' ? '' : 'test-key', 'plagiarism_turnitinsim');
                $DB->set_field('plagiarism_turnitinsim_mod', 'turnitinenabled', $case === 'forum disabled' ? 0 : 1,
                    ['id' => $settingsid]);
                if ($case === 'forum settings missing') {
                    $DB->delete_records('plagiarism_turnitinsim_mod', ['id' => $settingsid]);
                }

                $PAGE = new moodle_page();
                if ($case !== 'no course module') {
                    $PAGE->set_cm($case === 'other activity' ? $assigncm : $forumcm, $course);
                }
                $this->dispatch_footer_hook();
                $output = $PAGE->requires->get_end_code();
                foreach (['cv_launch', 'resend_submission', 'eula_response'] as $module) {
                    $this->assertStringNotContainsString("require(['plagiarism_turnitinsim/{$module}']", $output, $case);
                }
                if ($case === 'forum settings missing') {
                    $settingsid = $DB->insert_record('plagiarism_turnitinsim_mod', [
                        'cm' => $forumcm->id,
                        'turnitinenabled' => 1,
                    ]);
                }
            }
        } finally {
            $PAGE = $oldpage;
            $COURSE = $oldcourse;
        }
    }
}
