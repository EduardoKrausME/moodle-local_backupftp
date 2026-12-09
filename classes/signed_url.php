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
 * EdDSA JWTs backed by a transfer token containing a private Ed25519 seed.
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
        self::require_sodium();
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
     * Derive the public key fingerprint stored on the issuing site.
     *
     * @param string $token Signing token.
     * @return string
     */
    public static function fingerprint(string $token): string {
        $pair = self::keypair($token);
        try {
            return self::public_fingerprint(sodium_crypto_sign_publickey($pair));
        } finally {
            sodium_memzero($pair);
        }
    }

    /**
     * Sign one HTTPS GET request. Never send the private token itself.
     *
     * @param string $url Unsigned URL.
     * @param string $token Signing token.
     * @param int|null $now Optional clock for testing.
     * @return string
     */
    public static function sign(string $url, string $token, ?int $now = null): string {
        $parts = parse_url($url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
                isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new \moodle_exception('transfer_https_required', 'local_backupftp');
        }
        $target = $parts['path'] ?? '/';
        if (isset($parts['query'])) {
            $target .= '?' . $parts['query'];
        }
        if (preg_match('/(?:[?&])jwt(?:=|&|$)/', $target)) {
            throw new \moodle_exception('token_invalid_or_expired', 'local_backupftp');
        }
        $now = $now ?? time();
        $pair = self::keypair($token);
        try {
            $public = sodium_crypto_sign_publickey($pair);
            $secret = sodium_crypto_sign_secretkey($pair);
            try {
                $header = self::encode(json_encode([
                    'alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => self::encode($public),
                ]));
                $payload = self::encode(json_encode([
                    'htm' => 'GET', 'htu' => $target, 'iat' => $now, 'exp' => $now + self::LIFETIME,
                    'jti' => bin2hex(random_bytes(16)),
                ], JSON_UNESCAPED_SLASHES));
                $message = $header . '.' . $payload;
                $jwt = $message . '.' . self::encode(sodium_crypto_sign_detached($message, $secret));
            } finally {
                sodium_memzero($secret);
            }
        } finally {
            sodium_memzero($pair);
        }
        return $url . (isset($parts['query']) ? '&' : '?') . 'jwt=' . $jwt;
    }

    /**
     * Verify a signed request target and return the public fingerprint and nonce.
     *
     * @param string $jwt JWT from the request.
     * @param string $requesturi Raw request URI, including the JWT.
     * @param int|null $now Optional clock for testing.
     * @return array|null
     */
    public static function verify(string $jwt, string $requesturi, ?int $now = null): ?array {
        if (!function_exists('sodium_crypto_sign_verify_detached') || strlen($jwt) > 16384 ||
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
        if (!is_array($header) || !is_array($payload) || ($header['alg'] ?? '') !== 'EdDSA' ||
                ($header['typ'] ?? '') !== 'JWT' || !is_string($header['kid'] ?? null) ||
                strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        $public = self::decode($header['kid']);
        if (strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ||
                !sodium_crypto_sign_verify_detached($signature, $head . '.' . $body, $public)) {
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
        return ['fingerprint' => self::public_fingerprint($public), 'jti' => $payload['jti'],
            'exp' => $payload['exp']];
    }

    /**
     * Require the Sodium signing extension.
     */
    private static function require_sodium(): void {
        if (!function_exists('sodium_crypto_sign_seed_keypair')) {
            throw new \moodle_exception('transfer_sodium_required', 'local_backupftp');
        }
    }

    /**
     * Derive a signing keypair from the private token.
     *
     * @param string $token Signing token.
     * @return string
     */
    private static function keypair(string $token): string {
        self::require_sodium();
        if (!self::is_signing_token($token)) {
            throw new \moodle_exception('transfer_new_token_required', 'local_backupftp');
        }
        $seed = hex2bin(substr($token, strlen(self::PREFIX)));
        try {
            return sodium_crypto_sign_seed_keypair($seed);
        } finally {
            sodium_memzero($seed);
        }
    }

    /**
     * Domain-separated fingerprint of a public verification key.
     *
     * @param string $public Public key.
     * @return string
     */
    private static function public_fingerprint(string $public): string {
        return hash('sha256', 'local_backupftp:jwt:v1:' . $public);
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
