<?php
// ================================================================
// CREDPAL — Credit Accounts Controller
// ================================================================

class CreditAccountsController
{
    /**
     * GET /credit-accounts
     * List all credit accounts for the current user
     */
    public function index(array $params): void
    {
        $user = Auth::guard(['wholesaler', 'retailer', 'admin']);
        ['page' => $page, 'perPage' => $perPage] = Helper::paginationParams();

        if ($user['role'] === 'wholesaler') {
            $sql   = 'SELECT ca.*,
                             u.name AS buyer_name, u.business_name AS buyer_business,
                             u.phone AS buyer_phone, u.trust_score AS buyer_trust
                      FROM credit_accounts ca
                      JOIN users u ON u.id = ca.buyer_id
                      WHERE ca.supplier_id = ?
                      ORDER BY ca.current_balance DESC';
            $binds = [$user['id']];
        } elseif ($user['role'] === 'retailer') {
            $sql   = 'SELECT ca.*,
                             u.name AS supplier_name, u.business_name AS supplier_business,
                             u.phone AS supplier_phone
                      FROM credit_accounts ca
                      JOIN users u ON u.id = ca.supplier_id
                      WHERE ca.buyer_id = ?
                      ORDER BY ca.current_balance DESC';
            $binds = [$user['id']];
        } else {
            $sql   = 'SELECT ca.*,
                             b.name AS buyer_name, b.business_name AS buyer_business,
                             s.name AS supplier_name, s.business_name AS supplier_business
                      FROM credit_accounts ca
                      JOIN users b ON b.id = ca.buyer_id
                      JOIN users s ON s.id = ca.supplier_id
                      ORDER BY ca.current_balance DESC';
            $binds = [];
        }

        Response::paginated(DB::paginate($sql, $binds, $page, $perPage));
    }

    /**
     * GET /credit-accounts/{id}
     * Full account with ledger
     */
    public function show(array $params): void
    {
        $user      = Auth::guard();
        $accountId = Helper::routeId($params);

        $account = DB::row(
            'SELECT ca.*,
                    b.name AS buyer_name, b.business_name AS buyer_business, b.phone AS buyer_phone, b.trust_score AS buyer_trust,
                    s.name AS supplier_name, s.business_name AS supplier_business, s.phone AS supplier_phone
             FROM credit_accounts ca
             JOIN users b ON b.id = ca.buyer_id
             JOIN users s ON s.id = ca.supplier_id
             WHERE ca.id = ?',
            [$accountId]
        );

        if (!$account) Response::notFound('Credit account not found');
        $this->assertAccess($user, $account);

        // Include recent transactions
        $account['recent_transactions'] = DB::all(
            'SELECT * FROM transactions WHERE credit_account_id = ? ORDER BY created_at DESC LIMIT 20',
            [$accountId]
        );

        // Reconciliation summary
        $account['reconciliation'] = [
            'previous_balance' => 0, // would come from first transaction
            'total_debits'     => DB::val('SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE credit_account_id = ? AND type = "debit"',  [$accountId]),
            'total_credits'    => DB::val('SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE credit_account_id = ? AND type = "credit"', [$accountId]),
            'current_balance'  => $account['current_balance'],
        ];

        Response::success($account);
    }

    /**
     * GET /credit-accounts/with/{partner_id}
     * Get account between current user and a specific partner
     */
    public function withPartner(array $params): void
    {
        $user      = Auth::guard(['wholesaler', 'retailer']);
        $partnerId = Helper::routeId($params, 'partner_id');

        $supplierId = $user['role'] === 'wholesaler' ? $user['id'] : $partnerId;
        $buyerId    = $user['role'] === 'retailer'   ? $user['id'] : $partnerId;

        $account = DB::row(
            'SELECT ca.*,
                    b.name AS buyer_name, b.business_name AS buyer_business, b.trust_score AS buyer_trust,
                    s.name AS supplier_name, s.business_name AS supplier_business
             FROM credit_accounts ca
             JOIN users b ON b.id = ca.buyer_id
             JOIN users s ON s.id = ca.supplier_id
             WHERE ca.supplier_id = ? AND ca.buyer_id = ?',
            [$supplierId, $buyerId]
        );

        if (!$account) Response::notFound('No credit account found between you and this partner');

        $account['recent_transactions'] = DB::all(
            'SELECT * FROM transactions WHERE credit_account_id = ? ORDER BY created_at DESC LIMIT 10',
            [$account['id']]
        );

        Response::success($account);
    }

    /**
     * GET /credit-accounts/{id}/transactions
     * Full paginated ledger for an account
     */
    public function transactions(array $params): void
    {
        $user      = Auth::guard();
        $accountId = Helper::routeId($params);

        $account = DB::row('SELECT * FROM credit_accounts WHERE id = ?', [$accountId]);
        if (!$account) Response::notFound('Credit account not found');
        $this->assertAccess($user, $account);

        ['page' => $page, 'perPage' => $perPage] = Helper::paginationParams();

        $sql    = 'SELECT * FROM transactions WHERE credit_account_id = ? ORDER BY created_at DESC';
        $result = DB::paginate($sql, [$accountId], $page, $perPage);
        Response::paginated($result);
    }

    /**
     * PATCH /credit-accounts/{id}/freeze
     * Supplier freezes an account
     */
    public function freeze(array $params): void
    {
        $user      = Auth::guard(['wholesaler']);
        $accountId = Helper::routeId($params);

        $account = DB::row('SELECT * FROM credit_accounts WHERE id = ? AND supplier_id = ?', [$accountId, $user['id']]);
        if (!$account) Response::notFound('Account not found');

        DB::run('UPDATE credit_accounts SET status = "frozen" WHERE id = ?', [$accountId]);

        Helper::notify($account['buyer_id'], 'ACCOUNT_FROZEN', 'Credit Account Frozen',
            'Your credit account has been temporarily frozen. Contact your supplier for more information.',
            ['account_id' => $accountId]
        );

        Response::success(null, 'Account frozen');
    }

    /**
     * PATCH /credit-accounts/{id}/unfreeze
     */
    public function unfreeze(array $params): void
    {
        $user      = Auth::guard(['wholesaler']);
        $accountId = Helper::routeId($params);

        $account = DB::row('SELECT * FROM credit_accounts WHERE id = ? AND supplier_id = ?', [$accountId, $user['id']]);
        if (!$account) Response::notFound('Account not found');

        DB::run('UPDATE credit_accounts SET status = "active" WHERE id = ?', [$accountId]);

        Helper::notify($account['buyer_id'], 'ACCOUNT_UNFROZEN', 'Credit Account Reactivated',
            'Your credit account has been reactivated.',
            ['account_id' => $accountId]
        );

        Response::success(null, 'Account unfrozen');
    }

    /**
     * POST /credit-accounts/{id}/manual-adjustment
     * Admin or supplier applies a manual balance adjustment
     */
    public function manualAdjustment(array $params): void
    {
        $user      = Auth::guard(['wholesaler', 'admin']);
        $accountId = Helper::routeId($params);

        $errors = Request::validate([
            'amount'      => 'required|numeric',
            'type'        => 'required|in:debit,credit',
            'description' => 'required|max:300',
        ]);
        if ($errors) Response::validationError($errors);

        $account = DB::row('SELECT * FROM credit_accounts WHERE id = ?', [$accountId]);
        if (!$account) Response::notFound('Account not found');

        if ($user['role'] === 'wholesaler' && $account['supplier_id'] != $user['id']) {
            Response::forbidden('Access denied');
        }

        $type        = Request::input('type');
        $amount      = abs((float) Request::input('amount'));
        $description = Request::input('description');
        $prevBalance = $account['current_balance'];

        $newBalance = $type === 'debit'
            ? $prevBalance + $amount
            : max(0, $prevBalance - $amount);

        DB::begin();
        try {
            DB::run('UPDATE credit_accounts SET current_balance = ? WHERE id = ?', [$newBalance, $accountId]);

            DB::run(
                'INSERT INTO transactions (credit_account_id, type, amount, balance_before, balance_after, reference_type, description, created_by)
                 VALUES (?, ?, ?, ?, ?, "manual", ?, ?)',
                [$accountId, $type, $amount, $prevBalance, $newBalance, $description, $user['id']]
            );
            DB::commit();
        } catch (\Exception $e) {
            DB::rollback();
            Response::error('Adjustment failed: ' . $e->getMessage(), 500);
        }

        Helper::notify($account['buyer_id'], 'BALANCE_ADJUSTED', 'Balance Adjusted',
            "A manual balance adjustment of ₦" . number_format($amount, 2) . " ($type) has been applied to your credit account.",
            ['account_id' => $accountId]
        );

        Response::success(['new_balance' => $newBalance], 'Adjustment applied');
    }

    // ---- Private ----

    private function assertAccess(array $user, array $account): void
    {
        if ($user['role'] === 'admin') return;
        if ($user['role'] === 'wholesaler' && $account['supplier_id'] != $user['id']) Response::forbidden('Access denied');
        if ($user['role'] === 'retailer'   && $account['buyer_id']    != $user['id']) Response::forbidden('Access denied');
    }
}
