<?php

namespace App\Core\Contracts;

/**
 * Lets the web orders module check and react to the website link settings
 * (website URL and integration token) without core code depending on it.
 * Bound only when the web orders module provides it.
 */
interface WebsiteLink
{
    public const UNREACHABLE = 'تعذر الوصول للموقع.';

    public const BAD_TOKEN = 'رمز الربط غير صحيح.';

    /**
     * Test the given URL and token against the website. Null when the website
     * answered and accepted the token; otherwise the reason to show the user.
     */
    public function verify(string $websiteUrl, string $token): ?string;

    /**
     * Called after the website settings were saved: resumes a paused sync.
     */
    public function settingsSaved(): void;
}
