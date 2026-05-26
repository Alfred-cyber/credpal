<?php
// ================================================================
// CREDPAL — Request Helper
// ================================================================

class Request
{
    private static ?array $body   = null;
    private static ?array $query  = null;

    /** HTTP method */
    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    /** Parse JSON body (or form-data) */
    public static function body(): array
    {
        if (self::$body !== null) return self::$body;

        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            self::$body = json_decode($raw, true) ?? [];
        } else {
            // form-data or application/x-www-form-urlencoded
            self::$body = $_POST;
        }

        return self::$body;
    }

    /** Get a value from the JSON/form body */
    public static function input(string $key, mixed $default = null): mixed
    {
        return self::body()[$key] ?? $default;
    }

    /** Get query string parameter */
    public static function query(string $key, mixed $default = null): mixed
    {
        return $_GET[$key] ?? $default;
    }

    /** Get current page for pagination */
    public static function page(): int
    {
        return max(1, (int) ($_GET['page'] ?? 1));
    }

    /** Get per_page for pagination */
    public static function perPage(int $max = 100): int
    {
        $n = (int) ($_GET['per_page'] ?? DEFAULT_PAGE_SIZE);
        return min(max(1, $n), $max);
    }

    /** Get Authorization Bearer token */
    public static function bearerToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/Bearer\s+(.+)$/i', $header, $m)) {
            return trim($m[1]);
        }
        return null;
    }

    /** Get uploaded file */
    public static function file(string $key): ?array
    {
        return $_FILES[$key] ?? null;
    }

    /**
     * Validate input fields.
     *
     * Rules per field (string, pipe-separated):
     *   required | min:N | max:N | numeric | email | in:a,b,c
     *   phone | regex:/pattern/
     *
     * Returns array of error messages keyed by field name, or empty array.
     */
    public static function validate(array $rules): array
    {
        $body   = self::body();
        $errors = [];

        foreach ($rules as $field => $ruleStr) {
            $value    = $body[$field] ?? null;
            $ruleList = explode('|', $ruleStr);

            foreach ($ruleList as $rule) {
                [$ruleName, $ruleParam] = array_pad(explode(':', $rule, 2), 2, null);

                switch (trim($ruleName)) {
                    case 'required':
                        if ($value === null || $value === '') {
                            $errors[$field][] = "$field is required";
                        }
                        break;
                    case 'min':
                        if ($value !== null && $value !== '' && strlen((string)$value) < (int)$ruleParam) {
                            $errors[$field][] = "$field must be at least $ruleParam characters";
                        }
                        break;
                    case 'max':
                        if ($value !== null && strlen((string)$value) > (int)$ruleParam) {
                            $errors[$field][] = "$field must not exceed $ruleParam characters";
                        }
                        break;
                    case 'numeric':
                        if ($value !== null && $value !== '' && !is_numeric($value)) {
                            $errors[$field][] = "$field must be numeric";
                        }
                        break;
                    case 'integer':
                        if ($value !== null && $value !== '' && filter_var($value, FILTER_VALIDATE_INT) === false) {
                            $errors[$field][] = "$field must be an integer";
                        }
                        break;
                    case 'email':
                        if ($value !== null && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                            $errors[$field][] = "$field must be a valid email address";
                        }
                        break;
                    case 'phone':
                        if ($value !== null && $value !== '' && !preg_match('/^\+?[0-9]{7,15}$/', $value)) {
                            $errors[$field][] = "$field must be a valid phone number";
                        }
                        break;
                    case 'in':
                        $allowed = explode(',', $ruleParam ?? '');
                        if ($value !== null && $value !== '' && !in_array($value, $allowed, true)) {
                            $errors[$field][] = "$field must be one of: " . implode(', ', $allowed);
                        }
                        break;
                    case 'regex':
                        if ($value !== null && $value !== '' && !preg_match($ruleParam, (string)$value)) {
                            $errors[$field][] = "$field format is invalid";
                        }
                        break;
                }
            }
        }

        return $errors;
    }
}
