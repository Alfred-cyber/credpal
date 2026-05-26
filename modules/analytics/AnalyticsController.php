<?php
// ================================================================
// CREDPAL — Analytics Controller
// ================================================================

class AnalyticsController
{
    /**
     * GET /analytics/dashboard
     * Role-aware dashboard
     */
    public function dashboard(array $params): void
    {
        $user = Auth::guard();

        match ($user['role']) {
            'wholesaler' => $this->supplierDashboard($user),
            'retailer'   => $this->retailerDashboard($user),
            'admin'      => $this->adminDashboard(),
        };
    }

    // ================================================================
    // SUPPLIER DASHBOARD
    // ================================================================
    private function supplierDashboard(array $user): void
    {
        $uid = $user['id'];

        // Total receivables
        $totalReceivables = DB::val(
            'SELECT COALESCE(SUM(current_balance), 0) FROM credit_accounts WHERE supplier_id = ?', [$uid]
        );

        // Overdue
        $totalOverdue = DB::val(
            'SELECT COALESCE(SUM(overdue_amount), 0) FROM credit_accounts WHERE supplier_id = ?', [$uid]
        );

        // Active retailers
        $activeRetailers = DB::val(
            'SELECT COUNT(*) FROM supplier_retailer WHERE supplier_id = ? AND status = "active"', [$uid]
        );

        // Orders this month
        $ordersThisMonth = DB::val(
            'SELECT COUNT(*) FROM orders WHERE supplier_id = ? AND MONTH(created_at) = MONTH(NOW()) AND YEAR(created_at) = YEAR(NOW())', [$uid]
        );

        // Revenue this month (delivered orders)
        $revenueThisMonth = DB::val(
            'SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE supplier_id = ? AND status = "delivered"
             AND MONTH(created_at) = MONTH(NOW()) AND YEAR(created_at) = YEAR(NOW())', [$uid]
        );

        // Pending payments awaiting confirmation
        $pendingPayments = DB::val(
            'SELECT COUNT(*) FROM payments WHERE supplier_id = ? AND status = "pending"', [$uid]
        );

        // Top 5 buyers by balance
        $topBuyers = DB::all(
            'SELECT ca.current_balance, ca.overdue_amount,
                    u.id, u.name, u.business_name, u.trust_score
             FROM credit_accounts ca
             JOIN users u ON u.id = ca.buyer_id
             WHERE ca.supplier_id = ? AND ca.current_balance > 0
             ORDER BY ca.current_balance DESC LIMIT 5',
            [$uid]
        );

        // At-risk buyers (trust_score < 4 or overdue > 0)
        $atRiskBuyers = DB::all(
            'SELECT ca.current_balance, ca.overdue_amount,
                    u.id, u.name, u.business_name, u.trust_score
             FROM credit_accounts ca
             JOIN users u ON u.id = ca.buyer_id
             WHERE ca.supplier_id = ?
             AND (u.trust_score < 4 OR ca.overdue_amount > 0)
             ORDER BY ca.overdue_amount DESC LIMIT 10',
            [$uid]
        );

        // Monthly cash flow (last 6 months)
        $cashFlow = DB::all(
            'SELECT DATE_FORMAT(created_at, "%Y-%m") AS month,
                    COALESCE(SUM(CASE WHEN type = "credit" THEN amount ELSE 0 END), 0) AS payments_received,
                    COALESCE(SUM(CASE WHEN type = "debit"  THEN amount ELSE 0 END), 0) AS credit_extended
             FROM transactions t
             JOIN credit_accounts ca ON ca.id = t.credit_account_id
             WHERE ca.supplier_id = ?
             AND t.created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
             GROUP BY month ORDER BY month ASC',
            [$uid]
        );

        // Overdue aging
        $agingReport = DB::all(
            'SELECT u.name, u.business_name, ca.current_balance, ca.overdue_amount,
                    DATEDIFF(NOW(), ca.last_order_at) AS days_since_last_order
             FROM credit_accounts ca
             JOIN users u ON u.id = ca.buyer_id
             WHERE ca.supplier_id = ? AND ca.current_balance > 0
             ORDER BY ca.overdue_amount DESC',
            [$uid]
        );

        // Pending orders
        $pendingOrders = DB::val(
            'SELECT COUNT(*) FROM orders WHERE supplier_id = ? AND status IN ("pending", "confirmed")', [$uid]
        );

        // Active disputes
        $openDisputes = DB::val(
            'SELECT COUNT(*) FROM disputes
             WHERE (raised_by = ? OR against_user = ?) AND status IN ("open","responded")',
            [$uid, $uid]
        );

        Response::success([
            'summary' => [
                'total_receivables'    => (float) $totalReceivables,
                'total_overdue'        => (float) $totalOverdue,
                'active_retailers'     => (int)   $activeRetailers,
                'orders_this_month'    => (int)   $ordersThisMonth,
                'revenue_this_month'   => (float) $revenueThisMonth,
                'pending_payments'     => (int)   $pendingPayments,
                'pending_orders'       => (int)   $pendingOrders,
                'open_disputes'        => (int)   $openDisputes,
            ],
            'top_buyers'    => $topBuyers,
            'at_risk_buyers'=> $atRiskBuyers,
            'cash_flow'     => $cashFlow,
            'aging_report'  => $agingReport,
        ]);
    }

    // ================================================================
    // RETAILER DASHBOARD
    // ================================================================
    private function retailerDashboard(array $user): void
    {
        $uid = $user['id'];

        // Total outstanding across all suppliers
        $totalDebt = DB::val(
            'SELECT COALESCE(SUM(current_balance), 0) FROM credit_accounts WHERE buyer_id = ?', [$uid]
        );

        // Total overdue
        $totalOverdue = DB::val(
            'SELECT COALESCE(SUM(overdue_amount), 0) FROM credit_accounts WHERE buyer_id = ?', [$uid]
        );

        // Linked suppliers
        $supplierCount = DB::val(
            'SELECT COUNT(*) FROM supplier_retailer WHERE retailer_id = ? AND status = "active"', [$uid]
        );

        // Orders this month
        $ordersThisMonth = DB::val(
            'SELECT COUNT(*) FROM orders WHERE buyer_id = ? AND MONTH(created_at) = MONTH(NOW()) AND YEAR(created_at) = YEAR(NOW())', [$uid]
        );

        // Total spend this month
        $spendThisMonth = DB::val(
            'SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE buyer_id = ? AND status = "delivered"
             AND MONTH(created_at) = MONTH(NOW()) AND YEAR(created_at) = YEAR(NOW())', [$uid]
        );

        // Pending payments I submitted
        $pendingPayments = DB::val(
            'SELECT COUNT(*) FROM payments WHERE buyer_id = ? AND status = "pending"', [$uid]
        );

        // Debt per supplier
        $debtBySupplier = DB::all(
            'SELECT ca.current_balance, ca.credit_limit, ca.overdue_amount,
                    u.id, u.name, u.business_name
             FROM credit_accounts ca
             JOIN users u ON u.id = ca.supplier_id
             WHERE ca.buyer_id = ? AND ca.current_balance > 0
             ORDER BY ca.current_balance DESC',
            [$uid]
        );

        // Monthly spending (last 6 months)
        $spendingTrend = DB::all(
            'SELECT DATE_FORMAT(o.created_at, "%Y-%m") AS month,
                    COUNT(*) AS order_count,
                    COALESCE(SUM(o.total_amount), 0) AS total_spend
             FROM orders o
             WHERE o.buyer_id = ? AND o.status = "delivered"
             AND o.created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
             GROUP BY month ORDER BY month ASC',
            [$uid]
        );

        // Most purchased products
        $topProducts = DB::all(
            'SELECT oi.product_name, SUM(oi.qty) AS total_qty, SUM(oi.line_total) AS total_spend
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             WHERE o.buyer_id = ? AND o.status = "delivered"
             GROUP BY oi.product_name
             ORDER BY total_spend DESC LIMIT 5',
            [$uid]
        );

        // Payment on-time rate (simple heuristic)
        $totalPaid   = DB::val('SELECT COUNT(*) FROM payments WHERE buyer_id = ? AND status = "confirmed"', [$uid]);
        $openDisputes= DB::val('SELECT COUNT(*) FROM disputes WHERE (raised_by = ? OR against_user = ?) AND status IN ("open","responded")', [$uid, $uid]);

        Response::success([
            'summary' => [
                'total_debt'         => (float) $totalDebt,
                'total_overdue'      => (float) $totalOverdue,
                'supplier_count'     => (int)   $supplierCount,
                'orders_this_month'  => (int)   $ordersThisMonth,
                'spend_this_month'   => (float) $spendThisMonth,
                'pending_payments'   => (int)   $pendingPayments,
                'trust_score'        => (float) $user['trust_score'],
                'open_disputes'      => (int)   $openDisputes,
            ],
            'debt_by_supplier' => $debtBySupplier,
            'spending_trend'   => $spendingTrend,
            'top_products'     => $topProducts,
        ]);
    }

    // ================================================================
    // ADMIN DASHBOARD
    // ================================================================
    private function adminDashboard(): void
    {
        // Platform-wide stats
        $totalUsers       = DB::val('SELECT COUNT(*) FROM users WHERE status != "deleted"');
        $totalWholesalers = DB::val('SELECT COUNT(*) FROM users WHERE role = "wholesaler" AND status = "active"');
        $totalRetailers   = DB::val('SELECT COUNT(*) FROM users WHERE role = "retailer"  AND status = "active"');
        $totalOrders      = DB::val('SELECT COUNT(*) FROM orders');
        $totalVolume      = DB::val('SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE status = "delivered"');
        $totalReceivables = DB::val('SELECT COALESCE(SUM(current_balance), 0) FROM credit_accounts');
        $openDisputes     = DB::val('SELECT COUNT(*) FROM disputes WHERE status IN ("open","responded")');
        $pendingKYC       = DB::val('SELECT COUNT(*) FROM users WHERE kyc_status = "pending"');

        // Monthly transaction volume (last 6 months)
        $monthlyVolume = DB::all(
            'SELECT DATE_FORMAT(created_at, "%Y-%m") AS month,
                    COUNT(*) AS order_count,
                    COALESCE(SUM(total_amount), 0) AS volume
             FROM orders WHERE status = "delivered"
             AND created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
             GROUP BY month ORDER BY month ASC'
        );

        // Dispute rate
        $totalDelivered = DB::val('SELECT COUNT(*) FROM orders WHERE status = "delivered"');
        $disputeRate = $totalDelivered > 0
            ? round(DB::val('SELECT COUNT(*) FROM disputes') / $totalDelivered * 100, 2)
            : 0;

        // New users this month
        $newUsersThisMonth = DB::val(
            'SELECT COUNT(*) FROM users WHERE MONTH(created_at) = MONTH(NOW()) AND YEAR(created_at) = YEAR(NOW())'
        );

        // Active pairs this month
        $activePairs = DB::val(
            'SELECT COUNT(DISTINCT supplier_id, buyer_id) FROM orders
             WHERE MONTH(created_at) = MONTH(NOW()) AND YEAR(created_at) = YEAR(NOW())'
        );

        Response::success([
            'summary' => [
                'total_users'          => (int)   $totalUsers,
                'total_wholesalers'    => (int)   $totalWholesalers,
                'total_retailers'      => (int)   $totalRetailers,
                'total_orders'         => (int)   $totalOrders,
                'total_volume'         => (float) $totalVolume,
                'total_receivables'    => (float) $totalReceivables,
                'open_disputes'        => (int)   $openDisputes,
                'pending_kyc'          => (int)   $pendingKYC,
                'dispute_rate_pct'     => (float) $disputeRate,
                'new_users_this_month' => (int)   $newUsersThisMonth,
                'active_pairs_this_month' => (int)$activePairs,
            ],
            'monthly_volume' => $monthlyVolume,
        ]);
    }

    /**
     * GET /analytics/credit-book
     * Supplier's full credit book export
     */
    public function creditBook(array $params): void
    {
        $user = Auth::guard(['wholesaler']);

        $creditBook = DB::all(
            'SELECT ca.id AS account_id,
                    ca.current_balance, ca.credit_limit, ca.overdue_amount,
                    ca.total_orders, ca.total_paid, ca.last_order_at, ca.last_payment_at,
                    u.id AS buyer_id, u.name AS buyer_name, u.business_name,
                    u.phone, u.state, u.lga, u.trust_score
             FROM credit_accounts ca
             JOIN users u ON u.id = ca.buyer_id
             WHERE ca.supplier_id = ?
             ORDER BY ca.current_balance DESC',
            [$user['id']]
        );

        Response::success($creditBook);
    }

    /**
     * GET /analytics/overdue
     * Supplier — overdue accounts with aging buckets
     */
    public function overdueReport(array $params): void
    {
        $user = Auth::guard(['wholesaler']);

        $rows = DB::all(
            'SELECT ca.current_balance, ca.overdue_amount, ca.last_payment_at,
                    u.name, u.business_name, u.phone, u.trust_score,
                    DATEDIFF(NOW(), o.due_date) AS days_overdue,
                    o.order_ref, o.total_amount, o.due_date
             FROM credit_accounts ca
             JOIN users u ON u.id = ca.buyer_id
             LEFT JOIN orders o ON o.supplier_id = ca.supplier_id AND o.buyer_id = ca.buyer_id
                    AND o.status = "delivered" AND o.due_date < CURDATE()
             WHERE ca.supplier_id = ? AND ca.overdue_amount > 0
             ORDER BY days_overdue DESC',
            [$user['id']]
        );

        // Bucket them
        $buckets = ['1_30' => [], '31_60' => [], '61_90' => [], '90_plus' => []];
        foreach ($rows as $row) {
            $days = (int) $row['days_overdue'];
            if ($days <= 30)      $buckets['1_30'][]   = $row;
            elseif ($days <= 60)  $buckets['31_60'][]  = $row;
            elseif ($days <= 90)  $buckets['61_90'][]  = $row;
            else                  $buckets['90_plus'][]= $row;
        }

        Response::success(['buckets' => $buckets, 'all' => $rows]);
    }
}
