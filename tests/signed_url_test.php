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
 * Tests for signed transfer URLs.
 *
 * @package local_backupftp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_backupftp;

/**
 * @covers \local_backupftp\signed_url
 * @covers \local_backupftp\token
 */
final class signed_url_test extends \advanced_testcase {

    /**
     * Require Sodium for signing tests.
     */
    protected function setUp(): void {
        parent::setUp();
        if (!function_exists('sodium_crypto_sign_seed_keypair')) {
            $this->markTestSkipped('PHP Sodium is not installed.');
        }
    }

    /**
     * Extract a JWT and raw request target from an HTTPS signed URL.
     *
     * @param string $url Signed URL.
     * @return array
     */
    private function request_parts(string $url): array {
        $parts = parse_url($url);
        parse_str($parts['query'], $query);
        return [$query['jwt'], $parts['path'] . '?' . $parts['query']];
    }

    /**
     * Signatures bind the exact request and do not contain the private token.
     */
    public function test_request_binding(): void {
        $token = signed_url::generate_token();
        $url = signed_url::sign('https://example.test/moodle/local/backupftp/api.php?action=users&limit=50', $token);
        [$jwt, $target] = $this->request_parts($url);
        $this->assertStringNotContainsString($token, $url);
        $claims = signed_url::verify($jwt, $target);
        $this->assertSame(signed_url::fingerprint($token), $claims['fingerprint']);
        $this->assertNull(signed_url::verify($jwt, str_replace('limit=50', 'limit=51', $target)));
        $this->assertNull(signed_url::verify($jwt, str_replace('/api.php', '/download.php', $target)));
        $this->assertNull(signed_url::verify($jwt, $target, $claims['exp']));
        $this->assertNull(signed_url::verify($jwt, $target, $claims['exp'] - 100));
        $tampered = ($jwt[0] === 'a' ? 'b' : 'a') . substr($jwt, 1);
        $this->assertNull(signed_url::verify($tampered, str_replace($jwt, $tampered, $target)));
    }

    /**
     * An issued key can authenticate only one request per nonce.
     */
    public function test_nonce_and_revocation(): void {
        $this->resetAfterTest();
        $created = token::create('Migration');
        $url = 'https://example.test/local/backupftp/download.php?f=course.mbz';
        [$jwt, $target] = $this->request_parts(signed_url::sign($url, $created['token']));
        $this->assertSame((int)$created['record']->id, (int)token::validate($jwt, $target)->id);
        $this->assertNull(token::validate($jwt, $target));
        [$nextjwt, $nexttarget] = $this->request_parts(signed_url::sign($url, $created['token']));
        $this->assertNotNull(token::validate($nextjwt, $nexttarget));
        [$foreignjwt, $foreigntarget] = $this->request_parts(signed_url::sign($url, signed_url::generate_token()));
        $this->assertNull(token::validate($foreignjwt, $foreigntarget));
        token::revoke($created['record']->id);
        [$lastjwt, $lasttarget] = $this->request_parts(signed_url::sign($url, $created['token']));
        $this->assertNull(token::validate($lastjwt, $lasttarget));
    }

    /**
     * Reject unsigned legacy tokens and non-HTTPS origins.
     */
    public function test_legacy_token_rejected(): void {
        $this->expectException(\moodle_exception::class);
        transfer_client::clean_token('lbf_' . str_repeat('a', 64));
    }

    /**
     * Reject HTTP before a transfer is made.
     */
    public function test_http_rejected(): void {
        $this->expectException(\moodle_exception::class);
        transfer_client::clean_wwwroot('http://example.test');
    }

    /**
     * Direct signing also requires HTTPS.
     */
    public function test_http_signing_rejected(): void {
        $this->expectException(\moodle_exception::class);
        signed_url::sign('http://example.test/api.php', signed_url::generate_token());
    }
}
