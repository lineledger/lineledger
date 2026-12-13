<?php

namespace App\Support\Mcp;

use App\Models\Company;
use App\Support\Http\CanonicalUrl;

/**
 * The addresses an AI assistant connects to (routes/ai.php), on APP_URL's
 * host whatever host the page was opened on. The OAuth URLs carry the
 * organization's slug; the API-key URLs don't, because the key names the
 * organization. Shown on the organization's edit page and on /docs/mcp.
 */
final class ConnectorUrls
{
    /** Business Q&A over OAuth: what a one-click connector (Claude) takes. */
    public static function questions(Company $company): string
    {
        return CanonicalUrl::to('/mcp/business/'.$company->slug);
    }

    /** Business Actions (propose → confirm writes) over OAuth. */
    public static function actions(Company $company): string
    {
        return CanonicalUrl::to('/mcp/business-actions/'.$company->slug);
    }

    /** Business Q&A for a client that sends an API key. */
    public static function questionsWithApiKey(): string
    {
        return CanonicalUrl::to('/mcp/business');
    }

    /** Business Actions for a client that sends an API key. */
    public static function actionsWithApiKey(): string
    {
        return CanonicalUrl::to('/mcp/business-actions');
    }

    /** Whether the write-enabled server would accept proposals for this organization. */
    public static function actionsAvailable(Company $company): bool
    {
        return (bool) config('mcp.write_enabled', false) && $company->agenticWritesEnabled();
    }
}
