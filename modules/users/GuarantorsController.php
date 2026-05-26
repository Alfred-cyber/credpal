<?php
// ================================================================
// CREDPAL — Guarantors Controller
// ================================================================

class GuarantorsController
{
    /**
     * POST /guarantors
     * Retailer adds a guarantor for a supplier relationship
     */
    public function create(array $params): void
    {
        $user   = Auth::guard(['retailer']);
        $errors = Request::validate([
            'supplier_id'  => 'required|integer',
            'name'         => 'required|min:2|max:150',
            'phone'        => 'required|phone',
            'relationship' => 'max:100',
        ]);
        if ($errors) Response::validationError($errors);

        $supplierId = (int) Request::input('supplier_id');

        // Check active relationship
        $rel = DB::row(
            'SELECT id FROM supplier_retailer WHERE supplier_id = ? AND retailer_id = ? AND status = "active"',
            [$supplierId, $user['id']]
        );
        if (!$rel) Response::error('No active relationship found with this supplier', 400);

        $id = DB::insert(
            'INSERT INTO guarantors (user_id, supplier_id, name, phone, relationship)
             VALUES (?, ?, ?, ?, ?)',
            [$user['id'], $supplierId, trim(Request::input('name')), trim(Request::input('phone')), trim(Request::input('relationship', ''))]
        );

        $guarantor = DB::row('SELECT * FROM guarantors WHERE id = ?', [$id]);
        Response::created($guarantor, 'Guarantor added');
    }

    /**
     * GET /guarantors
     * Supplier sees guarantors for their retailers; retailer sees their own
     */
    public function index(array $params): void
    {
        $user = Auth::guard(['wholesaler', 'retailer', 'admin']);

        if ($user['role'] === 'wholesaler') {
            $rows = DB::all(
                'SELECT g.*, u.name AS buyer_name, u.business_name AS buyer_business
                 FROM guarantors g JOIN users u ON u.id = g.user_id
                 WHERE g.supplier_id = ?',
                [$user['id']]
            );
        } elseif ($user['role'] === 'retailer') {
            $supplierId = (int) Request::query('supplier_id', 0);
            $sql   = 'SELECT * FROM guarantors WHERE user_id = ?';
            $binds = [$user['id']];
            if ($supplierId) { $sql .= ' AND supplier_id = ?'; $binds[] = $supplierId; }
            $rows = DB::all($sql, $binds);
        } else {
            $rows = DB::all('SELECT g.*, u.name AS buyer_name FROM guarantors g JOIN users u ON u.id = g.user_id');
        }

        Response::success($rows);
    }

    /**
     * DELETE /guarantors/{id}
     */
    public function delete(array $params): void
    {
        $user        = Auth::guard(['retailer']);
        $guarantorId = Helper::routeId($params);

        $g = DB::row('SELECT * FROM guarantors WHERE id = ? AND user_id = ?', [$guarantorId, $user['id']]);
        if (!$g) Response::notFound('Guarantor not found');

        DB::run('DELETE FROM guarantors WHERE id = ?', [$guarantorId]);
        Response::success(null, 'Guarantor removed');
    }
}
