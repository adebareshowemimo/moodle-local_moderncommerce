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

namespace local_moderncommerce\email;

/**
 * Course welcome overrides for the product editor and delivery queue.
 *
 * @package local_moderncommerce
 * @copyright 2026 Adebare Showemimo
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_welcome {
    /** Only the store's active transactional templates can be used for a welcome. */
    private const FILTER = ['component' => 'local_moderncommerce', 'status' => 'active', 'template_type' => 'transactional'];

    /**
     * Allow the built-in course welcomes and custom templates, excluding unrelated system emails.
     */
    private static function eligible(string $key): bool {
        static $systemkeys = null;
        $systemkeys ??= array_fill_keys(array_column(notification_catalog::types(), 'templatekey'), true);
        return in_array($key, ['moderncommerce_enrollment_confirmation', 'moderncommerce_access_welcome'], true)
            || !isset($systemkeys[$key]);
    }

    /**
     * Resolve again at delivery in case the selected template was disabled.
     */
    public static function get_template(int $id): ?\stdClass {
        global $DB;
        $template = $DB->get_record('local_moderncommerce_emailtpl', ['id' => $id] + self::FILTER);
        return $template && self::eligible($template->template_key) ? $template : null;
    }

    /**
     * Return editor choices without exposing email bodies to the pricing page.
     */
    public static function options(): array {
        global $DB;
        $options = [
            ['value' => '0', 'label' => get_string('welcomeinherit', 'local_moderncommerce')],
            ['value' => '-1', 'label' => get_string('welcomeinapponly', 'local_moderncommerce')],
        ];
        $templates = $DB->get_records('local_moderncommerce_emailtpl', self::FILTER, 'name ASC', 'id, name, template_key');
        foreach ($templates as $template) {
            if (self::eligible($template->template_key)) {
                $options[] = ['value' => (string)$template->id, 'label' => $template->name];
            }
        }
        return $options;
    }
}
