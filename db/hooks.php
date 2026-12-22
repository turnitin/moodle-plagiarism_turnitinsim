<?php

/**
 * Hook callbacks for the Turnitin Integrity plugin.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2026 Turnitin
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        'hook' => \core\hook\output\before_footer_html_generation::class,
        'callback' => \plagiarism_turnitinsim\hook_callbacks::class . '::before_footer_html_generation',
    ],
];
