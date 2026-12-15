<?php

use App\Services\Access;
use App\Support\Icons;
use Illuminate\Support\HtmlString;

if (! function_exists('icon')) {
    function icon(string $name, int $size = 16, string $class = ''): HtmlString
    {
        return Icons::icon($name, $size, $class);
    }
}

if (! function_exists('tip')) {
    function tip(string $text): HtmlString
    {
        return Icons::tip($text);
    }
}

if (! function_exists('tpm_user')) {
    /** The signed-in person, or null. */
    function tpm_user(): ?array
    {
        return app(Access::class)->user();
    }
}

if (! function_exists('tpm_role')) {
    /** viewer | supervisor | admin, or '' when signed out. */
    function tpm_role(): string
    {
        return app(Access::class)->roleOf(tpm_user());
    }
}
