<?php

declare(strict_types=1);

namespace App\Views;

/** Renders the OAuth authorize confirmation form (plain HTML, inline CSS, no JS). */
class McpAuthorizeView extends View
{
    /** @param array<string, mixed> $view */
    public static function authorize_html(array $view): string
    {
        return self::render('mcp/authorize', $view);
    }
}
