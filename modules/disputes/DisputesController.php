<?php
// ================================================================
// CREDPAL — Disputes Controller
// ================================================================

class DisputesController
{
    /**
     * POST /disputes
     * Either party raises a dispute
     */
    public function create(array $params): void
    {
        $user   = Auth::guard(['wholesaler', 'retailer']);
        $errors = Request::validate([
            'type'        => 'required|in:wrong_quantity,wrong_product,not_received,payment_not_credited,other',
            'description' => 'required|min:10|max:2000',
        ]);
        if ($errors) Response::validationError($errors);

        $body     = Request::body();
        $orderId  = (int)($body['order_id']   ?? 0);
        $paymentId= (int)($body['payment_id'] ?? 0);

        if (!$orderId && !$paymentId) {
            Response::error('Provide either order_id or payment_id', 400);
        }

        // Determine against_user
        $againstUserId = 0;

        if ($orderId) {
            $order = DB::row('SELECT * FROM orders WHERE id = ?', [$orderId]);
            if (!$order) Response::notFound('Order not found');

            // Access check
            if ($user['role'] === 'wholesaler' && $order['supplier_id'] != $user['id']) Response::forbidden('Access denied');
            if ($user['role'] === 'retailer'   && $order['buyer_id']    != $user['id']) Response::forbidden('Access denied');

            $againstUserId = $user['role'] === 'wholesaler' ? $order['buyer_id'] : $order['supplier_id'];
        }

        if ($paymentId) {
            $payment = DB::row('SELECT * FROM payments WHERE id = ?', [$paymentId]);
            if (!$payment) Response::notFound('Payment not found');

            if ($user['role'] === 'wholesaler' && $payment['supplier_id'] != $user['id']) Response::forbidden('Access denied');
            if ($user['role'] === 'retailer'   && $payment['buyer_id']    != $user['id']) Response::forbidden('Access denied');

            $againstUserId = $user['role'] === 'wholesaler' ? $payment['buyer_id'] : $payment['supplier_id'];
        }

        // Check no open dispute already exists for this order/payment
        if ($orderId) {
            $existingDispute = DB::val(
                'SELECT id FROM disputes WHERE order_id = ? AND status IN ("open","responded")',
                [$orderId]
            );
            if ($existingDispute) Response::error('An open dispute already exists for this order', 409);
        }

        // Handle optional evidence file
        $evidencePath = null;
        $file = Request::file('evidence');
        if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
            $fileErrors = [];
            $evidencePath = Helper::uploadFile($file, 'disputes', $fileErrors);
            if ($fileErrors) Response::error('Evidence upload failed: ' . implode(', ', $fileErrors), 400);
        }

        $disputeRef = Helper::disputeRef();

        $disputeId = DB::insert(
            'INSERT INTO disputes (dispute_ref, order_id, payment_id, raised_by, against_user, type, description, evidence)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $disputeRef,
                $orderId  ?: null,
                $paymentId?: null,
                $user['id'],
                $againstUserId,
                $body['type'],
                trim($body['description']),
                $evidencePath,
            ]
        );

        // Flag the order as disputed
        if ($orderId) {
            DB::run('UPDATE orders SET status = "disputed" WHERE id = ?', [$orderId]);
        }

        // Notify against-user and admin
        Helper::notify($againstUserId, 'DISPUTE_OPENED', 'Dispute Raised Against You',
            ($user['business_name'] ?: $user['name']) . " has raised a dispute ({$disputeRef}). Please respond.",
            ['dispute_id' => $disputeId]
        );

        $admin = DB::row('SELECT id FROM users WHERE role = "admin" LIMIT 1');
        if ($admin) {
            Helper::notify($admin['id'], 'DISPUTE_ADMIN', 'New Dispute',
                "Dispute {$disputeRef} raised. Awaiting response.",
                ['dispute_id' => $disputeId]
            );
        }

        $dispute = DB::row('SELECT * FROM disputes WHERE id = ?', [$disputeId]);
        Response::created($dispute, 'Dispute raised successfully');
    }

    /**
     * POST /disputes/{id}/respond
     * The other party submits their response
     */
    public function respond(array $params): void
    {
        $user      = Auth::guard(['wholesaler', 'retailer']);
        $disputeId = Helper::routeId($params);
        $errors    = Request::validate(['message' => 'required|min:10|max:2000']);
        if ($errors) Response::validationError($errors);

        $dispute = DB::row('SELECT * FROM disputes WHERE id = ?', [$disputeId]);
        if (!$dispute) Response::notFound('Dispute not found');

        if ($dispute['status'] !== 'open') Response::error("Dispute is already {$dispute['status']}", 400);

        // The responder must be the against_user
        if ($dispute['against_user'] != $user['id']) {
            Response::forbidden('You are not the respondent on this dispute');
        }

        $evidencePath = null;
        $file = Request::file('evidence');
        if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
            $fileErrors = [];
            $evidencePath = Helper::uploadFile($file, 'disputes', $fileErrors);
            if ($fileErrors) Response::error('Evidence upload failed: ' . implode(', ', $fileErrors), 400);
        }

        DB::run(
            'INSERT INTO dispute_responses (dispute_id, user_id, message, evidence) VALUES (?, ?, ?, ?)',
            [$disputeId, $user['id'], trim(Request::input('message')), $evidencePath]
        );

        DB::run('UPDATE disputes SET status = "responded" WHERE id = ?', [$disputeId]);

        Helper::notify($dispute['raised_by'], 'DISPUTE_RESPONDED', 'Dispute Response Received',
            "The respondent has replied to dispute {$dispute['dispute_ref']}.",
            ['dispute_id' => $disputeId]
        );

        // Notify admin
        $admin = DB::row('SELECT id FROM users WHERE role = "admin" LIMIT 1');
        if ($admin) {
            Helper::notify($admin['id'], 'DISPUTE_RESPONDED', 'Dispute Awaiting Resolution',
                "Dispute {$dispute['dispute_ref']} has a response and needs admin resolution.",
                ['dispute_id' => $disputeId]
            );
        }

        Response::success(null, 'Response submitted');
    }

    /**
     * PATCH /disputes/{id}/resolve
     * Admin resolves a dispute
     */
    public function resolve(array $params): void
    {
        $user      = Auth::guard(['admin']);
        $disputeId = Helper::routeId($params);
        $errors    = Request::validate(['resolution' => 'required|min:10|max:2000']);
        if ($errors) Response::validationError($errors);

        $dispute = DB::row('SELECT * FROM disputes WHERE id = ?', [$disputeId]);
        if (!$dispute) Response::notFound('Dispute not found');

        if ($dispute['status'] === 'resolved') Response::error('Dispute already resolved', 400);

        $adjustment = (float) Request::input('balance_adjustment', 0);
        $adjustType = Request::input('adjustment_type', 'credit'); // credit or debit

        DB::begin();
        try {
            DB::run(
                'UPDATE disputes SET status = "resolved", resolution = ?, resolved_by = ?, balance_adjustment = ? WHERE id = ?',
                [trim(Request::input('resolution')), $user['id'], $adjustment, $disputeId]
            );

            // If there's a balance adjustment, apply it
            if ($adjustment > 0 && $dispute['order_id']) {
                $order = DB::row('SELECT * FROM orders WHERE id = ?', [$dispute['order_id']]);
                if ($order) {
                    $account = DB::row(
                        'SELECT * FROM credit_accounts WHERE supplier_id = ? AND buyer_id = ?',
                        [$order['supplier_id'], $order['buyer_id']]
                    );

                    if ($account) {
                        $prevBalance = $account['current_balance'];
                        $newBalance  = $adjustType === 'credit'
                            ? max(0, $prevBalance - $adjustment)
                            : $prevBalance + $adjustment;

                        DB::run('UPDATE credit_accounts SET current_balance = ? WHERE id = ?', [$newBalance, $account['id']]);
                        DB::run(
                            'INSERT INTO transactions (credit_account_id, type, amount, balance_before, balance_after, reference_type, reference_id, description, created_by)
                             VALUES (?, ?, ?, ?, ?, "dispute", ?, ?, ?)',
                            [$account['id'], $adjustType, $adjustment, $prevBalance, $newBalance, $disputeId,
                             "Dispute {$dispute['dispute_ref']} resolution adjustment", $user['id']]
                        );
                    }
                }
            }

            // Restore order status if it was disputed
            if ($dispute['order_id']) {
                DB::run(
                    'UPDATE orders SET status = "delivered" WHERE id = ? AND status = "disputed"',
                    [$dispute['order_id']]
                );
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollback();
            Response::error('Resolution failed: ' . $e->getMessage(), 500);
        }

        Helper::notify($dispute['raised_by'], 'DISPUTE_RESOLVED', 'Dispute Resolved',
            "Dispute {$dispute['dispute_ref']} has been resolved by admin.",
            ['dispute_id' => $disputeId]
        );
        Helper::notify($dispute['against_user'], 'DISPUTE_RESOLVED', 'Dispute Resolved',
            "Dispute {$dispute['dispute_ref']} has been resolved by admin.",
            ['dispute_id' => $disputeId]
        );

        Response::success(null, 'Dispute resolved');
    }

    /**
     * GET /disputes
     */
    public function index(array $params): void
    {
        $user = Auth::guard();
        ['page' => $page, 'perPage' => $perPage] = Helper::paginationParams();
        $status = Request::query('status', '');

        if ($user['role'] === 'admin') {
            $sql   = 'SELECT d.*, ru.name AS raised_by_name, au.name AS against_user_name
                      FROM disputes d
                      JOIN users ru ON ru.id = d.raised_by
                      JOIN users au ON au.id = d.against_user
                      WHERE 1=1';
            $binds = [];
        } else {
            $sql   = 'SELECT d.*, ru.name AS raised_by_name, au.name AS against_user_name
                      FROM disputes d
                      JOIN users ru ON ru.id = d.raised_by
                      JOIN users au ON au.id = d.against_user
                      WHERE (d.raised_by = ? OR d.against_user = ?)';
            $binds = [$user['id'], $user['id']];
        }

        if ($status) { $sql .= ' AND d.status = ?'; $binds[] = $status; }
        $sql .= ' ORDER BY d.created_at DESC';

        Response::paginated(DB::paginate($sql, $binds, $page, $perPage));
    }

    /**
     * GET /disputes/{id}
     */
    public function show(array $params): void
    {
        $user      = Auth::guard();
        $disputeId = Helper::routeId($params);

        $dispute = DB::row('SELECT * FROM disputes WHERE id = ?', [$disputeId]);
        if (!$dispute) Response::notFound('Dispute not found');

        if ($user['role'] !== 'admin' && $dispute['raised_by'] != $user['id'] && $dispute['against_user'] != $user['id']) {
            Response::forbidden('Access denied');
        }

        $dispute['responses'] = DB::all(
            'SELECT dr.*, u.name AS responder_name, u.role AS responder_role
             FROM dispute_responses dr
             JOIN users u ON u.id = dr.user_id
             WHERE dr.dispute_id = ?
             ORDER BY dr.created_at ASC',
            [$disputeId]
        );

        Response::success($dispute);
    }
}
