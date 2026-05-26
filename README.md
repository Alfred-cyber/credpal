# CredPal API — Backend

Pure PHP + MySQL REST API. No frameworks. No Composer. Runs on XAMPP.

---

## Quick Setup

### 1. Copy files to XAMPP

```
C:\xampp\htdocs\credpal\        ← entire project folder goes here
```

Your folder structure should look like:
```
C:\xampp\htdocs\credpal\
  index.php
  .htaccess
  config/
  core/
  middleware/
  helpers/
  modules/
  cron/
  uploads/           ← created automatically on first request
```

### 2. Enable mod_rewrite in XAMPP

Open `C:\xampp\apache\conf\httpd.conf` and ensure this line is **uncommented**:
```
LoadModule rewrite_module modules/mod_rewrite.so
```

Also find the `<Directory "C:/xampp/htdocs">` block and change `AllowOverride None` to:
```
AllowOverride All
```

Restart Apache in the XAMPP Control Panel.

### 3. Create the database

- Open **phpMyAdmin**: http://localhost/phpmyadmin
- Click **Import** → choose `database.sql` from this project
- Click **Go**

This creates the `credpal` database with all tables and seeds the admin user.

### 4. Configure database credentials

Edit `config/database.php` if your MySQL has a password:
```php
define('DB_USER', 'root');
define('DB_PASS', '');   // ← add your password here if set
```

### 5. Test it

Open Postman and hit:
```
GET http://localhost/credpal/health
```

Expected response:
```json
{
  "success": true,
  "message": "CredPal API is running",
  "data": { "app": "CredPal API", "version": "1.0.0", ... }
}
```

---

## Default Admin Account

```
Email:    admin@credpal.local
Password: password
```

---

## How to Use the Postman Collection

1. Open Postman → **Import** → select `CredPal_API.postman_collection.json`
2. The collection uses **Collection Variables** — tokens are auto-saved by test scripts
3. Follow this order for the happy path:

```
Step 1   Register Wholesaler        → token auto-saved to {{supplier_token}}
Step 2   Register Retailer          → token auto-saved to {{retailer_token}}
Step 3   Login Admin                → token auto-saved to {{admin_token}}
Step 4   Supplier Invites Retailer  → relationship_id auto-saved
Step 5   Retailer Accepts Link      → credit account created
Step 6   Create Product             → product_id auto-saved
Step 7   Place Credit Order         → order_id auto-saved
Step 8   Supplier Confirms Order
Step 9   Supplier Dispatches        → OTP auto-saved to {{delivery_otp}}
Step 10  Retailer Confirms Delivery → debt recorded on credit account
Step 11  Retailer Submits Payment   → payment_id auto-saved
Step 12  Supplier Confirms Payment  → balance reduced
```

---

## API Reference

Base URL: `http://localhost/credpal`

All protected endpoints require:
```
Authorization: Bearer <token>
```

All responses follow this shape:
```json
{
  "success": true | false,
  "message": "Human readable message",
  "data": { ... } | [ ... ] | null
}
```

Paginated responses add:
```json
{
  "meta": {
    "total": 100,
    "per_page": 20,
    "current_page": 1,
    "last_page": 5
  }
}
```

---

### AUTH

| Method | Endpoint | Auth | Description |
|--------|----------|------|-------------|
| POST | `/auth/register` | ❌ | Register a new user |
| POST | `/auth/login` | ❌ | Login, receive token |
| POST | `/auth/logout` | ✅ | Revoke token |
| GET | `/auth/me` | ✅ | Get own profile |
| PUT | `/auth/me` | ✅ | Update profile |
| POST | `/auth/change-password` | ✅ | Change password |
| POST | `/auth/set-pin` | ✅ | Set 4-digit transaction PIN |

**Register body:**
```json
{
  "name": "Alaba Global Supplies",
  "email": "alaba@example.com",
  "phone": "08011111111",
  "password": "secret123",
  "role": "wholesaler",
  "business_name": "Alaba Global Ltd",
  "state": "Lagos",
  "lga": "Ojo"
}
```
Note: `email` OR `phone` is required (not both mandatory).
`role` must be `wholesaler` or `retailer`.

---

### RELATIONSHIPS

| Method | Endpoint | Role | Description |
|--------|----------|------|-------------|
| POST | `/relationships` | W/R | Send a link request |
| GET | `/relationships` | W/R | List my relationships |
| PATCH | `/relationships/{id}/respond` | W/R | Accept or decline |
| PATCH | `/relationships/{id}/credit-limit` | W | Update credit limit |

**Respond body:**
```json
{ "action": "accept", "credit_limit": 200000 }
```
or
```json
{ "action": "decline" }
```

---

### PRODUCTS

| Method | Endpoint | Role | Description |
|--------|----------|------|-------------|
| POST | `/products` | W | Create product |
| GET | `/products` | W/R | List (W=own, R=linked suppliers) |
| GET | `/products/{id}` | W/R | Single product |
| PUT | `/products/{id}` | W | Update product |
| PATCH | `/products/{id}/status` | W | Activate/deactivate |
| DELETE | `/products/{id}` | W | Soft delete |

Query params for listing: `?search=noodles&category=Food&page=1&per_page=20`

---

### ORDERS

| Method | Endpoint | Role | Description |
|--------|----------|------|-------------|
| POST | `/orders` | R | Place credit order |
| GET | `/orders` | W/R/A | List orders |
| GET | `/orders/{id}` | W/R/A | Order detail with items |
| PATCH | `/orders/{id}/confirm` | W | Confirm order |
| PATCH | `/orders/{id}/dispatch` | W | Mark dispatched (generates OTP) |
| PATCH | `/orders/{id}/deliver` | R | Confirm receipt with OTP → creates debt |
| PATCH | `/orders/{id}/cancel` | W/R | Cancel (pending/confirmed only) |

**Place order body:**
```json
{
  "supplier_id": 1,
  "due_date": "2025-08-30",
  "notes": "Deliver before noon",
  "items": [
    { "product_id": 1, "qty": 10 },
    { "product_id": 2, "qty": 5 }
  ]
}
```

**Confirm delivery body:**
```json
{ "otp": "482910" }
```

**OTP in development:** When the supplier dispatches, the OTP is returned directly in the response (since there's no SMS in Phase 1). In Postman the test script auto-saves it to `{{delivery_otp}}`.

---

### CREDIT ACCOUNTS

| Method | Endpoint | Role | Description |
|--------|----------|------|-------------|
| GET | `/credit-accounts` | W/R | List all my accounts |
| GET | `/credit-accounts/with/{partner_id}` | W/R | Account with specific partner |
| GET | `/credit-accounts/{id}` | W/R | Full account + recent transactions |
| GET | `/credit-accounts/{id}/transactions` | W/R | Paginated ledger |
| PATCH | `/credit-accounts/{id}/freeze` | W | Freeze account |
| PATCH | `/credit-accounts/{id}/unfreeze` | W | Unfreeze account |
| POST | `/credit-accounts/{id}/manual-adjustment` | W/A | Apply manual debit or credit |

---

### PAYMENTS

| Method | Endpoint | Role | Description |
|--------|----------|------|-------------|
| POST | `/payments` | R | Submit payment |
| GET | `/payments` | W/R | List payments |
| GET | `/payments/{id}` | W/R | Single payment |
| PATCH | `/payments/{id}/confirm` | W | Confirm → updates balance |
| PATCH | `/payments/{id}/reject` | W | Reject with reason |

**Submit payment body:**
```json
{
  "supplier_id": 1,
  "amount": 20000,
  "method": "bank_transfer",
  "reference_number": "TXN202505120001",
  "buyer_note": "Part payment for May orders"
}
```
Methods: `cash` | `bank_transfer` | `pos` | `mobile_money`

---

### DISPUTES

| Method | Endpoint | Role | Description |
|--------|----------|------|-------------|
| POST | `/disputes` | W/R | Raise dispute |
| GET | `/disputes` | W/R/A | List disputes |
| GET | `/disputes/{id}` | W/R/A | Detail with responses |
| POST | `/disputes/{id}/respond` | W/R | Submit response |
| PATCH | `/disputes/{id}/resolve` | A | Admin resolves |

**Raise dispute body:**
```json
{
  "order_id": 1,
  "type": "wrong_quantity",
  "description": "Received 8 cartons but ordered 10."
}
```
Types: `wrong_quantity` | `wrong_product` | `not_received` | `payment_not_credited` | `other`

---

### NOTIFICATIONS

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/notifications` | List (add `?unread=1` for unread only) |
| PATCH | `/notifications/{id}/read` | Mark one read |
| POST | `/notifications/read-all` | Mark all read |
| DELETE | `/notifications/{id}` | Delete one |

---

### ANALYTICS

| Method | Endpoint | Role | Description |
|--------|----------|------|-------------|
| GET | `/analytics/dashboard` | W/R/A | Role-aware dashboard |
| GET | `/analytics/credit-book` | W | Full credit book |
| GET | `/analytics/overdue` | W | Overdue aging report |

---

### ADMIN

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/admin/users` | List users (filter: `?role=retailer&status=active&search=name`) |
| GET | `/admin/users/{id}` | User detail |
| PATCH | `/admin/users/{id}/kyc` | Update KYC status |
| PATCH | `/admin/users/{id}/status` | Suspend or reactivate |

---

### GUARANTORS

| Method | Endpoint | Role | Description |
|--------|----------|------|-------------|
| POST | `/guarantors` | R | Add guarantor for a supplier |
| GET | `/guarantors` | W/R | List guarantors |
| DELETE | `/guarantors/{id}` | R | Remove guarantor |

---

## Pagination

All list endpoints support:
```
?page=1&per_page=20
```
Default per_page is 20. Maximum is 100.

---

## Cron Job

Run daily to process overdue orders, send reminders, and recalculate trust scores:

**Windows Task Scheduler:**
```
Program:    C:\xampp\php\php.exe
Arguments:  C:\xampp\htdocs\credpal\cron\daily.php
Start in:   C:\xampp\htdocs\credpal\
Schedule:   Daily at 08:00 AM
```

Or run manually:
```
C:\xampp\php\php.exe C:\xampp\htdocs\credpal\cron\daily.php
```

---

## Role Reference

| Code | Role |
|------|------|
| `wholesaler` | Supplier — creates products, manages credit book |
| `retailer` | Buyer — places orders, makes payments |
| `admin` | Platform admin — full access, resolves disputes |

Legend in table headers: **W** = wholesaler, **R** = retailer, **A** = admin

---

## File Uploads

Endpoints that accept files use `multipart/form-data`. In Postman switch the body mode to `form-data`:

- `POST /products` → field `image` (optional)
- `POST /payments` → field `proof_image` (optional)
- `POST /disputes` → field `evidence` (optional)
- `POST /disputes/{id}/respond` → field `evidence` (optional)

Uploaded files are saved to `uploads/` inside the project folder.

---

## Error Codes

| Code | Meaning |
|------|---------|
| 200 | OK |
| 201 | Created |
| 400 | Bad request / validation error |
| 401 | Unauthenticated |
| 403 | Forbidden (wrong role or access denied) |
| 404 | Not found |
| 409 | Conflict (duplicate) |
| 422 | Validation failed (with `errors` object) |
| 500 | Server error |
