<?php

namespace Plugins\contactinbox\Models;

final class Form
{
    public const DEFAULTS = [
        'nameMode' => 'required', 'subjectMode' => 'hidden',
        'name' => '', 'email' => '', 'subject' => '', 'message' => '', 'button' => '',
        'notice' => '', 'policy' => '', 'consent' => '', 'extra' => [], 'challenge' => 'off',
    ];

    public static function valid(array $form): bool
    {
        if (array_diff_key($form, self::DEFAULTS) || array_diff_key(self::DEFAULTS, $form)) { return false; }
        if (!in_array($form['challenge'], ['off', 'math', 'image'], true)) { return false; }
        foreach (['nameMode', 'subjectMode'] as $mode) {
            if (!in_array($form[$mode], ['hidden', 'optional', 'required'], true)) { return false; }
        }
        foreach (['name', 'email', 'subject', 'message', 'button', 'consent', 'notice', 'policy'] as $key) {
            $max = match ($key) { 'notice' => 1500, 'consent' => 300, 'policy' => 512, default => 80 };
            if (!is_string($form[$key]) || mb_strlen($form[$key]) > $max || str_contains($form[$key], "\0")) { return false; }
        }
        $url = $form['policy'];
        if ($url !== '' && (!preg_match('~^(?:/(?!/)|https://)~D', $url) || preg_match('/[\s\\\\]/', $url)
            || ($url[0] !== '/' && !filter_var($url, FILTER_VALIDATE_URL)))) { return false; }
        if (!is_array($form['extra']) || !array_is_list($form['extra']) || count($form['extra']) > 6) { return false; }
        foreach ($form['extra'] as $item) {
            if (!is_array($item) || count($item) !== 3 || !is_string($item['label'] ?? null)
                || trim($item['label']) === '' || mb_strlen($item['label']) > 80 || preg_match('/[\x00-\x1f]/', $item['label'])
                || !is_bool($item['required'] ?? null) || !in_array($item['type'] ?? null, ['text', 'tel', 'textarea'], true)) {
                return false;
            }
        }
        return true;
    }

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
