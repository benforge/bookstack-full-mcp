<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

final class Html
{
    public static function csrfToken(string $html): string
    {
        if (preg_match('/name="_token"\s+value="([^"]+)"/', $html, $match) !== 1) {
            throw new RuntimeException('No CSRF token in the page.');
        }

        return html_entity_decode($match[1]);
    }

    /**
     * Finds the consent form marked with data-decision="approve" or "deny".
     */
    public static function decisionForm(string $html, string $decision): ?Form
    {
        $pattern = '/<form\b([^>]*\bdata-decision="' . preg_quote($decision, '/') . '"[^>]*)>(.*?)<\/form>/s';

        if (preg_match($pattern, $html, $match) !== 1) {
            return null;
        }

        if (preg_match('/\baction="([^"]*)"/', $match[1], $action) !== 1) {
            throw new RuntimeException('The consent form has no action.');
        }

        preg_match_all('/<input\b[^>]*\bname="([^"]*)"[^>]*\bvalue="([^"]*)"[^>]*>/', $match[2], $inputs, PREG_SET_ORDER);

        $fields = [];

        foreach ($inputs as $input) {
            $fields[html_entity_decode($input[1])] = html_entity_decode($input[2]);
        }

        return new Form(html_entity_decode($action[1]), $fields);
    }
}
