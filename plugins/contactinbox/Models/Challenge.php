<?php

namespace Plugins\contactinbox\Models;

use Gregwar\Captcha\CaptchaBuilder;

final class Challenge
{
    // Each signed form has its own challenge, even across tabs. Derive it from
    // the session secret so no answer is stored in the markup or database.
    private static function puzzle(string $mode, string $key, string $id): array
    {
        $bytes = hash_hmac('sha256', "challenge:$mode:$id", $key, true);
        if ($mode === 'math') {
            $a = 2 + ord($bytes[0]) % 15;
            $b = 2 + ord($bytes[1]) % 8;
            return ["$a + $b", (string) ($a + $b)];
        }
        // Avoid visually ambiguous pairs such as g/9, O/0 and I/1.
        $alphabet = '234678acdefhjkmnprtuvwxy';
        $phrase = '';
        for ($i = 0; $i < 6; $i++) {
            $phrase .= $alphabet[ord($bytes[$i]) % strlen($alphabet)];
        }
        return ['', $phrase];
    }

    public static function render(string $mode, string $key, string $id, bool $de): string
    {
        if ($mode === 'off') { return ''; }
        [$question, $answer] = self::puzzle($mode, $key, $id);
        if ($mode === 'math') {
            $label = ($de ? 'Wie viel ist ' : 'What is ') . $question . '?';
        } else {
            $image = self::image(strtoupper($answer));
            $label = ($de ? 'Zeichen aus dem Bild eingeben' : 'Enter the characters in the image')
                . '<img width="210" height="64" alt="CAPTCHA" src="' . $image . '">';
        }
        return '<label class="ci-challenge">' . $label . '<input name="user_challenge" autocomplete="off"'
            . ' autocapitalize="off" spellcheck="false" maxlength="6" required></label>';
    }

    private static function image(string $answer): string
    {
        if (function_exists('imagettfbbox') && function_exists('imagejpeg') && class_exists(CaptchaBuilder::class)) {
            return (new CaptchaBuilder($answer))->build(210, 64)->inline();
        }
        // The standard Typemill Docker image ships GD without FreeType.
        $canvas = imagecreatetruecolor(84, 26);
        imagefill($canvas, 0, 0, 0xf5f5f4);
        for ($i = 0; $i < 9; $i++) {
            imageline($canvas, 0, random_int(0, 25), 83, random_int(0, 25), 0x94a3b8);
        }
        for ($i = 0; $i < strlen($answer); $i++) {
            imagechar($canvas, 5, 3 + $i * 13 + random_int(0, 3), random_int(0, 9), $answer[$i], 0x0f172a);
        }
        ob_start();
        try {
            imagepng(imagescale($canvas, 210, 64));
            return 'data:image/png;base64,' . base64_encode(ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public static function matches(string $mode, string $key, string $id, mixed $input): bool
    {
        if ($mode === 'off') { return true; }
        if (!is_string($input) || strlen($input) > 12) { return false; }
        [, $answer] = self::puzzle($mode, $key, $id);
        return hash_equals($answer, strtolower(trim($input)));
    }
}
