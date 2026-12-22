<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Passport\ClientRepository;

function mcpConsentUrl(): string
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['http://localhost/callback'], false);

    return '/oauth/authorize?'.http_build_query([
        'client_id' => $client->getKey(),
        'redirect_uri' => 'http://localhost/callback',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'x',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]);
}

it('shows the MCP consent screen in English', function () {
    $this->actingAs(User::factory()->create(['locale' => 'en']))
        ->get(mcpConsentUrl())
        ->assertOk()
        ->assertSee('<html lang="en"', escape: false)
        ->assertSeeInOrder(['Authorize Claude', 'This application will be able to:', 'Use available MCP functionality.', 'Logged in as:', 'Permissions:', 'Use MCP server', 'Cancel', 'Authorize']);
});

it('shows the MCP consent screen in the language of the person signed in', function () {
    // Loaded here so the test is about the screen, not the French wording
    // (addLines() can't take a key with a period in it, so that one is left out).
    $keys = ['Authorize application', 'Authorize :client', 'This application will be able to:', 'Logged in as:', 'Permissions:', 'Use MCP server', 'Cancel', 'Authorize', 'Authorizing…'];
    app('translator')->addLines(collect($keys)->mapWithKeys(fn (string $key): array => ['*.'.$key => '[fr] '.$key])->all(), 'fr');

    $page = $this->actingAs(User::factory()->create(['locale' => 'fr']))
        ->get(mcpConsentUrl())
        ->assertOk()
        ->assertSee('<html lang="fr"', escape: false)
        ->assertSee('[fr] Authorize Claude');

    foreach (array_diff($keys, ['Authorize :client', 'Authorizing…']) as $key) {
        $page->assertSee('[fr] '.$key);
    }

    // The button's text while the form is on its way, set by the script.
    $page->assertSee("'[fr] Authorizing…'", escape: false);
});
