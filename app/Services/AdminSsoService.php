<?php

declare(strict_types=1);

namespace App\Services;

class AdminSsoService
{
    public const ALLOWED_APPS = ['auth', 'pass', 'drive'];
    public const TICKET_TTL_SECONDS = 30;

    /** @return list<int> */
    public static function allowedAdminIds(): array
    {
        $raw = trim(env_value('ECOSYSTEM_ALLOWED_ADMIN_IDS', ''));
        if ($raw === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $trimmed = trim($part);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $id = (int)$trimmed;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    public static function isAdminAllowed(int $adminId, string $role): bool
    {
        if ($role !== 'superadmin' || $adminId <= 0) {
            return false;
        }
        return in_array($adminId, self::allowedAdminIds(), true);
    }

    public static function secret(): string
    {
        return trim(env_value('ECOSYSTEM_SSO_SECRET', ''));
    }

    public static function isConfigured(): bool
    {
        return strlen(self::secret()) >= 32 && !empty(self::allowedAdminIds());
    }

    public static function isValidApp(string $app): bool
    {
        return in_array($app, self::ALLOWED_APPS, true);
    }

    public static function appOrigin(string $app): ?string
    {
        if (!self::isValidApp($app)) {
            return null;
        }
        $envKey = 'ECOSYSTEM_' . strtoupper($app) . '_ORIGIN';
        $override = trim(env_value($envKey, ''));
        $origin = $override !== '' ? $override : 'https://' . $app . '.fezadan.org';
        $parsed = parse_url($origin);
        if (!is_array($parsed) || !in_array($parsed['scheme'] ?? '', ['http', 'https'], true) || empty($parsed['host'])) {
            return null;
        }
        $scheme = strtolower((string)$parsed['scheme']);
        $host = strtolower((string)$parsed['host']);
        $isLocalHost = in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost');
        if ($scheme === 'http' && !$isLocalHost) {
            return null;
        }
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        return $scheme . '://' . $parsed['host'] . $port;
    }

    public static function appLabel(string $app): string
    {
        return match ($app) {
            'auth' => 'Fezadan Auth',
            'pass' => 'Fezadan Pass',
            'drive' => 'Fezadan Drive',
            default => 'Fezadan Ekosistemi',
        };
    }

    public static function sanitizeReturnPath(string $raw): string
    {
        $trimmed = trim($raw);
        if (
            $trimmed === '' ||
            strlen($trimmed) > 512 ||
            $trimmed[0] !== '/' ||
            str_starts_with($trimmed, '//') ||
            str_contains($trimmed, '\\') ||
            preg_match('/[\x00-\x1f\x7f]/', $trimmed) === 1
        ) {
            return '/';
        }
        if ($trimmed === '/login' || str_starts_with($trimmed, '/login?') || str_starts_with($trimmed, '/api/')) {
            return '/';
        }
        return $trimmed;
    }

    public static function isValidState(string $state): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $state) === 1;
    }

    public static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): ?string
    {
        if ($encoded === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            return null;
        }
        $padLen = (4 - (strlen($encoded) % 4)) % 4;
        $b64 = strtr($encoded, '-_', '+/') . str_repeat('=', $padLen);
        $decoded = base64_decode($b64, true);
        return $decoded === false ? null : $decoded;
    }

    /** @param array<string, mixed> $payload */
    public static function signTicket(array $payload): string
    {
        $secret = self::secret();
        if (strlen($secret) < 32) {
            throw new \RuntimeException('ECOSYSTEM_SSO_SECRET is not configured.');
        }
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new \RuntimeException('Unable to encode SSO ticket.');
        }
        $encoded = self::base64UrlEncode($json);
        $sig = hash_hmac('sha256', $encoded, $secret, true);
        return $encoded . '.' . self::base64UrlEncode($sig);
    }

    public static function issueLoginTicket(
        string $app,
        int $adminId,
        string $username,
        string $email,
        string $credFp,
        string $state,
        string $returnTo,
        ?int $now = null
    ): string {
        if (!self::isValidApp($app)) {
            throw new \InvalidArgumentException('Unsupported SSO audience.');
        }
        $iat = $now ?? time();
        $payload = [
            'v' => 1,
            'purpose' => 'sso',
            'aud' => $app,
            'adminId' => $adminId,
            'username' => strtolower(trim($username)),
            'email' => strtolower(trim($email)),
            'credFp' => strtolower(trim($credFp)),
            'state' => $state,
            'returnTo' => self::sanitizeReturnPath($returnTo),
            'jti' => bin2hex(random_bytes(16)),
            'iat' => $iat,
            'exp' => $iat + self::TICKET_TTL_SECONDS,
        ];
        return self::signTicket($payload);
    }

    /** @return array{app: string, adminId: int, jti: string, iat: int, exp: int}|null */
    public static function verifyLogoutTicket(string $ticket, ?int $now = null): ?array
    {
        $secret = self::secret();
        if (strlen($secret) < 32 || $ticket === '' || strlen($ticket) > 2048) {
            return null;
        }
        $parts = explode('.', $ticket, 3);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        [$encoded, $sigB64] = $parts;
        $expectedSig = hash_hmac('sha256', $encoded, $secret, true);
        $actualSig = self::base64UrlDecode($sigB64);
        if ($actualSig === null || !hash_equals($expectedSig, $actualSig)) {
            return null;
        }
        $json = self::base64UrlDecode($encoded);
        if ($json === null) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }

        $app = is_string($data['app'] ?? null) ? $data['app'] : '';
        $adminId = is_int($data['adminId'] ?? null) ? $data['adminId'] : 0;
        $jti = is_string($data['jti'] ?? null) ? $data['jti'] : '';
        $iat = is_int($data['iat'] ?? null) ? $data['iat'] : 0;
        $exp = is_int($data['exp'] ?? null) ? $data['exp'] : 0;
        $nowTs = $now ?? time();

        if (
            ($data['v'] ?? null) !== 1 ||
            ($data['purpose'] ?? null) !== 'logout' ||
            !self::isValidApp($app) ||
            $adminId <= 0 ||
            preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $jti) !== 1 ||
            $iat > $nowTs + 15 ||
            $exp < $nowTs - 5 ||
            $exp < $iat ||
            ($exp - $iat) > 180
        ) {
            return null;
        }

        return [
            'app' => $app,
            'adminId' => $adminId,
            'jti' => $jti,
            'iat' => $iat,
            'exp' => $exp,
        ];
    }
}
