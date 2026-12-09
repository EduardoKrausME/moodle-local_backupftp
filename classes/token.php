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
 * Transfer token helper.
 *
 * @package   local_backupftp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_backupftp;

use moodle_exception;
use stdClass;

/**
 * Helper for short lived transfer tokens.
 */
class token {
    /**
     * Default token lifetime: 7 days.
     */
    public const DEFAULT_LIFETIME = 604800;

    /**
     * Create a new transfer token.
     *
     * The transfer token is returned once. Store its public identifier and derived HMAC key.
     *
     * @param string $name Friendly token name.
     * @return array{token:string,record:stdClass}
     * @throws \dml_exception
     */
    public static function create(string $name = ''): array {
        global $DB;

        access::require_siteadmin();

        self::cleanup_expired();

        $plain = signed_url::generate_token();
        $now = time();

        $record = (object)[
            'name' => self::clean_name($name),
            'tokenhash' => signed_url::fingerprint($plain),
            'signingkey' => bin2hex(signed_url::signing_key($plain)),
            'timecreated' => $now,
            'timeexpires' => $now + self::get_lifetime(),
            'lastused' => 0,
            'downloadcount' => 0,
            'revoked' => 0,
        ];

        $record->id = $DB->insert_record("local_backupftp_token", $record);

        return [
            'token' => $plain,
            'record' => $record,
        ];
    }

    /**
     * Revoke a token.
     *
     * @param int $id Token id.
     * @return bool
     * @throws \dml_exception
     */
    public static function revoke(int $id): bool {
        global $DB;

        access::require_siteadmin();

        if (!$DB->record_exists("local_backupftp_token", ['id' => $id])) {
            return false;
        }

        $DB->update_record("local_backupftp_token", (object)[
            'id' => $id,
            'revoked' => 1,
        ]);

        return true;
    }

    /**
     * Verify a signed URL and atomically consume its nonce.
     *
     * @param string $jwt Request signature.
     * @param string $requesturi Raw request URI.
     * @param bool $touch Update usage counters.
     * @return stdClass|null
     */
    public static function validate(string $jwt, string $requesturi, bool $touch = true): ?stdClass {
        global $DB;

        $kid = signed_url::get_key_id($jwt);
        if ($kid === null) {
            return null;
        }
        $record = $DB->get_record('local_backupftp_token', [
            'tokenhash' => $kid, 'revoked' => 0,
        ]);
        $now = time();
        if (!$record || (int)$record->timeexpires <= $now ||
                !preg_match('/^[a-f0-9]{64}$/D', (string)($record->signingkey ?? ''))) {
            return null;
        }
        $claims = signed_url::verify($jwt, $requesturi, hex2bin($record->signingkey), $now);
        if (!$claims || $claims['exp'] <= $now) {
            return null;
        }

        // The unique index prevents concurrent requests from consuming the same JWT.
        $DB->delete_records_select('local_backupftp_jwt_nonce', 'timeexpires <= ?', [$now]);
        if ($DB->record_exists('local_backupftp_jwt_nonce', ['jti' => $claims['jti']])) {
            return null;
        }
        try {
            $DB->insert_record('local_backupftp_jwt_nonce', (object)[
                'jti' => $claims['jti'], 'timeexpires' => $claims['exp'],
            ]);
        } catch (\dml_write_exception $e) {
            return null;
        }

        // Do not authorise a request which expired while waiting for the database.
        if ($claims['exp'] <= time() || (int)$record->timeexpires <= time() ||
                !$DB->record_exists('local_backupftp_token', ['id' => $record->id, 'revoked' => 0])) {
            return null;
        }

        if ($touch) {
            // Never overwrite revocation state with the earlier record snapshot.
            $DB->execute('UPDATE {local_backupftp_token}
                              SET lastused = ?, downloadcount = downloadcount + 1
                            WHERE id = ? AND revoked = 0', [$now, $record->id]);
        }

        return $record;
    }

    /**
     * Require a fresh signed GET request.
     *
     * @param bool $touch Update usage counters.
     * @return stdClass
     */
    public static function require_valid_token(bool $touch = true): stdClass {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            throw new moodle_exception('token_invalid_or_expired', 'local_backupftp');
        }
        $record = self::validate(self::get_request_token(), $_SERVER['REQUEST_URI'] ?? '', $touch);
        if (!$record) {
            throw new moodle_exception('token_invalid_or_expired', 'local_backupftp');
        }

        return $record;
    }

    /**
     * Get the signed request JWT, never the original transfer token.
     *
     * @return string
     */
    public static function get_request_token(): string {
        $jwt = filter_input(INPUT_GET, 'jwt', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR);
        return is_string($jwt) ? clean_param($jwt, PARAM_RAW) : '';
    }

    /**
     * Return configured lifetime in seconds.
     *
     * @return int
     * @throws \dml_exception
     */
    public static function get_lifetime(): int {
        $lifetime = (int)get_config('local_backupftp', 'tokenduration');
        if ($lifetime < 3600) {
            $lifetime = self::DEFAULT_LIFETIME;
        }

        return $lifetime;
    }

    /**
     * Remove expired/revoked tokens older than 7 days.
     *
     * @return void
     * @throws \dml_exception
     */
    public static function cleanup_expired(): void {
        global $DB;

        $DB->delete_records_select('local_backupftp_jwt_nonce', 'timeexpires <= ?', [time()]);
        $cutoff = time() - WEEKSECS;
        $DB->delete_records_select("local_backupftp_token",
            '(timeexpires < :cutoffexpired) OR (revoked = 1 AND timecreated < :cutoffrevoked)',
            [
                'cutoffexpired' => $cutoff,
                'cutoffrevoked' => $cutoff,
            ]
        );
    }



    /**
     * Try to detect the public IP address of this server.
     *
     * This value is only a helper for migrations where DNS has already been
     * pointed to the new Moodle. It first tries small public IP services and
     * falls back to the web server address when external calls are unavailable.
     *
     * @return string
     */
    public static function get_public_ip(): string {
        global $CFG;

        $services = [
            'https://api.ipify.org',
            'https://checkip.amazonaws.com',
            'https://ifconfig.me/ip',
        ];

        if (function_exists('curl_init')) {
            foreach ($services as $service) {
                $ch = curl_init($service);
                if (!$ch) {
                    continue;
                }

                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
                curl_setopt($ch, CURLOPT_TIMEOUT, 4);
                curl_setopt($ch, CURLOPT_USERAGENT, 'local_backupftp_ip_detector/1.0');
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

                $body = curl_exec($ch);
                $httpcode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($httpcode >= 200 && $httpcode < 300 && is_string($body)) {
                    $ip = trim($body);
                    if (filter_var($ip, FILTER_VALIDATE_IP)) {
                        return $ip;
                    }
                }
            }
        }

        $candidates = [];
        if (!empty($_SERVER['SERVER_ADDR'])) {
            $candidates[] = $_SERVER['SERVER_ADDR'];
        }
        if (!empty($CFG->wwwroot)) {
            $host = parse_url($CFG->wwwroot, PHP_URL_HOST);
            if (!empty($host)) {
                $resolved = gethostbyname($host);
                if ($resolved && $resolved !== $host) {
                    $candidates[] = $resolved;
                }
            }
        }

        foreach ($candidates as $candidate) {
            $candidate = trim((string)$candidate);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Clean token name.
     *
     * @param string $name Name.
     * @return string
     */
    private static function clean_name(string $name): string {
        $name = trim(str_replace(["\r", "\n", "\t", chr(0)], ' ', $name));
        if ($name === '') {
            $name = get_string('transfer_token_default_name', 'local_backupftp');
        }

        if (\strlen($name) > 255) {
            $name = \substr($name, 0, 255);
        }

        return $name;
    }
}
