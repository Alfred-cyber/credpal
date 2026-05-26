<?php
// ================================================================
// CREDPAL — Payments Controller
// ================================================================

class PaymentsController
{
    /**
     * POST /payments
     * Retailer submits a payment
     */
    public function create(array $params): void
    {
        $user   = Auth::guard(['retailer']);
        $errors = Request::validate([
            'supplier_id'      => 'required|integer',
            'amount'           => 'required|numeric',
            'method'           => 'required|in:cash,bank_transfer,pos,mobile_money',
            'reference_number' => 'max:100',
        ]);
        if ($errors) Response::validationError($errors);

        $body       = Request::body();
        $supplierId = (int) $body['supplier_id'];
        $amount     = (float) $body['amount'];

        if ($amount <= 0) Response::error('Payment amount must be greater than zero', 400);

        $account = DB::row(
            'SELECT * FROM credit_accounts WHERE supplier_id = ? AND buyer_id = ?',
            [$supplierId, $user['id']]
        );
        if (!$account) Response::notFound('Credit account not found');

        if ($account['current_balance'] <= 0) {
            Response::error('You have no outstanding balance with this supplier', 400);
        }

        if ($amount > $account['current_balance']) {
            Response::error(
                'Payment amount ₦' . number_format($amount, 2) .
                ' exceeds outstanding balance ₦' . number_format($account['current_balance'], 2),
                400
            );
        }

        $paymentRef = Helper::paymentRef();

        $paymentId = DB::insert(
            'INSERT INTO payments (payment_ref, credit_account_id, buyer_id, supplier_id, amount, method, reference_number, buyer_note, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, "pending")',
            [
                $paymentRef,
                $account['id'],
                $user['id'],
                $supplierId,
                $amount,
                $body['method'],
                trim($body['reference_number'] ?? ''),
                trim($body['buyer_note']       ?? ''),
            ]
        );

        // Handle optional proof image
        $file = Request::file('proof_image');
        if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
            $fileErrors = [];
            $path = Helper::uploadFile($file, 'payments', $fileErrors);
            if ($fileErrors) Response::error('Proof upload failed: ' . implode(', ', $fileErrors), 400);
            DB::run('UPDATE payments SET proof_image = ? WHERE id = ?', [$path, $paymentId]);
        }

        Helper::notify($supplierId, 'PAYMENT_SUBMITTED', 'Payment Submitted',
            ($user['business_name'] ?: $user['name']) . " submitted a payment of ₦" . number_format($amount, 2) . " via {$body['method']}. Please confirm.",
            ['payment_id' => $paymentId, 'payment_ref' => $paymentRef]
        );

        $payment = DB::row('SELECT * FROM payments WHERE id = ?', [$paymentId]);
        Response::created($payment, 'Payment submitted. Awaiting supplier confirmation.');
    }

    /**
     * PATCH /payments/{id}/confirm
     * Supplier confirms a payment
     */
    public function confirm(array $params): void
    {
        $user      = Auth::guard(['wholesaler']);
        $paymentId = Helper::routeId($params);

        $payment = DB::row('SELECT * FROM payments WHERE id = ? AND supplier_id = ?', [$paymentId, $user['id']]);
        if (!$payment) Response::notFound('Payment not found');
        if ($payment['status'] !== 'pending') Response::error("Payment is already {$payment['status']}", 400);

        DB::begin();
        try {
            DB::run(
                'UPDATE payments SET status = "confirmed", supplier_note = ?, confirmed_at = NOW() WHERE id = ?',
                [trim(Request::input('supplier_note', '')), $paymentId]
            );

            $account     = DB::row('SELECT * FROM credit_accounts WHERE id = ?', [$payment['credit_account_id']]);
            $prevBalance = $account['current_balance'];
            $newBalance  = max(0, $prevBalance - $payment['amount']);

            DB::run(
                'UPDATE credit_accounts
                 SET current_balance = ?,
                     total_paid = total_paid + ?,
                     last_payment_at = NOW()
                 WHERE id = ?',
                [$newBalance, $payment['amount'], $account['id']]
            );

            // Check and update overdue
            if ($newBalance == 0) {
                DB::run('UPDATE credit_accounts SET overdue_amount = 0 WHERE id = ?', [$account['id']]);
            } elseif ($account['overdue_amount'] > 0) {
                $newOverdue = max(0, $account['overdue_amount'] - $payment['amount']);
                DB::run('UPDATE credit_accounts SET overdue_amount = ? WHERE id = ?', [$newOverdue, $account['id']]);
            }

            // Ledger entry (CREDIT — buyer owes less)
            DB::run(
                'INSERT INTO transactions (credit_account_id, type, amount, balance_before, balance_after, reference_type, reference_id, description, created_by)
                 VALUES (?, "credit", ?, ?, ?, "payment", ?, ?, ?)',
                [
                    $account['id'],
                    $payment['amount'],
                    $prevBalance,
                    $newBalance,
                    $paymentId,
                    "Payment {$payment['payment_ref']} confirmed",
                    $user['id'],
                ]
            );

            DB::commit();
        } catch (\Exception $e) {
            DB::rollback();
            Response::error('Payment confirmation failed: ' . $e->getMessage(), 500);
        }

        Helper::notify($payment['buyer_id'], 'PAYMENT_CONFIRMED', 'Payment Confirmed',
            "Your payment of ₦" . number_format($payment['amount'], 2) . " ({$payment['payment_ref']}) has been confirmed.",
            ['payment_id' => $paymentId]
        );

        Helper::recalculateTrustScore($payment['buyer_id']);
        Response::success(null, 'Payment confirmed. Credit account updated.');
    }

    /**
     * PATCH /payments/{id}/reject
     * Supplier rejects a payment
     */
    public function reject(array $params): void
    {
        $user      = Auth::guard(['wholesaler']);
        $paymentId = Helper::routeId($params);

        $payment = DB::row('SELECT * FROM payments WHERE id = ? AND supplier_id = ?', [$paymentId, $user['id']]);
        if (!$payment) Response::notFound('Payment not found');
        if ($payment['status'] !== 'pending') Response::error("Payment is already {$payment['status']}", 400);

        $reason = trim(Request::input('reason', ''));
        if (empty($reason)) Response::error('Please provide a rejection reason', 400);

        DB::run(
            'UPDATE payments SET status = "rejected", supplier_note = ? WHERE id = ?',
            [$reason, $paymentId]
        );

        Helper::notify($payment['buyer_id'], 'PAYMENT_REJECTED', 'Payment Rejected',
            "Your payment of ₦" . number_format($payment['amount'], 2) . " was rejected. Reason: $reason",
            ['payment_id' => $paymentId]
        );

        Response::success(null, 'Payment rejected');
    }

    /**
     * GET /payments
     * List payments for current user
     */
    public function index(array $params): void
    {
        $user = Auth::guard();
        ['page' => $page, 'perPage' => $perPage] = Helper::paginationParams();
        $status = Request::query('status', '');

        if ($user['role'] === 'wholesaler') {
            $sql   = 'SELECT p.*, u.name AS buyer_name, u.business_name AS buyer_business
                      FROM payments p JOIN users u ON u.id = p.buyer_id
                      WHERE p.supplier_id = ?';
            $binds = [$user['id']];
        } elseif ($user['role'] === 'retailer') {
            $sql   = 'SELECT p.*, u.name AS supplier_name, u.business_name AS supplier_business
                      FROM payments p JOIN users u ON u.id = p.supplier_id
                      WHERE p.buyer_id = ?';
            $binds = [$user['id']];
        } else {
            $sql   = 'SELECT p.*, b.name AS buyer_name, s.name AS supplier_name
                      FROM payments p
                      JOIN users b ON b.id = p.buyer_id
                      JOIN users s ON s.id = p.supplier_id
                      WHERE 1=1';
            $binds = [];
        }

        if ($status) { $sql .= ' AND p.status = ?'; $binds[] = $status; }
        $sql .= ' ORDER BY p.created_at DESC';

        Response::paginated(DB::paginate($sql, $binds, $page, $perPage));
    }

    /**
     * GET /payments/{id}
     */
    public function show(array $params): void
    {
        $user      = Auth::guard();
        $paymentId = Helper::routeId($params);

        $payment = DB::row(
            'SELECT p.*,
                    b.name AS buyer_name, b.business_name AS buyer_business,
                    s.name AS supplier_name, s.business_name AS supplier_business
             FROM payments p
             JOIN users b ON b.id = p.buyer_id
             JOIN users s ON s.id = p.supplier_id
             WHERE p.id = ?',
            [$paymentId]
        );
        if (!$payment) Response::notFound('Payment not found');

        if ($user['role'] === 'wholesaler' && $payment['supplier_id'] != $user['id']) Response::forbidden('Access denied');
        if ($user['role'] === 'retailer'   && $payment['buyer_id']    != $user['id']) Response::forbidden('Access denied');

        Response::success($payment);
    }
}
