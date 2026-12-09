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
 * Per-request signed URLs for Moodle transfers.
 *
 * @package local_backupftp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_backupftp;

/**
 * HS256 JWTs backed by a high-entropy shared transfer token.
 */
class signed_url {
    /** @var int Maximum JWT lifetime in seconds. */
    public const LIFETIME = 60;

    /** @var string Prefix for signing tokens. */
    public const PREFIX = 'lbf_jwt_';

    /**
     * Generate a new signing token.
     *
     * @return string
     */
    public static function generate_token(): string {
        return self::PREFIX . bin2hex(random_bytes(32));
    }

    /**
     * Validate the signing token format.
     *
     * @param string $token Signing token.
     * @return bool
     */
    public static function is_signing_token(string $token): bool {
        return preg_match('/^lbf_jwt_[a-f0-9]{64}$/D', $token) === 1;
    }

    /**
     * Derive a public key identifier distinct from the signing key.
     *
     * @param string $token Transfer token.
     * @return string
     */
    public static function fingerprint(string $token): string {
        return self::key_id(self::signing_key($token));
    }

    /**
     * Derive a 256-bit HMAC key from the original transfer token.
     *
     * @param string $token Transfer token.
     * @return string Raw signing key.
     */
    public static function signing_key(string $token): string {
        if (!self::is_signing_token($token)) {
            throw new \moodle_exception('transfer_new_token_required', 'local_backupftp');
        }
        return hash_hmac('sha256', 'local_backupftp:hs256:signing:v1', hex2bin(substr($token, strlen(self::PREFIX))), true);
    }

    /**
     * Identify a signing key without exposing it.
     *
     * @param string $key Raw HMAC key.
     * @return string
     */
    private static function key_id(string $key): string {
        return hash('sha256', 'local_backupftp:hs256:kid:v1:' . $key);
    }

    /**
     * Sign one HTTP or HTTPS GET request. Never send the shared token itself.
     *
     * @param string $url Unsigned URL.
     * @param string $token Signing token.
     * @param int|null $now Optional clock for testing.
     * @return string
     */
    public static function sign(string $url, string $token, ?int $now = null): string {
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host']) ||
                isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new \moodle_exception('transfer_restore_wwwroot_invalid', 'local_backupftp');
        }
        $target = $parts['path'] ?? '/';
        if (isset($parts['query'])) {
            $target .= '?' . $parts['query'];
        }
        if (preg_match('/(?:[?&])jwt(?:=|&|$)/', $target)) {
            throw new \moodle_exception('token_invalid_or_expired', 'local_backupftp');
        }
        $now = $now ?? time();
        $key = self::signing_key($token);
        $header = self::encode(json_encode([
            'alg' => 'HS256', 'typ' => 'JWT', 'kid' => self::key_id($key),
        ]));
        $payload = self::encode(json_encode([
            'htm' => 'GET', 'htu' => $target, 'iat' => $now, 'exp' => $now + self::LIFETIME,
            'jti' => bin2hex(random_bytes(16)),
        ], JSON_UNESCAPED_SLASHES));
        $message = $header . '.' . $payload;
        $jwt = $message . '.' . self::encode(hash_hmac('sha256', $message, $key, true));
        return $url . (isset($parts['query']) ? '&' : '?') . 'jwt=' . $jwt;
    }

    /**
     * Verify a signed request target with the registered shared key.
     *
     * @param string $jwt JWT from the request.
     * @param string $requesturi Raw request URI, including the JWT.
     * @param string $key Raw 256-bit HMAC key.
     * @param int|null $now Optional clock for testing.
     * @return array|null
     */
    public static function verify(string $jwt, string $requesturi, string $key, ?int $now = null): ?array {
        if (strlen($key) !== 32 || strlen($jwt) > 16384 ||
                !preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $jwt)) {
            return null;
        }
        $suffix = 'jwt=' . $jwt;
        $suffixlength = strlen($suffix) + 1;
        if (strlen($requesturi) <= $suffixlength ||
                !in_array(substr($requesturi, -$suffixlength, 1), ['?', '&'], true) ||
                substr($requesturi, -strlen($suffix)) !== $suffix) {
            return null;
        }
        $target = substr($requesturi, 0, -$suffixlength);
        if ($target[0] !== '/' || preg_match('/(?:[?&])jwt(?:=|&|$)/', $target)) {
            return null;
        }
        [$head, $body, $sig] = explode('.', $jwt);
        $header = json_decode(self::decode($head), true);
        $payload = json_decode(self::decode($body), true);
        $signature = self::decode($sig);
        if (!is_array($header) || !is_array($payload) || ($header['alg'] ?? '') !== 'HS256' ||
                ($header['typ'] ?? '') !== 'JWT' || !is_string($header['kid'] ?? null) ||
                strlen($signature) !== 32) {
            return null;
        }
        $kid = self::key_id($key);
        if (!hash_equals($kid, $header['kid']) ||
                !hash_equals(hash_hmac('sha256', $head . '.' . $body, $key, true), $signature)) {
            return null;
        }
        $now = $now ?? time();
        if (($payload['htm'] ?? '') !== 'GET' || ($payload['htu'] ?? '') !== $target ||
                !is_int($payload['iat'] ?? null) || !is_int($payload['exp'] ?? null) ||
                $payload['iat'] > $now + 10 || $payload['exp'] <= $now ||
                $payload['exp'] - $payload['iat'] !== self::LIFETIME ||
                !is_string($payload['jti'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $payload['jti'])) {
            return null;
        }
        return ['fingerprint' => $kid, 'jti' => $payload['jti'],
            'exp' => $payload['exp']];
    }

    /**
     * Extract an untrusted key identifier for database lookup only.
     *
     * @param string $jwt Request JWT.
     * @return string|null
     */
    public static function get_key_id(string $jwt): ?string {
        if (strlen($jwt) > 16384 || !preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $jwt)) {
            return null;
        }
        $header = json_decode(self::decode(explode('.', $jwt)[0]), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256' || ($header['typ'] ?? '') !== 'JWT' ||
                !is_string($header['kid'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $header['kid'])) {
            return null;
        }
        return $header['kid'];
    }

    /**
     * Base64url encode.
     *
     * @param string $data Bytes.
     * @return string
     */
    private static function encode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Base64url decode, rejecting noncanonical encodings.
     *
     * @param string $data Encoded bytes.
     * @return string
     */
    private static function decode(string $data): string {
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded !== false && self::encode($decoded) === $data ? $decoded : '';
    }
}
