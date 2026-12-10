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

namespace local_moderncommerce;

use basic_testcase;
use database_manager;
use local_moderncommerce\services\learner_certificate_service;
use moodle_database;
use PHPUnit\Framework\Attributes\CoversClass;
use xmldb_table;

/**
 * Tests the source and filters for learner certificate totals.
 *
 * @package    local_moderncommerce
 * @copyright  2026 Adebare Showemimo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(learner_certificate_service::class)]
final class learner_certificate_service_test extends basic_testcase {
    /**
     * Course Certificate takes precedence and excludes archived issues for this learner.
     */
    public function test_count_uses_nonarchived_course_certificate_issues(): void {
        global $DB;

        $manager = $this->createMock(database_manager::class);
        $manager->method('table_exists')->willReturnCallback(static function (xmldb_table $table): bool {
            $tables = ['tool_certificate_issues', 'tool_certificate_templates', 'customcert_issues'];
            return in_array($table->getName(), $tables, true);
        });

        $database = $this->createMock(moodle_database::class);
        $database->method('get_manager')->willReturn($manager);
        $database->expects($this->once())->method('record_exists')
            ->with('modules', ['name' => 'coursecertificate'])
            ->willReturn(true);
        $database->expects($this->once())->method('count_records')
            ->with('tool_certificate_issues', ['userid' => 42, 'archived' => 0])
            ->willReturn(2);

        $originaldb = $DB;
        $DB = $database;
        try {
            $this->assertSame(2, learner_certificate_service::count_for_user(42));
        } finally {
            $DB = $originaldb;
        }
    }
}
