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
 * Regression tests for administrator-only operations.
 *
 * @package   local_backupftp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_backupftp;

/**
 * Administrator-only access regression tests.
 *
 * @covers \local_backupftp\access
 * @covers \local_backupftp\token
 * @covers ::local_backupftp_upgrade_admin_access
 */
final class access_test extends \advanced_testcase {
    /**
     * Even explicit capability grants cannot authorize non-administrators.
     */
    public function test_non_admin_cannot_manage(): void {
        global $DB;
        $this->resetAfterTest();
        $context = \context_system::instance();
        foreach (['coursecreator', 'manager'] as $archetype) {
            $user = $this->getDataGenerator()->create_user();
            $roleid = $DB->get_field('role', 'id', ['shortname' => $archetype], MUST_EXIST);
            role_assign($roleid, $user->id, $context->id);
            assign_capability('local/backupftp:manage', CAP_ALLOW, $roleid, $context->id, true);
            $this->setUser($user);
            $this->assertTrue(has_capability('local/backupftp:manage', $context));

            foreach ([
                static function() {
                    access::require_siteadmin();
                },
                static function() {
                    token::create('Denied');
                },
                static function() {
                    token::revoke(0);
                },
            ] as $operation) {
                try {
                    $operation();
                    $this->fail('Non-administrator was allowed to manage backups.');
                } catch (\moodle_exception $e) {
                    $this->assertSame('accessdenied', $e->errorcode);
                }
            }
        }
        $this->assertSame(0, $DB->count_records('local_backupftp_token'));
    }

    /**
     * Site administrators retain token management.
     */
    public function test_admin_can_manage(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        access::require_siteadmin();
        $created = token::create('Administrator');
        $this->assertTrue(token::revoke($created['record']->id));
    }

    /**
     * Upgrading removes old grants and invalidates previously issued tokens.
     */
    public function test_upgrade_revokes_legacy_access(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/local/backupftp/db/upgrade.php');
        $context = \context_system::instance();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'coursecreator'], MUST_EXIST);
        assign_capability('local/backupftp:manage', CAP_ALLOW, $roleid, $context->id, true);
        $old = token::create('Legacy');

        local_backupftp_upgrade_admin_access();

        $this->assertFalse($DB->record_exists('role_capabilities', [
            'capability' => 'local/backupftp:manage', 'permission' => CAP_ALLOW,
        ]));
        $this->assertEquals(1, $DB->get_field('local_backupftp_token', 'revoked', ['id' => $old['record']->id]));
        $new = token::create('New');
        $this->assertEquals(0, $DB->get_field('local_backupftp_token', 'revoked', ['id' => $new['record']->id]));
    }
}
