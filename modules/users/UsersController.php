<?php
// ================================================================
// CREDPAL — Users & Supplier-Retailer Controller
// ================================================================

class UsersController
{
    // ================================================================
    // SUPPLIER ↔ RETAILER LINKING
    // ================================================================

    /**
     * POST /relationships
     * Either party initiates a link request
     */
    public function linkRequest(array $params): void
    {
        $user   = Auth::guard(['wholesaler', 'retailer']);
        $errors = Request::validate([
            'partner_id' => 'required|integer',
        ]);
        if ($errors) Response::validationError($errors);

        $partnerId = (int) Request::input('partner_id');
        if ($partnerId === $user['id']) Response::error("You can't link with yourself", 400);

        $partner = DB::row('SELECT id, role, name, business_name FROM users WHERE id = ? AND status = "active"', [$partnerId]);
        if (!$partner) Response::notFound('User not found');

        // Enforce correct pairing
        if ($user['role'] === 'wholesaler' && $partner['role'] !== 'retailer') {
            Response::error('A wholesaler can only link with a retailer', 400);
        }
        if ($user['role'] === 'retailer' && $partner['role'] !== 'wholesaler') {
            Response::error('A retailer can only link with a wholesaler', 400);
        }

        $supplierId = $user['role'] === 'wholesaler' ? $user['id'] : $partnerId;
        $retailerId = $user['role'] === 'retailer'   ? $user['id'] : $partnerId;

        // Check existing
        $existing = DB::row(
            'SELECT * FROM supplier_retailer WHERE supplier_id = ? AND retailer_id = ?',
            [$supplierId, $retailerId]
        );

        if ($existing) {
            if ($existing['status'] === 'active') Response::error('Link already active', 409);
            if ($existing['status'] === 'pending') Response::error('Link request already pending', 409);
        }

        DB::run(
            'INSERT INTO supplier_retailer (supplier_id, retailer_id, invited_by, status)
             VALUES (?, ?, ?, "pending")
             ON DUPLICATE KEY UPDATE status = "pending", invited_by = ?',
            [$supplierId, $retailerId, $user['role'], $user['role']]
        );

        Helper::notify($partnerId, 'LINK_REQUEST', 'New Link Request',
            ($user['business_name'] ?: $user['name']) . ' wants to trade with you on CredPal.',
            ['from_user_id' => $user['id']]
        );

        Response::created(null, 'Link request sent');
    }

    /**
     * PATCH /relationships/{id}/respond
     * The receiving party accepts or declines
     */
    public function respondToLink(array $params): void
    {
        $user     = Auth::guard(['wholesaler', 'retailer']);
        $relId    = Helper::routeId($params);
        $errors   = Request::validate(['action' => 'required|in:accept,decline']);
        if ($errors) Response::validationError($errors);

        $rel = DB::row('SELECT * FROM supplier_retailer WHERE id = ?', [$relId]);
        if (!$rel) Response::notFound('Relationship not found');

        // Only the OTHER party can respond
        $myPartyId = $user['role'] === 'wholesaler' ? $rel['supplier_id'] : $rel['retailer_id'];
        if ($myPartyId !== $user['id']) Response::forbidden('You cannot respond to this request');

        if ($rel['status'] !== 'pending') Response::error('Request is no longer pending', 400);

        $action = Request::input('action');

        if ($action === 'accept') {
            $creditLimit = (float) Request::input('credit_limit', 0);

            DB::run(
                'UPDATE supplier_retailer SET status = "active", credit_limit = ? WHERE id = ?',
                [$creditLimit, $relId]
            );

            // Create or reset credit account
            DB::run(
                'INSERT INTO credit_accounts (supplier_id, buyer_id, credit_limit)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE status = "active", credit_limit = ?',
                [$rel['supplier_id'], $rel['retailer_id'], $creditLimit, $creditLimit]
            );

            // Notify the requester
            $notifyUserId = ($rel['invited_by'] === 'wholesaler') ? $rel['supplier_id'] : $rel['retailer_id'];
            Helper::notify($notifyUserId, 'LINK_ACCEPTED', 'Link Accepted',
                ($user['business_name'] ?: $user['name']) . ' has accepted your link request.',
                ['relationship_id' => $relId]
            );

            Response::success(null, 'Link accepted');
        } else {
            DB::run('DELETE FROM supplier_retailer WHERE id = ?', [$relId]);
            Response::success(null, 'Link declined');
        }
    }

    /**
     * GET /relationships
     * List all relationships for the current user
     */
    public function myRelationships(array $params): void
    {
        $user = Auth::guard(['wholesaler', 'retailer']);

        if ($user['role'] === 'wholesaler') {
            $rows = DB::all(
                'SELECT sr.*, u.name AS retailer_name, u.business_name AS retailer_business,
                        u.phone AS retailer_phone, u.trust_score AS retailer_trust,
                        ca.current_balance, ca.credit_limit AS account_credit_limit
                 FROM supplier_retailer sr
                 JOIN users u ON u.id = sr.retailer_id
                 LEFT JOIN credit_accounts ca ON ca.supplier_id = sr.supplier_id AND ca.buyer_id = sr.retailer_id
                 WHERE sr.supplier_id = ?
                 ORDER BY sr.created_at DESC',
                [$user['id']]
            );
        } else {
            $rows = DB::all(
                'SELECT sr.*, u.name AS supplier_name, u.business_name AS supplier_business,
                        u.phone AS supplier_phone, u.trust_score AS supplier_trust,
                        ca.current_balance, ca.credit_limit AS account_credit_limit
                 FROM supplier_retailer sr
                 JOIN users u ON u.id = sr.supplier_id
                 LEFT JOIN credit_accounts ca ON ca.supplier_id = sr.supplier_id AND ca.buyer_id = sr.retailer_id
                 WHERE sr.retailer_id = ?
                 ORDER BY sr.created_at DESC',
                [$user['id']]
            );
        }

        Response::success($rows);
    }

    /**
     * PATCH /relationships/{id}/credit-limit
     * Supplier updates credit limit for a retailer
     */
    public function updateCreditLimit(array $params): void
    {
        $user   = Auth::guard(['wholesaler']);
        $relId  = Helper::routeId($params);
        $errors = Request::validate(['credit_limit' => 'required|numeric']);
        if ($errors) Response::validationError($errors);

        $rel = DB::row(
            'SELECT * FROM supplier_retailer WHERE id = ? AND supplier_id = ? AND status = "active"',
            [$relId, $user['id']]
        );
        if (!$rel) Response::notFound('Active relationship not found');

        $limit = (float) Request::input('credit_limit');

        DB::run('UPDATE supplier_retailer SET credit_limit = ? WHERE id = ?', [$limit, $relId]);
        DB::run(
            'UPDATE credit_accounts SET credit_limit = ? WHERE supplier_id = ? AND buyer_id = ?',
            [$limit, $rel['supplier_id'], $rel['retailer_id']]
        );

        Response::success(null, 'Credit limit updated');
    }

    // ================================================================
    // ADMIN USER MANAGEMENT
    // ================================================================

    /**
     * GET /admin/users
     */
    public function adminListUsers(array $params): void
    {
        Auth::guard(['admin']);
        ['page' => $page, 'perPage' => $perPage] = Helper::paginationParams();

        $role   = Request::query('role', '');
        $status = Request::query('status', '');
        $search = Request::query('search', '');

        $sql    = 'SELECT id, name, email, phone, role, business_name, state, kyc_status, trust_score, status, created_at FROM users WHERE 1=1';
        $binds  = [];

        if ($role)   { $sql .= ' AND role = ?';   $binds[] = $role; }
        if ($status) { $sql .= ' AND status = ?'; $binds[] = $status; }
        if ($search) {
            $sql .= ' AND (name LIKE ? OR email LIKE ? OR phone LIKE ? OR business_name LIKE ?)';
            $binds = array_merge($binds, ["%$search%", "%$search%", "%$search%", "%$search%"]);
        }

        $sql .= ' ORDER BY created_at DESC';
        Response::paginated(DB::paginate($sql, $binds, $page, $perPage));
    }

    /**
     * PATCH /admin/users/{id}/kyc
     */
    public function adminUpdateKyc(array $params): void
    {
        Auth::guard(['admin']);
        $userId = Helper::routeId($params);
        $errors = Request::validate(['kyc_status' => 'required|in:verified,rejected,pending']);
        if ($errors) Response::validationError($errors);

        DB::run('UPDATE users SET kyc_status = ? WHERE id = ?', [Request::input('kyc_status'), $userId]);

        Helper::notify($userId, 'KYC_UPDATE', 'KYC Status Update',
            'Your KYC verification status has been updated to: ' . Request::input('kyc_status')
        );

        Response::success(null, 'KYC status updated');
    }

    /**
     * PATCH /admin/users/{id}/status
     */
    public function adminUpdateStatus(array $params): void
    {
        Auth::guard(['admin']);
        $userId = Helper::routeId($params);
        $errors = Request::validate(['status' => 'required|in:active,suspended']);
        if ($errors) Response::validationError($errors);

        DB::run('UPDATE users SET status = ? WHERE id = ?', [Request::input('status'), $userId]);

        Helper::notify($userId, 'ACCOUNT_STATUS', 'Account Status Update',
            'Your account status has been changed to: ' . Request::input('status')
        );

        Response::success(null, 'User status updated');
    }

    /**
     * GET /admin/users/{id}
     */
    public function adminShowUser(array $params): void
    {
        Auth::guard(['admin']);
        $userId = Helper::routeId($params);
        $user   = DB::row(
            'SELECT id, name, email, phone, role, business_name, state, lga, address,
                    cac_document, id_document, kyc_status, trust_score, status, created_at
             FROM users WHERE id = ?',
            [$userId]
        );
        if (!$user) Response::notFound('User not found');
        Response::success($user);
    }
}
