<?php
// ================================================================
// CREDPAL — Helper Utilities
// ================================================================

class Helper
{
    // ---- Reference Number Generators ----

    public static function orderRef(): string
    {
        return 'CPO-' . date('Y') . str_pad(
            (int) DB::val('SELECT COUNT(*) + 1 FROM orders'),
            5, '0', STR_PAD_LEFT
        );
    }

    public static function paymentRef(): string
    {
        return 'CPP-' . date('Y') . str_pad(
            (int) DB::val('SELECT COUNT(*) + 1 FROM payments'),
            5, '0', STR_PAD_LEFT
        );
    }

    public static function disputeRef(): string
    {
        return 'CPD-' . date('Y') . str_pad(
            (int) DB::val('SELECT COUNT(*) + 1 FROM disputes'),
            5, '0', STR_PAD_LEFT
        );
    }

    // ---- OTP ----

    public static function generateOTP(
        int    $userId,
        string $purpose,
        string $reference = ''
    ): string {
        // Invalidate any previous OTP for same user+purpose+reference
        DB::run(
            'DELETE FROM otp_tokens WHERE user_id = ? AND purpose = ? AND reference = ?',
            [$userId, $purpose, $reference]
        );

        $code      = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = date('Y-m-d H:i:s', time() + OTP_TTL);

        DB::run(
            'INSERT INTO otp_tokens (user_id, code, purpose, reference, expires_at)
             VALUES (?, ?, ?, ?, ?)',
            [$userId, $code, $purpose, $reference, $expiresAt]
        );

        return $code;
    }

    public static function verifyOTP(
        int    $userId,
        string $code,
        string $purpose,
        string $reference = ''
    ): bool {
        $row = DB::row(
            'SELECT id FROM otp_tokens
             WHERE  user_id   = ?
             AND    code      = ?
             AND    purpose   = ?
             AND    reference = ?
             AND    used      = 0
             AND    expires_at > NOW()',
            [$userId, $code, $purpose, $reference]
        );

        if (!$row) return false;

        DB::run('UPDATE otp_tokens SET used = 1 WHERE id = ?', [$row['id']]);
        return true;
    }

    // ---- File Upload ----

    /**
     * Handle a file upload, return relative path or null on failure.
     * $errors is passed by reference and populated on validation fail.
     */
    public static function uploadFile(array $file, string $subDir, array &$errors): ?string
    {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'File upload error code: ' . $file['error'];
            return null;
        }

        if ($file['size'] > MAX_UPLOAD_SIZE) {
            $errors[] = 'File size exceeds 5MB limit';
            return null;
        }

        $finfo    = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($mimeType, ALLOWED_IMAGE_TYPES, true)) {
            $errors[] = 'File type not allowed. Use JPEG, PNG, or WebP.';
            return null;
        }

        $ext     = pathinfo($file['name'], PATHINFO_EXTENSION);
        $name    = bin2hex(random_bytes(12)) . '.' . strtolower($ext);
        $dir     = UPLOAD_DIR . $subDir . '/';

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $dest = $dir . $name;
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            $errors[] = 'Could not save uploaded file';
            return null;
        }

        return UPLOAD_URL . $subDir . '/' . $name;
    }

    // ---- Notifications ----

    public static function notify(int $userId, string $type, string $title, string $body, array $data = []): void
    {
        DB::run(
            'INSERT INTO notifications (user_id, type, title, body, data) VALUES (?, ?, ?, ?, ?)',
            [$userId, $type, $title, $body, empty($data) ? null : json_encode($data)]
        );
        // In Phase 2: push to FCM / Expo here
    }

    // ---- Trust Score ----

    public static function recalculateTrustScore(int $userId): void
    {
        // Component 1: payment timeliness (from credit accounts this user is buyer)
        $accounts = DB::all(
            'SELECT * FROM credit_accounts WHERE buyer_id = ?',
            [$userId]
        );

        // Simple heuristic for MVP:
        // Start at 5.0
        // +0.5 for each order completed without dispute (max +3)
        // -1.0 for each overdue flag
        // +1.0 if payment on-time rate > 80%

        $totalOrders    = 0;
        $disputedOrders = 0;
        $overdueAccounts= 0;

        foreach ($accounts as $acct) {
            $totalOrders    += $acct['total_orders'];
            $overdueAccounts += ($acct['overdue_amount'] > 0) ? 1 : 0;
        }

        $disputes = (int) DB::val(
            'SELECT COUNT(*) FROM disputes WHERE raised_by = ? OR against_user = ?',
            [$userId, $userId]
        );

        $score = 5.00;
        $score += min(3.00, $totalOrders * 0.1);
        $score -= min(3.00, $overdueAccounts * 1.0);
        $score -= min(2.00, $disputes * 0.5);
        $score  = max(0, min(10, round($score, 2)));

        DB::run('UPDATE users SET trust_score = ? WHERE id = ?', [$score, $userId]);
    }

    // ---- Pagination Params ----

    public static function paginationParams(): array
    {
        return [
            'page'    => Request::page(),
            'perPage' => Request::perPage(),
        ];
    }

    // ---- Safe Int from Route Params ----

    public static function routeId(array $params, string $key = 'id'): int
    {
        $val = (int) ($params[$key] ?? 0);
        if ($val <= 0) {
            Response::error("Invalid $key in URL", 400);
            exit;
        }
        return $val;
    }
}
