-- ================================================================
-- CREDPAL DATABASE SCHEMA
-- Run this on your XAMPP MySQL / phpMyAdmin
-- ================================================================

CREATE DATABASE IF NOT EXISTS credpal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE credpal;

-- ----------------------------------------------------------------
-- USERS
-- ----------------------------------------------------------------
CREATE TABLE users (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(150)        NOT NULL,
    email         VARCHAR(191)        UNIQUE,
    phone         VARCHAR(20)         UNIQUE,
    password_hash VARCHAR(255)        NOT NULL,
    role          ENUM('wholesaler','retailer','admin') NOT NULL DEFAULT 'retailer',
    business_name VARCHAR(200),
    state         VARCHAR(100),
    lga           VARCHAR(100),
    address       TEXT,
    cac_document  VARCHAR(255),          -- file path / URL
    id_document   VARCHAR(255),
    kyc_status    ENUM('pending','verified','rejected') DEFAULT 'pending',
    trust_score   DECIMAL(4,2)        DEFAULT 5.00,
    status        ENUM('active','suspended','deleted') DEFAULT 'active',
    pin_hash      VARCHAR(255),          -- 4-digit transaction PIN
    created_at    TIMESTAMP           DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP           DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- ----------------------------------------------------------------
-- AUTH TOKENS (JWT-less: server-side sessions via tokens table)
-- ----------------------------------------------------------------
CREATE TABLE auth_tokens (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED        NOT NULL,
    token      VARCHAR(64)         NOT NULL UNIQUE,
    expires_at DATETIME            NOT NULL,
    created_at TIMESTAMP           DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_token (token),
    INDEX idx_user_id (user_id)
);

-- ----------------------------------------------------------------
-- OTP TOKENS
-- ----------------------------------------------------------------
CREATE TABLE otp_tokens (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED        NOT NULL,
    code       VARCHAR(10)         NOT NULL,
    purpose    ENUM('delivery_confirm','payment_pin','phone_verify') NOT NULL,
    reference  VARCHAR(100),          -- e.g. order_id as string
    used       TINYINT(1)          DEFAULT 0,
    expires_at DATETIME            NOT NULL,
    created_at TIMESTAMP           DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ----------------------------------------------------------------
-- SUPPLIER ↔ RETAILER RELATIONSHIPS (credit lines)
-- ----------------------------------------------------------------
CREATE TABLE supplier_retailer (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id      INT UNSIGNED NOT NULL,
    retailer_id      INT UNSIGNED NOT NULL,
    credit_limit     DECIMAL(15,2) DEFAULT 0.00,
    status           ENUM('pending','active','suspended') DEFAULT 'pending',
    invited_by       ENUM('supplier','retailer'),
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pair (supplier_id, retailer_id),
    FOREIGN KEY (supplier_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (retailer_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ----------------------------------------------------------------
-- PRODUCTS (catalog per supplier)
-- ----------------------------------------------------------------
CREATE TABLE products (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id   INT UNSIGNED        NOT NULL,
    name          VARCHAR(200)        NOT NULL,
    description   TEXT,
    unit          VARCHAR(50),           -- e.g. "carton", "bag", "piece"
    cash_price    DECIMAL(15,2)       NOT NULL,
    credit_price  DECIMAL(15,2)       NOT NULL,
    stock_qty     INT                 DEFAULT 0,
    category      VARCHAR(100),
    image         VARCHAR(255),
    status        ENUM('active','inactive','deleted') DEFAULT 'active',
    created_at    TIMESTAMP           DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP           DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (supplier_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_supplier (supplier_id),
    INDEX idx_status (status)
);

-- ----------------------------------------------------------------
-- ORDERS
-- ----------------------------------------------------------------
CREATE TABLE orders (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_ref         VARCHAR(20)         NOT NULL UNIQUE,  -- e.g. CPO-20250001
    buyer_id          INT UNSIGNED        NOT NULL,
    supplier_id       INT UNSIGNED        NOT NULL,
    subtotal          DECIMAL(15,2)       NOT NULL,
    credit_fee        DECIMAL(15,2)       DEFAULT 0.00,
    total_amount      DECIMAL(15,2)       NOT NULL,
    due_date          DATE,
    status            ENUM(
                        'pending',       -- placed by buyer, awaiting supplier
                        'confirmed',     -- supplier confirmed
                        'dispatched',    -- supplier marked as sent
                        'delivered',     -- buyer confirmed receipt
                        'cancelled',
                        'disputed'
                      ) DEFAULT 'pending',
    notes             TEXT,
    dispatch_notes    TEXT,
    delivery_otp      VARCHAR(10),        -- generated at dispatch
    created_at        TIMESTAMP           DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP           DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (buyer_id)    REFERENCES users(id),
    FOREIGN KEY (supplier_id) REFERENCES users(id),
    INDEX idx_buyer    (buyer_id),
    INDEX idx_supplier (supplier_id),
    INDEX idx_status   (status)
);

-- ----------------------------------------------------------------
-- ORDER ITEMS
-- ----------------------------------------------------------------
CREATE TABLE order_items (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id     INT UNSIGNED  NOT NULL,
    product_id   INT UNSIGNED  NOT NULL,
    product_name VARCHAR(200)  NOT NULL,  -- snapshot at time of order
    unit         VARCHAR(50),
    qty          INT           NOT NULL,
    unit_price   DECIMAL(15,2) NOT NULL,  -- credit price at time of order
    line_total   DECIMAL(15,2) NOT NULL,
    FOREIGN KEY (order_id)   REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id)
);

-- ----------------------------------------------------------------
-- CREDIT ACCOUNTS (one per buyer-supplier pair)
-- ----------------------------------------------------------------
CREATE TABLE credit_accounts (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id       INT UNSIGNED        NOT NULL,
    buyer_id          INT UNSIGNED        NOT NULL,
    credit_limit      DECIMAL(15,2)       DEFAULT 0.00,
    current_balance   DECIMAL(15,2)       DEFAULT 0.00,  -- amount owed
    overdue_amount    DECIMAL(15,2)       DEFAULT 0.00,
    total_orders      INT                 DEFAULT 0,
    total_paid        DECIMAL(15,2)       DEFAULT 0.00,
    last_order_at     DATETIME,
    last_payment_at   DATETIME,
    status            ENUM('active','frozen') DEFAULT 'active',
    created_at        TIMESTAMP           DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP           DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_account (supplier_id, buyer_id),
    FOREIGN KEY (supplier_id) REFERENCES users(id),
    FOREIGN KEY (buyer_id)    REFERENCES users(id)
);

-- ----------------------------------------------------------------
-- TRANSACTIONS (ledger entries on a credit account)
-- ----------------------------------------------------------------
CREATE TABLE transactions (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    credit_account_id  INT UNSIGNED        NOT NULL,
    type               ENUM('debit','credit','adjustment') NOT NULL,
    amount             DECIMAL(15,2)       NOT NULL,
    balance_before     DECIMAL(15,2)       NOT NULL,
    balance_after      DECIMAL(15,2)       NOT NULL,
    reference_type     ENUM('order','payment','dispute','manual') NOT NULL,
    reference_id       INT UNSIGNED,
    description        VARCHAR(300),
    created_by         INT UNSIGNED,       -- user who triggered it
    created_at         TIMESTAMP           DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (credit_account_id) REFERENCES credit_accounts(id),
    INDEX idx_account (credit_account_id),
    INDEX idx_ref (reference_type, reference_id)
);

-- ----------------------------------------------------------------
-- PAYMENTS
-- ----------------------------------------------------------------
CREATE TABLE payments (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payment_ref        VARCHAR(20)         NOT NULL UNIQUE,  -- CPP-20250001
    credit_account_id  INT UNSIGNED        NOT NULL,
    buyer_id           INT UNSIGNED        NOT NULL,
    supplier_id        INT UNSIGNED        NOT NULL,
    amount             DECIMAL(15,2)       NOT NULL,
    method             ENUM('cash','bank_transfer','pos','mobile_money') NOT NULL,
    reference_number   VARCHAR(100),       -- bank ref / POS receipt number
    proof_image        VARCHAR(255),       -- optional uploaded proof
    status             ENUM('pending','confirmed','rejected') DEFAULT 'pending',
    buyer_note         TEXT,
    supplier_note      TEXT,
    confirmed_at       DATETIME,
    created_at         TIMESTAMP           DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP           DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (credit_account_id) REFERENCES credit_accounts(id),
    FOREIGN KEY (buyer_id)          REFERENCES users(id),
    FOREIGN KEY (supplier_id)       REFERENCES users(id),
    INDEX idx_account  (credit_account_id),
    INDEX idx_status   (status)
);

-- ----------------------------------------------------------------
-- DISPUTES
-- ----------------------------------------------------------------
CREATE TABLE disputes (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dispute_ref       VARCHAR(20)         NOT NULL UNIQUE,
    order_id          INT UNSIGNED,
    payment_id        INT UNSIGNED,
    raised_by         INT UNSIGNED        NOT NULL,
    against_user      INT UNSIGNED        NOT NULL,
    type              ENUM('wrong_quantity','wrong_product','not_received','payment_not_credited','other') NOT NULL,
    description       TEXT                NOT NULL,
    evidence          VARCHAR(255),
    status            ENUM('open','responded','resolved','closed') DEFAULT 'open',
    resolution        TEXT,
    resolved_by       INT UNSIGNED,
    balance_adjustment DECIMAL(15,2)      DEFAULT 0.00,
    created_at        TIMESTAMP           DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP           DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (raised_by)    REFERENCES users(id),
    FOREIGN KEY (against_user) REFERENCES users(id),
    FOREIGN KEY (order_id)     REFERENCES orders(id),
    FOREIGN KEY (payment_id)   REFERENCES payments(id)
);

-- ----------------------------------------------------------------
-- DISPUTE RESPONSES
-- ----------------------------------------------------------------
CREATE TABLE dispute_responses (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dispute_id  INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    message     TEXT         NOT NULL,
    evidence    VARCHAR(255),
    created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (dispute_id) REFERENCES disputes(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)    REFERENCES users(id)
);

-- ----------------------------------------------------------------
-- NOTIFICATIONS
-- ----------------------------------------------------------------
CREATE TABLE notifications (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED        NOT NULL,
    type        VARCHAR(50)         NOT NULL,  -- e.g. ORDER_PLACED, PAYMENT_DUE
    title       VARCHAR(200)        NOT NULL,
    body        TEXT                NOT NULL,
    data        JSON,                          -- extra payload
    read_at     DATETIME,
    created_at  TIMESTAMP           DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_user_unread (user_id, read_at)
);

-- ----------------------------------------------------------------
-- GUARANTORS (for high-value credit)
-- ----------------------------------------------------------------
CREATE TABLE guarantors (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED  NOT NULL,  -- the buyer
    supplier_id  INT UNSIGNED  NOT NULL,
    name         VARCHAR(150)  NOT NULL,
    phone        VARCHAR(20)   NOT NULL,
    relationship VARCHAR(100),
    created_at   TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id)     REFERENCES users(id),
    FOREIGN KEY (supplier_id) REFERENCES users(id)
);

-- ----------------------------------------------------------------
-- SEED: Default admin user
-- password = 'admin123' (bcrypt)
-- ----------------------------------------------------------------
INSERT INTO users (name, email, phone, password_hash, role, business_name, kyc_status, status)
VALUES (
    'Platform Admin',
    'admin@credpal.local',
    '08000000000',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',  -- password
    'admin',
    'CredPal HQ',
    'verified',
    'active'
);
