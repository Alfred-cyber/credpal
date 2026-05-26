<?php
// ================================================================
// CREDPAL — App Configuration
// ================================================================

define('APP_NAME',    'CredPal API');
define('APP_VERSION', '1.0.0');
define('APP_ENV',     'development');  // change to 'production' live

// Token TTL in seconds (8 hours)
define('TOKEN_TTL', 28800);

// OTP TTL in seconds (10 minutes)
define('OTP_TTL', 600);

// Upload directory (relative to project root on XAMPP)
define('UPLOAD_DIR', __DIR__ . '/../uploads/');
define('UPLOAD_URL', '/credpal/uploads/');

// Max file size for uploads: 5MB
define('MAX_UPLOAD_SIZE', 5 * 1024 * 1024);

// Allowed image mime types
define('ALLOWED_IMAGE_TYPES', ['image/jpeg', 'image/png', 'image/webp']);

// Credit fee percentage (0 = no fee in Phase 1)
define('DEFAULT_CREDIT_FEE_PCT', 0.00);

// Default credit due days
define('DEFAULT_DUE_DAYS', 30);

// Pagination default
define('DEFAULT_PAGE_SIZE', 20);

// Timezone
date_default_timezone_set('Africa/Lagos');
