<?php
// ================================================================
// CREDPAL — Orders Controller
// ================================================================

class OrdersController
{
    /**
     * POST /orders
     * Retailer places a credit order
     */
    public function create(array $params): void
    {
        $user   = Auth::guard(['retailer']);
        $errors = Request::validate([
            'supplier_id' => 'required|integer',
            'items'       => 'required',
            'due_date'    => 'required',
        ]);
        if ($errors) Response::validationError($errors);

        $body       = Request::body();
        $supplierId = (int) $body['supplier_id'];
        $items      = $body['items'] ?? [];

        if (empty($items) || !is_array($items)) {
            Response::error('Order must contain at least one item', 400);
        }

        // Verify supplier-retailer relationship is active
        $rel = DB::row(
            'SELECT * FROM supplier_retailer WHERE supplier_id = ? AND retailer_id = ? AND status = "active"',
            [$supplierId, $user['id']]
        );
        if (!$rel) Response::forbidden('You are not linked with this supplier or relationship is not active');

        // Get credit account
        $account = DB::row(
            'SELECT * FROM credit_accounts WHERE supplier_id = ? AND buyer_id = ?',
            [$supplierId, $user['id']]
        );
        if (!$account) Response::error('Credit account not found', 500);
        if ($account['status'] === 'frozen') Response::error('Your credit account with this supplier is frozen', 403);

        // Validate and price items
        $orderItems = [];
        $subtotal   = 0.00;

        foreach ($items as $item) {
            $productId = (int)($item['product_id'] ?? 0);
            $qty       = (int)($item['qty'] ?? 0);

            if ($productId <= 0 || $qty <= 0) {
                Response::error("Invalid product_id or qty in items", 400);
            }

            $product = DB::row(
                'SELECT * FROM products WHERE id = ? AND supplier_id = ? AND status = "active"',
                [$productId, $supplierId]
            );
            if (!$product) Response::error("Product ID $productId not found or not available from this supplier", 404);

            if ($product['stock_qty'] < $qty) {
                Response::error("Insufficient stock for product: {$product['name']} (available: {$product['stock_qty']})", 400);
            }

            $lineTotal    = $product['credit_price'] * $qty;
            $subtotal    += $lineTotal;
            $orderItems[] = [
                'product_id'   => $productId,
                'product_name' => $product['name'],
                'unit'         => $product['unit'],
                'qty'          => $qty,
                'unit_price'   => $product['credit_price'],
                'line_total'   => $lineTotal,
            ];
        }

        $creditFee   = round($subtotal * DEFAULT_CREDIT_FEE_PCT / 100, 2);
        $totalAmount = $subtotal + $creditFee;

        // Check credit limit
        $newBalance = $account['current_balance'] + $totalAmount;
        if ($account['credit_limit'] > 0 && $newBalance > $account['credit_limit']) {
            Response::error(
                sprintf(
                    'Credit limit exceeded. Current balance: ₦%s, Order amount: ₦%s, Limit: ₦%s',
                    number_format($account['current_balance'], 2),
                    number_format($totalAmount, 2),
                    number_format($account['credit_limit'], 2)
                ),
                400
            );
        }

        DB::begin();
        try {
            $orderRef = Helper::orderRef();
            $dueDate  = $body['due_date'];

            $orderId = DB::insert(
                'INSERT INTO orders (order_ref, buyer_id, supplier_id, subtotal, credit_fee, total_amount, due_date, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $orderRef,
                    $user['id'],
                    $supplierId,
                    $subtotal,
                    $creditFee,
                    $totalAmount,
                    $dueDate,
                    trim($body['notes'] ?? ''),
                ]
            );

            foreach ($orderItems as $oi) {
                DB::run(
                    'INSERT INTO order_items (order_id, product_id, product_name, unit, qty, unit_price, line_total)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$orderId, $oi['product_id'], $oi['product_name'], $oi['unit'], $oi['qty'], $oi['unit_price'], $oi['line_total']]
                );
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollback();
            Response::error('Failed to create order: ' . $e->getMessage(), 500);
        }

        // Notify supplier
        Helper::notify(
            $supplierId,
            'ORDER_PLACED',
            'New Credit Order',
            ($user['business_name'] ?: $user['name']) . " placed order {$orderRef} for ₦" . number_format($totalAmount, 2),
            ['order_id' => $orderId, 'order_ref' => $orderRef]
        );

        $order = $this->fullOrder($orderId);
        Response::created($order, 'Order placed successfully');
    }

    /**
     * GET /orders
     * List orders for the current user
     */
    public function index(array $params): void
    {
        $user = Auth::guard();
        ['page' => $page, 'perPage' => $perPage] = Helper::paginationParams();

        $status     = Request::query('status', '');
        $supplierId = (int) Request::query('supplier_id', 0);
        $buyerId    = (int) Request::query('buyer_id', 0);

        if ($user['role'] === 'wholesaler') {
            $sql   = 'SELECT o.*, u.name AS buyer_name, u.business_name AS buyer_business
                      FROM orders o JOIN users u ON u.id = o.buyer_id
                      WHERE o.supplier_id = ?';
            $binds = [$user['id']];
            if ($buyerId) { $sql .= ' AND o.buyer_id = ?'; $binds[] = $buyerId; }
        } elseif ($user['role'] === 'retailer') {
            $sql   = 'SELECT o.*, u.name AS supplier_name, u.business_name AS supplier_business
                      FROM orders o JOIN users u ON u.id = o.supplier_id
                      WHERE o.buyer_id = ?';
            $binds = [$user['id']];
            if ($supplierId) { $sql .= ' AND o.supplier_id = ?'; $binds[] = $supplierId; }
        } else {
            // Admin
            $sql   = 'SELECT o.*, b.name AS buyer_name, b.business_name AS buyer_business,
                             s.name AS supplier_name, s.business_name AS supplier_business
                      FROM orders o
                      JOIN users b ON b.id = o.buyer_id
                      JOIN users s ON s.id = o.supplier_id
                      WHERE 1=1';
            $binds = [];
            if ($buyerId)    { $sql .= ' AND o.buyer_id = ?';    $binds[] = $buyerId; }
            if ($supplierId) { $sql .= ' AND o.supplier_id = ?'; $binds[] = $supplierId; }
        }

        if ($status) { $sql .= ' AND o.status = ?'; $binds[] = $status; }

        $sql .= ' ORDER BY o.created_at DESC';
        Response::paginated(DB::paginate($sql, $binds, $page, $perPage));
    }

    /**
     * GET /orders/{id}
     */
    public function show(array $params): void
    {
        $user    = Auth::guard();
        $orderId = Helper::routeId($params);
        $order   = $this->fullOrder($orderId);
        if (!$order) Response::notFound('Order not found');

        // Access check
        $this->assertAccess($user, $order);

        Response::success($order);
    }

    /**
     * PATCH /orders/{id}/confirm
     * Supplier confirms the order (ready to dispatch)
     */
    public function confirm(array $params): void
    {
        $user    = Auth::guard(['wholesaler']);
        $orderId = Helper::routeId($params);
        $order   = DB::row('SELECT * FROM orders WHERE id = ? AND supplier_id = ?', [$orderId, $user['id']]);
        if (!$order) Response::notFound('Order not found');
        if ($order['status'] !== 'pending') Response::error("Order is already {$order['status']}", 400);

        DB::run('UPDATE orders SET status = "confirmed" WHERE id = ?', [$orderId]);

        Helper::notify($order['buyer_id'], 'ORDER_CONFIRMED', 'Order Confirmed',
            "Order {$order['order_ref']} has been confirmed by the supplier.",
            ['order_id' => $orderId]
        );
        Response::success(null, 'Order confirmed');
    }

    /**
     * PATCH /orders/{id}/dispatch
     * Supplier marks as dispatched and generates delivery OTP
     */
    public function dispatch(array $params): void
    {
        $user    = Auth::guard(['wholesaler']);
        $orderId = Helper::routeId($params);
        $order   = DB::row('SELECT * FROM orders WHERE id = ? AND supplier_id = ?', [$orderId, $user['id']]);
        if (!$order) Response::notFound('Order not found');
        if ($order['status'] !== 'confirmed') Response::error('Order must be confirmed before dispatching', 400);

        // Generate delivery OTP for buyer to confirm receipt
        $otp = Helper::generateOTP($order['buyer_id'], 'delivery_confirm', (string)$orderId);

        DB::run(
            'UPDATE orders SET status = "dispatched", dispatch_notes = ?, delivery_otp = ? WHERE id = ?',
            [trim(Request::input('dispatch_notes', '')), $otp, $orderId]
        );

        // In production, send OTP via SMS. For MVP, return it in the response for testing.
        Helper::notify($order['buyer_id'], 'ORDER_DISPATCHED', 'Order Dispatched',
            "Order {$order['order_ref']} is on its way! Use OTP to confirm receipt.",
            ['order_id' => $orderId, 'otp' => $otp]
        );

        Response::success(['otp' => $otp, 'message' => 'OTP generated for delivery confirmation (In production this goes via SMS)']);
    }

    /**
     * PATCH /orders/{id}/deliver
     * Buyer confirms receipt with OTP → triggers debt creation
     */
    public function confirmDelivery(array $params): void
    {
        $user    = Auth::guard(['retailer']);
        $orderId = Helper::routeId($params);
        $errors  = Request::validate(['otp' => 'required|min:6|max:6']);
        if ($errors) Response::validationError($errors);

        $order = DB::row('SELECT * FROM orders WHERE id = ? AND buyer_id = ?', [$orderId, $user['id']]);
        if (!$order) Response::notFound('Order not found');
        if ($order['status'] !== 'dispatched') Response::error('Order is not in dispatched state', 400);

        $otp = Request::input('otp');
        if (!Helper::verifyOTP($user['id'], $otp, 'delivery_confirm', (string)$orderId)) {
            Response::error('Invalid or expired OTP', 400);
        }

        DB::begin();
        try {
            // Mark order delivered
            DB::run('UPDATE orders SET status = "delivered" WHERE id = ?', [$orderId]);

            // Get credit account
            $account = DB::row(
                'SELECT * FROM credit_accounts WHERE supplier_id = ? AND buyer_id = ?',
                [$order['supplier_id'], $user['id']]
            );

            $prevBalance = $account['current_balance'];
            $newBalance  = $prevBalance + $order['total_amount'];

            // Update credit account
            DB::run(
                'UPDATE credit_accounts
                 SET current_balance = ?,
                     total_orders = total_orders + 1,
                     last_order_at = NOW()
                 WHERE id = ?',
                [$newBalance, $account['id']]
            );

            // Ledger entry (DEBIT — buyer owes more)
            DB::run(
                'INSERT INTO transactions (credit_account_id, type, amount, balance_before, balance_after, reference_type, reference_id, description, created_by)
                 VALUES (?, "debit", ?, ?, ?, "order", ?, ?, ?)',
                [
                    $account['id'],
                    $order['total_amount'],
                    $prevBalance,
                    $newBalance,
                    $orderId,
                    "Order {$order['order_ref']} delivered and confirmed",
                    $user['id'],
                ]
            );

            // Reduce stock for each item
            $orderItems = DB::all('SELECT * FROM order_items WHERE order_id = ?', [$orderId]);
            foreach ($orderItems as $item) {
                DB::run(
                    'UPDATE products SET stock_qty = GREATEST(0, stock_qty - ?) WHERE id = ?',
                    [$item['qty'], $item['product_id']]
                );
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollback();
            Response::error('Delivery confirmation failed: ' . $e->getMessage(), 500);
        }

        // Notify supplier
        Helper::notify($order['supplier_id'], 'ORDER_DELIVERED', 'Order Delivered',
            ($user['business_name'] ?: $user['name']) . " confirmed receipt of order {$order['order_ref']}. ₦" . number_format($order['total_amount'], 2) . " added to their credit account.",
            ['order_id' => $orderId]
        );

        Helper::recalculateTrustScore($user['id']);

        $full = $this->fullOrder($orderId);
        Response::success($full, 'Delivery confirmed. Debt has been recorded.');
    }

    /**
     * PATCH /orders/{id}/cancel
     * Buyer or supplier can cancel a pending order
     */
    public function cancel(array $params): void
    {
        $user    = Auth::guard(['wholesaler', 'retailer']);
        $orderId = Helper::routeId($params);

        $order = DB::row('SELECT * FROM orders WHERE id = ?', [$orderId]);
        if (!$order) Response::notFound('Order not found');

        $this->assertAccess($user, $order);

        if (!in_array($order['status'], ['pending', 'confirmed'])) {
            Response::error("Cannot cancel an order that is already {$order['status']}", 400);
        }

        DB::run('UPDATE orders SET status = "cancelled" WHERE id = ?', [$orderId]);

        $otherParty = $user['role'] === 'wholesaler' ? $order['buyer_id'] : $order['supplier_id'];
        Helper::notify($otherParty, 'ORDER_CANCELLED', 'Order Cancelled',
            "Order {$order['order_ref']} has been cancelled.",
            ['order_id' => $orderId]
        );

        Response::success(null, 'Order cancelled');
    }

    // ---- Private Helpers ----

    private function fullOrder(int $orderId): ?array
    {
        $order = DB::row(
            'SELECT o.*,
                    b.name AS buyer_name, b.business_name AS buyer_business, b.phone AS buyer_phone,
                    s.name AS supplier_name, s.business_name AS supplier_business
             FROM orders o
             JOIN users b ON b.id = o.buyer_id
             JOIN users s ON s.id = o.supplier_id
             WHERE o.id = ?',
            [$orderId]
        );

        if (!$order) return null;

        $order['items'] = DB::all('SELECT * FROM order_items WHERE order_id = ?', [$orderId]);
        return $order;
    }

    private function assertAccess(array $user, array $order): void
    {
        if ($user['role'] === 'admin') return;
        if ($user['role'] === 'wholesaler' && $order['supplier_id'] != $user['id']) {
            Response::forbidden('Access denied');
        }
        if ($user['role'] === 'retailer' && $order['buyer_id'] != $user['id']) {
            Response::forbidden('Access denied');
        }
    }
}
