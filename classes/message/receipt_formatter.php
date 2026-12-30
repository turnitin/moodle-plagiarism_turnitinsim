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
 * Escapes digital receipt fields for plagiarism_turnitinsim component.
 *
 * @package   plagiarism_turnitinsim
 * @copyright 2026 Turnitin
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_turnitinsim\message;

/**
 * Escapes the values placed into the HTML digital receipt lang strings.
 *
 * Every value is untrusted (activity and course names, file names, user names and
 * submission ids can all be set by users or restored from a backup), so each one
 * must be made safe before it is interpolated into HTML.
 */
class receipt_formatter {

    /**
     * Build the lang string placeholder object with every requested field escaped.
     *
     * Moodle names (module_name, course_fullname) go through format_string() so filters
     * such as multilang still apply. All other fields are HTML-escaped with s().
     *
     * @param array $input Raw receipt values. May contain 'cmid' and 'courseid' for formatting context.
     * @param string[] $fields The fields to copy into the result.
     * @return \stdClass
     */
    public static function escape_fields(array $input, array $fields): \stdClass {
        $message = new \stdClass();
        foreach ($fields as $field) {
            $value = isset($input[$field]) ? (string) $input[$field] : '';
            switch ($field) {
                case 'module_name':
                    $context = self::get_module_context($input);
                    $message->$field = format_string($value, true, ['context' => $context]);
                    break;
                case 'course_fullname':
                    $context = self::get_course_context($input);
                    $message->$field = format_string($value, true, ['context' => $context]);
                    break;
                default:
                    $message->$field = s($value);
            }
        }

        return $message;
    }

    /**
     * Get the context to format the module name in, falling back to the course then system context.
     *
     * @param array $input Raw receipt values.
     * @return \context
     */
    private static function get_module_context(array $input): \context {
        if (!empty($input['cmid'])) {
            $context = \context_module::instance($input['cmid'], IGNORE_MISSING);
            if ($context) {
                return $context;
            }
        }

        return self::get_course_context($input);
    }

    /**
     * Get the context to format the course name in, falling back to the system context.
     *
     * @param array $input Raw receipt values.
     * @return \context
     */
    private static function get_course_context(array $input): \context {
        if (!empty($input['courseid'])) {
            $context = \context_course::instance($input['courseid'], IGNORE_MISSING);
            if ($context) {
                return $context;
            }
        }

        return \context_system::instance();
    }
}
