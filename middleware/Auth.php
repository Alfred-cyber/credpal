<?php
// ================================================================
// CREDPAL — Auth Middleware
// ================================================================

class Auth
{
    private static ?array $currentUser = null;

    /**
     * Require authentication.
     * Reads Bearer token from Authorization header,
     * looks it up in auth_tokens table, returns user array.
     * Calls Response::unauthorized() and exits on failure.
     */
    public static function guard(array $allowedRoles = []): array
    {
        $token = Request::bearerToken();

        if (!$token) {
            Response::unauthorized('No token provided. Include Authorization: Bearer <token>');
            exit;
        }

        $row = DB::row(
            'SELECT t.user_id, t.expires_at, u.id, u.name, u.email, u.phone,
                    u.role, u.status, u.business_name, u.trust_score, u.kyc_status
             FROM   auth_tokens t
             JOIN   users u ON u.id = t.user_id
             WHERE  t.token = ?',
            [$token]
        );

        if (!$row) {
            Response::unauthorized('Invalid token');
            exit;
        }

        if (strtotime($row['expires_at']) < time()) {
            // Clean up expired token
            DB::run('DELETE FROM auth_tokens WHERE token = ?', [$token]);
            Response::unauthorized('Token expired. Please log in again.');
            exit;
        }

        if ($row['status'] !== 'active') {
            Response::forbidden('Your account has been suspended. Contact support.');
            exit;
        }

        if (!empty($allowedRoles) && !in_array($row['role'], $allowedRoles, true)) {
            Response::forbidden('You do not have permission to access this resource.');
            exit;
        }

        self::$currentUser = $row;
        return $row;
    }

    /** Return the currently authenticated user (set after guard() runs) */
    public static function user(): ?array
    {
        return self::$currentUser;
    }

    /** Create a token for a user, return token string */
    public static function createToken(int $userId): string
    {
        // Remove old tokens for this user (single session)
        DB::run('DELETE FROM auth_tokens WHERE user_id = ?', [$userId]);

        $token     = bin2hex(random_bytes(32)); // 64-char hex string
        $expiresAt = date('Y-m-d H:i:s', time() + TOKEN_TTL);

        DB::run(
            'INSERT INTO auth_tokens (user_id, token, expires_at) VALUES (?, ?, ?)',
            [$userId, $token, $expiresAt]
        );

        return $token;
    }

    /** Revoke a specific token */
    public static function revokeToken(string $token): void
    {
        DB::run('DELETE FROM auth_tokens WHERE token = ?', [$token]);
    }
}
