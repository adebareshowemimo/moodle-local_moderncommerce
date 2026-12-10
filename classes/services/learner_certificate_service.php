<?php
// This file is part of Moodle and is licensed under the GNU GPL v3 or later.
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_moderncommerce\services;

use xmldb_table;

/**
 * Certificate availability and counts for the learner workspace.
 *
 * @package    local_moderncommerce
 * @copyright  2025 Adebare Showemimo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class learner_certificate_service {
    /**
     * Check whether the Course Certificate records can be queried.
     *
     * @return bool
     */
    public static function course_certificate_available(): bool {
        global $DB;

        try {
            $manager = $DB->get_manager();
            return $DB->record_exists('modules', ['name' => 'coursecertificate'])
                && $manager->table_exists(new xmldb_table('tool_certificate_issues'))
                && $manager->table_exists(new xmldb_table('tool_certificate_templates'));
        } catch (\dml_exception $exception) {
            return false;
        }
    }

    /**
     * Count issued certificates for the learner's overview and sidebar.
     *
     * @param int $userid Learner's user ID.
     * @return int
     */
    public static function count_for_user(int $userid): int {
        global $DB;

        try {
            if (self::course_certificate_available()) {
                return $DB->count_records('tool_certificate_issues', ['userid' => $userid, 'archived' => 0]);
            }

            if ($DB->get_manager()->table_exists(new xmldb_table('customcert_issues'))) {
                return $DB->count_records('customcert_issues', ['userid' => $userid]);
            }
        } catch (\dml_exception $exception) {
            return 0;
        }

        return 0;
    }
}
