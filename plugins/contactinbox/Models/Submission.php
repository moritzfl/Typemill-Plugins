<?php

namespace Plugins\contactinbox\Models;

final class Submission
{
    public static function validTarget(string $target): bool
    {
        return (bool) preg_match('/^[a-z][a-z0-9_-]{0,39}$/D', $target);
    }

    public static function validAddress(string $address): bool
    {
        return strlen($address) <= 254 && !preg_match('/[\x00-\x20\x7f]/', $address)
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    // A rendered form authorizes one submission to one specific mapping. Even
    // changing the mailbox behind an alias invalidates outstanding forms.
    public static function issue(string $key, string $target, string $recipient): string
    {
        $id = bin2hex(random_bytes(12)) . '.' . time();
        return $id . '.' . hash_hmac('sha256', "$id:$target:$recipient", $key);
    }

    public static function reference(string $token, string $key, string $target, string $recipient): ?string
    {
        if ($key === '' || !preg_match('/^([a-f0-9]{24})\.(\d{10})\.([a-f0-9]{64})$/D', $token, $parts)) {
            return null;
        }
        $age = time() - (int) $parts[2];
        $signature = hash_hmac('sha256', "$parts[1].$parts[2]:$target:$recipient", $key);
        return $age >= 0 && $age <= 7200 && hash_equals($signature, $parts[3]) ? $parts[1] : null;
    }

    public static function fields(array $input): ?array
    {
        if (($input['website'] ?? '') !== '') { return null; }
        $fields = [];
        foreach (['name' => 120, 'email' => 254, 'message' => 5000] as $name => $limit) {
            $raw = $input['user_' . $name] ?? null;
            if (!is_string($raw) || strlen($raw) > 4 * $limit || !mb_check_encoding($raw, 'UTF-8')
                || preg_match($name === 'message' ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/', $raw)) {
                return null;
            }
            $value = trim(str_replace(["\r\n", "\r"], "\n", $raw));
            if (!preg_match('/\S/u', $value) || mb_strlen($value, 'UTF-8') > $limit) { return null; }
            $fields[$name] = $value;
        }
        return self::validAddress($fields['email']) ? $fields : null;
    }
}
