<?php
// ================================================================
// CREDPAL — Cron Job Script
// Run this daily via Windows Task Scheduler or cron:
//   php C:\xampp\htdocs\credpal\cron\daily.php
//
// Windows Task Scheduler command:
//   Program:   C:\xampp\php\php.exe
//   Arguments: C:\xampp\htdocs\credpal\cron\daily.php
//   Schedule:  Daily at 08:00
// ================================================================

// Bootstrap
$root = dirname(__DIR__);

require $root . '/config/database.php';
require $root . '/config/app.php';
require $root . '/core/DB.php';
require $root . '/core/Response.php';
require $root . '/core/Request.php';
require $root . '/helpers/Helper.php';

// Fake Response class so Helper::notify() doesn't call exit
class Response
{
    public static function error(string $msg, int $code = 400, mixed $e = null): void
    {
        echo "[ERROR $code] $msg\n";
    }
}

echo "=== CredPal Daily Cron: " . date('Y-m-d H:i:s') . " ===\n\n";

// ----------------------------------------------------------------
// 1. Mark overdue orders and update credit account overdue_amount
// ----------------------------------------------------------------
echo "1. Checking for overdue orders...\n";

$overdueOrders = DB::all(
    'SELECT o.id, o.order_ref, o.buyer_id, o.supplier_id,
            o.total_amount, o.due_date, o.status,
            ca.id AS account_id, ca.overdue_amount
     FROM   orders o
     JOIN   credit_accounts ca
            ON ca.supplier_id = o.supplier_id AND ca.buyer_id = o.buyer_id
     WHERE  o.status = "delivered"
     AND    o.due_date < CURDATE()
     AND    o.due_date IS NOT NULL'
);

foreach ($overdueOrders as $order) {
    // Check if this order's debt is already counted in overdue_amount
    // Simple heuristic: recalculate overdue_amount as sum of balances from overdue orders
    echo "  [OVERDUE] Order {$order['order_ref']} — buyer_id={$order['buyer_id']} due={$order['due_date']}\n";

    Helper::notify(
        $order['buyer_id'],
        'PAYMENT_OVERDUE',
        'Payment Overdue',
        "Order {$order['order_ref']} was due on {$order['due_date']}. Please make a payment to avoid account suspension.",
        ['order_id' => $order['id']]
    );

    Helper::notify(
        $order['supplier_id'],
        'BUYER_OVERDUE',
        'Buyer Payment Overdue',
        "Order {$order['order_ref']} from buyer (ID {$order['buyer_id']}) is overdue since {$order['due_date']}.",
        ['order_id' => $order['id'], 'buyer_id' => $order['buyer_id']]
    );
}

// Recalculate overdue_amount on all credit accounts
$accounts = DB::all('SELECT * FROM credit_accounts');
foreach ($accounts as $account) {
    $overdueSum = DB::val(
        'SELECT COALESCE(SUM(total_amount), 0)
         FROM   orders
         WHERE  supplier_id = ? AND buyer_id = ?
         AND    status = "delivered"
         AND    due_date < CURDATE()',
        [$account['supplier_id'], $account['buyer_id']]
    );

    // Overdue cannot exceed current_balance
    $overdue = min((float)$overdueSum, (float)$account['current_balance']);

    DB::run(
        'UPDATE credit_accounts SET overdue_amount = ? WHERE id = ?',
        [$overdue, $account['id']]
    );
}

echo "  Done. " . count($overdueOrders) . " overdue orders processed.\n\n";

// ----------------------------------------------------------------
// 2. Payment due reminders: 3 days before and 1 day before
// ----------------------------------------------------------------
echo "2. Sending payment due reminders...\n";

$threeDays = date('Y-m-d', strtotime('+3 days'));
$oneDay    = date('Y-m-d', strtotime('+1 day'));

foreach ([$threeDays => '3 days', $oneDay => '1 day'] as $dueDate => $label) {
    $upcoming = DB::all(
        'SELECT o.id, o.order_ref, o.buyer_id, o.supplier_id, o.total_amount, o.due_date
         FROM   orders o
         WHERE  o.status = "delivered"
         AND    o.due_date = ?',
        [$dueDate]
    );

    foreach ($upcoming as $order) {
        Helper::notify(
            $order['buyer_id'],
            'PAYMENT_DUE_SOON',
            "Payment Due in $label",
            "Order {$order['order_ref']} of ₦" . number_format($order['total_amount'], 2) .
            " is due on {$order['due_date']}. Please arrange payment.",
            ['order_id' => $order['id']]
        );
        echo "  Reminder sent to buyer {$order['buyer_id']} for order {$order['order_ref']} (due {$order['due_date']})\n";
    }
}

echo "  Done.\n\n";

// ----------------------------------------------------------------
// 3. Recalculate trust scores for active users
// ----------------------------------------------------------------
echo "3. Recalculating trust scores...\n";

$activeUsers = DB::all(
    'SELECT id FROM users WHERE status = "active" AND role IN ("wholesaler","retailer")'
);

foreach ($activeUsers as $u) {
    Helper::recalculateTrustScore($u['id']);
}

echo "  Done. " . count($activeUsers) . " users updated.\n\n";

// ----------------------------------------------------------------
// 4. Clean up expired auth tokens
// ----------------------------------------------------------------
echo "4. Cleaning expired tokens...\n";
$deleted = DB::run('DELETE FROM auth_tokens WHERE expires_at < NOW()');
echo "  Deleted $deleted expired tokens.\n\n";

// ----------------------------------------------------------------
// 5. Clean up used/expired OTPs
// ----------------------------------------------------------------
echo "5. Cleaning expired OTPs...\n";
$deletedOtps = DB::run('DELETE FROM otp_tokens WHERE expires_at < NOW() OR used = 1');
echo "  Deleted $deletedOtps expired/used OTPs.\n\n";

echo "=== Cron complete: " . date('Y-m-d H:i:s') . " ===\n";
