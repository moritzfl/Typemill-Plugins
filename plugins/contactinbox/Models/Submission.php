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

    public static function fields(array $input, array $form = Form::DEFAULTS): ?array
    {
        if (($input['website'] ?? '') !== '') { return null; }
        $fields = ['name' => ''];
        foreach (['name' => 120, 'email' => 254, 'subject' => 150, 'message' => 5000] as $name => $limit) {
            $mode = $form[$name . 'Mode'] ?? 'required';
            $raw = $input['user_' . $name] ?? '';
            if ($mode === 'hidden') {
                if ($raw !== '') { return null; }
                continue;
            }
            $value = self::text($raw, $limit, $mode === 'required', $name === 'message');
            if ($value === null) { return null; }
            $fields[$name] = $value;
        }
        foreach ($form['extra'] as $index => $item) {
            $multi = $item['type'] === 'textarea';
            $value = self::text($input['user_extra_' . $index] ?? '', $multi ? 1500 : 254, $item['required'], $multi);
            if ($value === null) { return null; }
            if ($value !== '') { $fields['extra'][] = ['label' => $item['label'], 'value' => $value]; }
        }
        if ($form['consent'] !== '') {
            if (($input['user_consent'] ?? '') !== 'yes') { return null; }
            $fields['consent'] = $form['consent'];
            $fields['policy'] = $form['policy'];
        }
        return self::validAddress($fields['email']) ? $fields : null;
    }

    private static function text(mixed $raw, int $limit, bool $required, bool $multi): ?string
    {
        if (!is_string($raw) || strlen($raw) > 4 * $limit || !mb_check_encoding($raw, 'UTF-8')
            || preg_match($multi ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/', $raw)) {
            return null;
        }
        $value = trim(str_replace(["\r\n", "\r"], "\n", $raw));
        if (($required && !preg_match('/\S/u', $value)) || mb_strlen($value, 'UTF-8') > $limit) { return null; }
        return $value;
    }
}
