<?php
// ================================================================
// CREDPAL — Auth Controller
// ================================================================

class AuthController
{
    /**
     * POST /auth/register
     */
    public function register(array $params): void
    {
        $errors = Request::validate([
            'name'          => 'required|min:2|max:150',
            'email'         => 'email|max:191',
            'phone'         => 'phone',
            'password'      => 'required|min:6|max:100',
            'role'          => 'required|in:wholesaler,retailer',
            'business_name' => 'max:200',
        ]);

        if ($errors) {
            Response::validationError($errors);
        }

        $body = Request::body();

        // At least one of email or phone required
        $email = trim($body['email'] ?? '');
        $phone = trim($body['phone'] ?? '');

        if (empty($email) && empty($phone)) {
            Response::validationError(['contact' => ['Provide at least an email or phone number']]);
        }

        // Uniqueness checks
        if ($email) {
            $exists = DB::val('SELECT id FROM users WHERE email = ?', [$email]);
            if ($exists) Response::error('Email is already registered', 409);
        }
        if ($phone) {
            $exists = DB::val('SELECT id FROM users WHERE phone = ?', [$phone]);
            if ($exists) Response::error('Phone number is already registered', 409);
        }

        $passwordHash = password_hash($body['password'], PASSWORD_BCRYPT);

        $userId = DB::insert(
            'INSERT INTO users (name, email, phone, password_hash, role, business_name, state, lga, address)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                trim($body['name']),
                $email ?: null,
                $phone ?: null,
                $passwordHash,
                $body['role'],
                trim($body['business_name'] ?? ''),
                trim($body['state'] ?? ''),
                trim($body['lga']   ?? ''),
                trim($body['address'] ?? ''),
            ]
        );

        $user  = DB::row('SELECT id, name, email, phone, role, business_name, state, lga, kyc_status, trust_score, created_at FROM users WHERE id = ?', [$userId]);
        $token = Auth::createToken($userId);

        Helper::notify(
            $userId,
            'WELCOME',
            'Welcome to CredPal!',
            'Your account has been created. Complete your profile to start trading on credit.'
        );

        Response::created([
            'user'  => $user,
            'token' => $token,
        ], 'Registration successful');
    }

    /**
     * POST /auth/login
     */
    public function login(array $params): void
    {
        $errors = Request::validate([
            'password' => 'required',
        ]);
        if ($errors) Response::validationError($errors);

        $body     = Request::body();
        $login    = trim($body['email'] ?? $body['phone'] ?? '');
        $password = $body['password'];

        if (empty($login)) {
            Response::validationError(['login' => ['Provide email or phone']]);
        }

        // Try email, then phone
        $user = DB::row('SELECT * FROM users WHERE email = ? OR phone = ?', [$login, $login]);

        if (!$user || !password_verify($password, $user['password_hash'])) {
            Response::error('Invalid credentials', 401);
        }

        if ($user['status'] !== 'active') {
            Response::forbidden('Your account is suspended. Contact support.');
        }

        $token = Auth::createToken($user['id']);

        $safe = $this->safeUser($user);

        Response::success([
            'user'  => $safe,
            'token' => $token,
        ], 'Login successful');
    }

    /**
     * POST /auth/logout
     */
    public function logout(array $params): void
    {
        Auth::guard();
        $token = Request::bearerToken();
        Auth::revokeToken($token);
        Response::success(null, 'Logged out successfully');
    }

    /**
     * GET /auth/me
     */
    public function me(array $params): void
    {
        $user = Auth::guard();
        $full = DB::row(
            'SELECT id, name, email, phone, role, business_name, state, lga, address,
                    cac_document, id_document, kyc_status, trust_score, status, created_at
             FROM users WHERE id = ?',
            [$user['id']]
        );
        Response::success($full);
    }

    /**
     * PUT /auth/me
     * Update own profile (non-sensitive fields)
     */
    public function updateProfile(array $params): void
    {
        $user   = Auth::guard();
        $errors = Request::validate([
            'name'          => 'min:2|max:150',
            'business_name' => 'max:200',
            'state'         => 'max:100',
            'lga'           => 'max:100',
            'address'       => 'max:500',
        ]);
        if ($errors) Response::validationError($errors);

        $body = Request::body();
        $allowed = ['name', 'business_name', 'state', 'lga', 'address'];
        $set = [];
        $values = [];

        foreach ($allowed as $field) {
            if (isset($body[$field])) {
                $set[]    = "$field = ?";
                $values[] = trim((string)$body[$field]);
            }
        }

        if (empty($set)) Response::error('No fields to update', 400);

        $values[] = $user['id'];
        DB::run('UPDATE users SET ' . implode(', ', $set) . ' WHERE id = ?', $values);

        $updated = DB::row(
            'SELECT id, name, email, phone, role, business_name, state, lga, address, kyc_status, trust_score FROM users WHERE id = ?',
            [$user['id']]
        );
        Response::success($updated, 'Profile updated');
    }

    /**
     * POST /auth/change-password
     */
    public function changePassword(array $params): void
    {
        $user   = Auth::guard();
        $errors = Request::validate([
            'current_password' => 'required',
            'new_password'     => 'required|min:6',
        ]);
        if ($errors) Response::validationError($errors);

        $body = Request::body();
        $full = DB::row('SELECT password_hash FROM users WHERE id = ?', [$user['id']]);

        if (!password_verify($body['current_password'], $full['password_hash'])) {
            Response::error('Current password is incorrect', 401);
        }

        $newHash = password_hash($body['new_password'], PASSWORD_BCRYPT);
        DB::run('UPDATE users SET password_hash = ? WHERE id = ?', [$newHash, $user['id']]);

        // Revoke existing token — force re-login
        Auth::revokeToken(Request::bearerToken());

        Response::success(null, 'Password changed. Please log in again.');
    }

    /**
     * POST /auth/set-pin
     * Set or change transaction PIN (4 digits)
     */
    public function setPin(array $params): void
    {
        $user   = Auth::guard();
        $errors = Request::validate([
            'pin'      => 'required|regex:/^\d{4}$/',
            'password' => 'required',
        ]);
        if ($errors) Response::validationError($errors);

        $body = Request::body();
        $full = DB::row('SELECT password_hash FROM users WHERE id = ?', [$user['id']]);

        if (!password_verify($body['password'], $full['password_hash'])) {
            Response::error('Incorrect password', 401);
        }

        $pinHash = password_hash($body['pin'], PASSWORD_BCRYPT);
        DB::run('UPDATE users SET pin_hash = ? WHERE id = ?', [$pinHash, $user['id']]);

        Response::success(null, 'Transaction PIN set successfully');
    }

    // ---- Private ----

    private function safeUser(array $user): array
    {
        unset($user['password_hash'], $user['pin_hash']);
        return $user;
    }
}
