<?php

use App\Mcp\Servers\BusinessActionsServer;
use App\Mcp\Servers\BusinessQaServer;
use Laravel\Mcp\Facades\Mcp;

/*
|--------------------------------------------------------------------------
| MCP Servers
|--------------------------------------------------------------------------
|
| The Business Q&A server lets owners ask plain-language questions about their
| company's finances from an MCP client (e.g. Claude Desktop). Two connection
| methods are supported:
|
| 1. API key (mcp/business) — `auth.api_key` binds current_company + current_api_key
|    from a company-scoped key. Simple; the client sends a static bearer token.
|
| 2. OAuth (mcp/business/{company}) — `auth:api` (Passport) authenticates the staff
|    user via the authorization-code + PKCE flow; `mcp.company` then resolves the
|    {company} slug from the URL and binds current_company after verifying the user
|    is a member. This is the one-click connector path for Claude Desktop / claude.ai.
|
| Per-tool ability checks handle scope granularity, since one web route can't vary
| middleware per tool.
|
| With `api` in TWO_FACTOR_REQUIRED_FOR, the OAuth path needs two-factor
| authentication: the consent screen and its approval on the signed-in account
| (AppServiceProvider::configurePassport), and every request on it and on the
| organization's owner (`mcp.company`). Creating an API key is gated where keys
| are made (Settings → Security).
|
| `ai.enabled` refuses every route here for an organization that has turned AI
| features off on its settings page. It reads the organization the auth
| middleware bound, so it stays last in each list.
|
*/

// NOTE: OAuth discovery + dynamic client registration (Mcp::oauthRoutes()) is
// registered in AppServiceProvider::boot(), not here — it requires Passport's
// routes to already exist, and this file is loaded before the Passport service
// provider boots.

Mcp::web('mcp/business', BusinessQaServer::class)
    ->middleware(['throttle:mcp', 'auth.api_key', 'ai.enabled']);

Mcp::web('mcp/business/{company}', BusinessQaServer::class)
    ->middleware(['throttle:mcp', 'auth:api', 'mcp.company', 'ai.enabled']);

// Agentic (write-enabled) server: the propose→confirm tools. Same two
// connection methods as the Q&A server; authorization is per-tool
// (requireAbility / requireSection) plus the doubly-opt-in gate (operator
// MCP_WRITE_ENABLED + per-company settings.mcp.agentic_writes), so the only
// route middleware beyond the auth binding is the organization's AI switch.
Mcp::web('mcp/business-actions', BusinessActionsServer::class)
    ->middleware(['throttle:mcp', 'auth.api_key', 'ai.enabled']);

Mcp::web('mcp/business-actions/{company}', BusinessActionsServer::class)
    ->middleware(['throttle:mcp', 'auth:api', 'mcp.company', 'ai.enabled']);
