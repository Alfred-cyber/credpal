<?php
// ================================================================
// CREDPAL — Products Controller
// ================================================================

class ProductsController
{
    /**
     * POST /products
     * Supplier creates a product
     */
    public function create(array $params): void
    {
        $user   = Auth::guard(['wholesaler']);
        $errors = Request::validate([
            'name'         => 'required|min:2|max:200',
            'unit'         => 'required|max:50',
            'cash_price'   => 'required|numeric',
            'credit_price' => 'required|numeric',
            'stock_qty'    => 'integer',
            'category'     => 'max:100',
        ]);
        if ($errors) Response::validationError($errors);

        $body = Request::body();

        if ((float)$body['credit_price'] < (float)$body['cash_price']) {
            Response::error('Credit price should not be less than cash price', 400);
        }

        $id = DB::insert(
            'INSERT INTO products (supplier_id, name, description, unit, cash_price, credit_price, stock_qty, category)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $user['id'],
                trim($body['name']),
                trim($body['description'] ?? ''),
                trim($body['unit']),
                (float)$body['cash_price'],
                (float)$body['credit_price'],
                (int)($body['stock_qty'] ?? 0),
                trim($body['category'] ?? ''),
            ]
        );

        // Handle optional image upload
        $imagePath = null;
        $file = Request::file('image');
        if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
            $fileErrors = [];
            $imagePath  = Helper::uploadFile($file, 'products', $fileErrors);
            if ($fileErrors) Response::error('Image upload failed: ' . implode(', ', $fileErrors), 400);
            DB::run('UPDATE products SET image = ? WHERE id = ?', [$imagePath, $id]);
        }

        $product = DB::row('SELECT * FROM products WHERE id = ?', [$id]);
        Response::created($product, 'Product created');
    }

    /**
     * GET /products
     * Suppliers see their own; Retailers see all active products from approved suppliers
     */
    public function index(array $params): void
    {
        $user = Auth::guard();
        ['page' => $page, 'perPage' => $perPage] = Helper::paginationParams();

        $search   = trim(Request::query('search', ''));
        $category = trim(Request::query('category', ''));
        $supplierId = (int) Request::query('supplier_id', 0);

        if ($user['role'] === 'wholesaler') {
            // Suppliers see only their own products
            $sql    = 'SELECT * FROM products WHERE supplier_id = ? AND status != "deleted"';
            $binds  = [$user['id']];

            if ($search) {
                $sql .= ' AND (name LIKE ? OR description LIKE ?)';
                $binds[] = "%$search%";
                $binds[] = "%$search%";
            }
            if ($category) {
                $sql .= ' AND category = ?';
                $binds[] = $category;
            }

            $sql .= ' ORDER BY created_at DESC';
            $result = DB::paginate($sql, $binds, $page, $perPage);
        } else {
            // Retailers see products from suppliers they're approved with, OR all if admin
            if ($user['role'] === 'admin') {
                $sql   = 'SELECT p.*, u.business_name AS supplier_name
                          FROM products p
                          JOIN users u ON u.id = p.supplier_id
                          WHERE p.status = "active"';
                $binds = [];
            } else {
                $sql   = 'SELECT p.*, u.business_name AS supplier_name
                          FROM products p
                          JOIN users u ON u.id = p.supplier_id
                          JOIN supplier_retailer sr ON sr.supplier_id = p.supplier_id AND sr.retailer_id = ?
                          WHERE p.status = "active" AND sr.status = "active"';
                $binds = [$user['id']];
            }

            if ($supplierId) {
                $sql .= ' AND p.supplier_id = ?';
                $binds[] = $supplierId;
            }
            if ($search) {
                $sql .= ' AND (p.name LIKE ? OR p.description LIKE ?)';
                $binds[] = "%$search%";
                $binds[] = "%$search%";
            }
            if ($category) {
                $sql .= ' AND p.category = ?';
                $binds[] = $category;
            }

            $sql .= ' ORDER BY p.name ASC';
            $result = DB::paginate($sql, $binds, $page, $perPage);
        }

        Response::paginated($result);
    }

    /**
     * GET /products/{id}
     */
    public function show(array $params): void
    {
        $user      = Auth::guard();
        $productId = Helper::routeId($params);

        $product = DB::row(
            'SELECT p.*, u.business_name AS supplier_name, u.trust_score AS supplier_trust
             FROM products p
             JOIN users u ON u.id = p.supplier_id
             WHERE p.id = ? AND p.status != "deleted"',
            [$productId]
        );

        if (!$product) Response::notFound('Product not found');

        // Retailers can only see products from their approved suppliers
        if ($user['role'] === 'retailer') {
            $approved = DB::val(
                'SELECT id FROM supplier_retailer WHERE supplier_id = ? AND retailer_id = ? AND status = "active"',
                [$product['supplier_id'], $user['id']]
            );
            if (!$approved) Response::forbidden('You are not linked with this supplier');
        }

        // Suppliers can only see their own
        if ($user['role'] === 'wholesaler' && $product['supplier_id'] != $user['id']) {
            Response::forbidden('Access denied');
        }

        Response::success($product);
    }

    /**
     * PUT /products/{id}
     */
    public function update(array $params): void
    {
        $user      = Auth::guard(['wholesaler']);
        $productId = Helper::routeId($params);

        $product = DB::row('SELECT * FROM products WHERE id = ? AND supplier_id = ? AND status != "deleted"', [$productId, $user['id']]);
        if (!$product) Response::notFound('Product not found or access denied');

        $body    = Request::body();
        $allowed = ['name', 'description', 'unit', 'cash_price', 'credit_price', 'stock_qty', 'category'];
        $set     = [];
        $values  = [];

        foreach ($allowed as $f) {
            if (array_key_exists($f, $body)) {
                $set[]    = "$f = ?";
                $values[] = in_array($f, ['cash_price', 'credit_price']) ? (float)$body[$f]
                          : (in_array($f, ['stock_qty']) ? (int)$body[$f] : trim((string)$body[$f]));
            }
        }

        if (empty($set)) Response::error('Nothing to update', 400);

        $values[] = $productId;
        DB::run('UPDATE products SET ' . implode(', ', $set) . ' WHERE id = ?', $values);

        $updated = DB::row('SELECT * FROM products WHERE id = ?', [$productId]);
        Response::success($updated, 'Product updated');
    }

    /**
     * PATCH /products/{id}/status
     * Activate / deactivate
     */
    public function updateStatus(array $params): void
    {
        $user      = Auth::guard(['wholesaler']);
        $productId = Helper::routeId($params);

        $product = DB::row('SELECT * FROM products WHERE id = ? AND supplier_id = ?', [$productId, $user['id']]);
        if (!$product) Response::notFound('Product not found or access denied');

        $errors = Request::validate(['status' => 'required|in:active,inactive']);
        if ($errors) Response::validationError($errors);

        DB::run('UPDATE products SET status = ? WHERE id = ?', [Request::input('status'), $productId]);
        Response::success(null, 'Product status updated');
    }

    /**
     * DELETE /products/{id}
     * Soft delete
     */
    public function delete(array $params): void
    {
        $user      = Auth::guard(['wholesaler']);
        $productId = Helper::routeId($params);

        $product = DB::row('SELECT * FROM products WHERE id = ? AND supplier_id = ? AND status != "deleted"', [$productId, $user['id']]);
        if (!$product) Response::notFound('Product not found or access denied');

        DB::run('UPDATE products SET status = "deleted" WHERE id = ?', [$productId]);
        Response::success(null, 'Product deleted');
    }
}
