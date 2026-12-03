<?php

namespace Plugins\readmemd\Models;

use Typemill\Extensions\ParsedownExtension;

/** GitHub resumes Markdown after a blank line inside an HTML container. */
class ReadmeMarkdown extends ParsedownExtension
{
    public function __construct()
    {
        parent::__construct();
        $this->InlineTypes[':'][] = 'Emoji';
        $this->InlineTypes['.'][] = 'Url';
        $this->inlineMarkerList .= '.';
    }

    protected function inlineEmoji($excerpt)
    {
        if (!preg_match('/^:([a-z0-9_+-]+):/', $excerpt['text'], $match)) {
            return;
        }

        static $aliases;
        $aliases ??= json_decode(file_get_contents(__DIR__ . '/../assets/emoji.json'), true);
        if (isset($aliases[$match[1]])) {
            return ['extent' => strlen($match[0]), 'element' => ['text' => $aliases[$match[1]]]];
        }
    }

    protected function inlineUrl($excerpt)
    {
        if ($excerpt['text'][0] !== '.') {
            return parent::inlineUrl($excerpt);
        }

        $position = strlen($excerpt['context']) - strlen($excerpt['text']) - 3;
        if ($position < 0 || !preg_match('/(?:^|[\s(*_~])www$/i', substr($excerpt['context'], 0, $position + 3))
            || !preg_match('/^\.[a-z0-9-]+(?:\.[a-z0-9-]+)+(?:[\/?#][^\s<>]*)?/i', $excerpt['text'], $match)) {
            return;
        }

        $url = substr($excerpt['context'], $position, 3) . rtrim($match[0], '.,:;!?');
        while (str_ends_with($url, ')') && substr_count($url, ')') > substr_count($url, '(')) {
            $url = substr($url, 0, -1);
        }
        return ['position' => $position, 'extent' => strlen($url),
            'element' => ['name' => 'a', 'text' => $url, 'attributes' => ['href' => 'http://' . $url]]];
    }

    protected function inlineStrikethrough($excerpt)
    {
        if (preg_match('/^~(?![~\s])([^~\n]*?\S)~(?!~)/', $excerpt['text'], $match)) {
            return ['extent' => strlen($match[0]), 'element' => ['name' => 'del',
                'handler' => ['function' => 'lineElements', 'argument' => $match[1], 'destination' => 'elements']]];
        }
        return parent::inlineStrikethrough($excerpt);
    }

    protected function li($lines)
    {
        if (!preg_match('/^\[([ xX])\](?:\s+|$)/', $lines[0] ?? '', $match)) {
            return parent::li($lines);
        }
        $lines[0] = substr($lines[0], strlen($match[0]));
        $attributes = ['type' => 'checkbox', 'disabled' => 'disabled'];
        if ($match[1] !== ' ') {
            $attributes['checked'] = 'checked';
        }
        $elements = parent::li($lines);
        array_unshift($elements, ['name' => 'input', 'attributes' => $attributes], ['text' => ' ']);
        return $elements;
    }

    protected function blockQuoteComplete($block)
    {
        $lines = $block['element']['handler']['argument'];
        if (preg_match('/^\[!(NOTE|TIP|IMPORTANT|WARNING|CAUTION)\]\s*$/i', $lines[0], $match)) {
            $kind = strtolower($match[1]);
            $block['element'] = [
                'name' => 'div', 'attributes' => ['class' => 'readme-alert readme-alert-' . $kind],
                'elements' => [
                    ['name' => 'strong', 'text' => ucfirst($kind)],
                    ['handler' => ['function' => 'linesElements', 'argument' => array_slice($lines, 1), 'destination' => 'elements']],
                ],
            ];
        }
        return $block;
    }

    protected function inlineMath($excerpt)
    {
        if (str_starts_with($excerpt['text'], '$$')) {
            if (preg_match('/^\$\$(.+?)\$\$/', $excerpt['text'], $match)) {
                return ['extent' => strlen($match[0]), 'element' => [
                    'name' => 'span', 'attributes' => ['class' => 'readme-math readme-math-display'], 'text' => $match[1],
                ]];
            }
            return ['extent' => 2, 'element' => ['text' => '$$']];
        }
        if (preg_match('/^\$(?![\s$])(.+?)(?<![\s\\\\])\$(?![\d$])/u', $excerpt['text'], $match)
            || preg_match('/^\\\\\((.+?)\\\\\)/', $excerpt['text'], $match)) {
            $tex = $match[1];
            if (strlen($tex) > 1 && $tex[0] === '`' && str_ends_with($tex, '`')) {
                $tex = substr($tex, 1, -1);
            }
            return ['extent' => strlen($match[0]), 'element' => [
                'name' => 'span', 'attributes' => ['class' => 'readme-math'], 'text' => $tex,
            ]];
        }
    }

    protected function blockFencedCodeComplete($block)
    {
        $block = parent::blockFencedCodeComplete($block);
        $code = $block['element']['element'];
        $language = $code['attributes']['class'] ?? '';
        if (in_array($language, ['language-math', 'language-mermaid'], true)) {
            // These have their own renderer. An ordinary pre > code would be
            // replaced asynchronously by Syntax while that renderer is loading.
            $block['element'] = ['name' => 'pre', 'text' => $code['text'],
                'attributes' => ['class' => $language === 'language-math' ? 'readme-math' : 'readme-mermaid']];
        }
        return $block;
    }

    protected function blockMarkup($Line)
    {
        if (preg_match('~^</?(?:details|summary|div|section|article|aside)(?=[\s>])~i', $Line['text'])) {
            $block = \Parsedown::blockMarkup($Line);
            if ($block !== null) {
                $block['markdownContainer'] = true;
                return $block;
            }
        }

        return parent::blockMarkup($Line);
    }

    protected function blockMarkupContinue($Line, array $Block)
    {
        return isset($Block['markdownContainer'])
            ? \Parsedown::blockMarkupContinue($Line, $Block)
            : parent::blockMarkupContinue($Line, $Block);
    }

    protected function blockMarkupComplete($Block)
    {
        // ParsedownExtra would close the opening fragment before its Markdown body.
        return isset($Block['markdownContainer']) ? $Block : parent::blockMarkupComplete($Block);
    }
}
