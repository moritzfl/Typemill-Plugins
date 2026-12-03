<?php

namespace Plugins\readmemd\Models;

use Typemill\Extensions\ParsedownExtension;

/** GitHub resumes Markdown after a blank line inside an HTML container. */
class ReadmeMarkdown extends ParsedownExtension
{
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
