<?php

namespace plagiarism_turnitinsim;

use core\hook\output\before_footer_html_generation;

/**
 * Page output hook callbacks.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2026 Turnitin
 */
class hook_callbacks {
    /**
     * Load handlers for posts inserted into enabled forum pages via AJAX.
     *
     * @param before_footer_html_generation $hook The footer hook.
     */
    public static function before_footer_html_generation(before_footer_html_generation $hook): void {
        global $CFG, $PAGE;

        if (during_initial_install() || empty($CFG->enableplagiarism)) {
            return;
        }
        $cm = $PAGE->cm;
        if (empty($cm) || $cm->modname !== 'forum') {
            return;
        }

        require_once($CFG->dirroot . '/plagiarism/turnitinsim/lib.php');
        $plugin = new \plagiarism_plugin_turnitinsim();
        if (!$plugin::plugin_enabled() || !$plugin->is_plugin_configured() || !$plugin->is_plugin_active($cm)) {
            return;
        }
        $plugin::load_page_js();
    }
}
