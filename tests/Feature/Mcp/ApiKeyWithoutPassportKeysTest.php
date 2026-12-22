<?php

declare(strict_types=1);

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\McpProposalStatus;
use App\Enums\Section;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\McpWriteProposal;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

/**
 * An installation that only connects assistants with API keys never generates
 * Passport's signing keys, and asking the `api` guard for its user there throws
 * "Invalid key supplied". So a request an API key signed in must never ask it.
 * And whichever way a request came in, only that way decides what it may do.
 */
beforeEach(function () {
    $this->company = Company::factory()->create(['settings' => ['mcp' => ['agentic_writes' => true]]]);
    config(['mcp.write_enabled' => true]);

    $this->passportKeyPath = Passport::$keyPath;
});

afterEach(function () {
    if (Passport::$keyPath !== $this->passportKeyPath) {
        File::deleteDirectory(Passport::$keyPath);
    }

    Passport::$keyPath = $this->passportKeyPath;
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/** Point Passport at a folder with no keys in it, as on a fresh server. */
function removePassportKeys(): void
{
    $empty = storage_path('framework/testing/no-passport-keys-'.bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($empty);

    Passport::loadKeysFrom($empty);
    config(['passport.private_key' => null, 'passport.public_key' => null]);
}

/** @param  list<string>|null  $sections  a Custom member's sections; null makes an Owner */
function mcpMember(Company $company, ?array $sections = null): User
{
    $user = User::factory()->create();
    $company->memberships()->create($sections === null
        ? ['user_id' => $user->id, 'role' => CompanyRole::Owner]
        : ['user_id' => $user->id, 'role' => CompanyRole::Custom, 'sections' => $sections]);

    return $user;
}

/**
 * @param  array<string, mixed>  $arguments
 * @param  array<string, string>  $headers
 */
function callMcpTool(string $path, string $tool, array $arguments = [], array $headers = []): TestResponse
{
    return test()->postJson($path, [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments],
    ], ['Accept' => 'application/json, text/event-stream', ...$headers]);
}

it('really has no Passport keys to read here', function () {
    removePassportKeys();

    expect(fn () => Auth::guard('api')->user())->toThrow(LogicException::class, 'Invalid key supplied');
});

it('answers a read tool for an API key when the Passport keys were never generated', function () {
    removePassportKeys();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Assistant', mcpMember($this->company)->id);

    callMcpTool('/mcp/business', 'financial-summary-tool', ['period' => 'ytd'], ['Authorization' => "Bearer {$plain}"])
        ->assertOk()
        ->assertJsonPath('result.isError', false);
});

it('still caps the API key at its creator when the Passport keys were never generated', function () {
    removePassportKeys();
    $creator = mcpMember($this->company, [Section::Banking->value]);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Assistant', $creator->id);

    $response = callMcpTool('/mcp/business', 'financial-summary-tool', ['period' => 'ytd'], ['X-Api-Key' => $plain])
        ->assertOk()
        ->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0.text'))->toContain('do not have access');
});

it('proposes and confirms a write for an API key when the Passport keys were never generated', function () {
    removePassportKeys();
    ['key' => $key, 'plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Assistant', mcpMember($this->company)->id);

    app()->instance('current_company', $this->company);
    $customer = Contact::factory()->customer()->create();
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->selectableForItemAccount()->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $headers = ['Authorization' => "Bearer {$plain}"];

    callMcpTool('/mcp/business-actions', 'propose-invoice-tool', [
        'contact_id' => $customer->id,
        'invoice_date' => '2026-03-01',
        'lines' => [['account' => $income->id, 'description' => 'Consulting', 'quantity' => 1, 'unit_price' => 500]],
    ], $headers)->assertOk()->assertJsonPath('result.isError', false);

    $proposal = McpWriteProposal::query()->sole();
    expect($proposal->company_api_key_id)->toBe($key->id)
        ->and($proposal->user_id)->toBeNull();

    callMcpTool('/mcp/business-actions', 'confirm-proposal-tool', ['token' => $proposal->idempotency_key], $headers)
        ->assertOk()
        ->assertJsonPath('result.isError', false);

    expect($proposal->refresh()->status)->toBe(McpProposalStatus::Confirmed)
        ->and(JournalEntry::query()->count())->toBe(1);
});

it('goes by the API key alone when an OAuth user is also at hand', function () {
    $narrow = mcpMember($this->company, [Section::Banking->value]);
    $owner = mcpMember($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Banking key', $narrow->id);

    // The Owner could see it; the key's creator can't.
    Passport::actingAs($owner, ['mcp:use']);

    callMcpTool('/mcp/business', 'financial-summary-tool', ['period' => 'ytd'], ['X-Api-Key' => $plain])
        ->assertJsonPath('result.isError', true);
});

it('limits an OAuth request to its user, whatever API key it sends or an earlier request left behind', function () {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Owner key', mcpMember($this->company)->id);

    // Leaves current_api_key bound in this container, as a long-lived worker might.
    callMcpTool('/mcp/business', 'financial-summary-tool', ['period' => 'ytd'], ['X-Api-Key' => $plain])
        ->assertJsonPath('result.isError', false);
    expect(app()->bound('current_api_key'))->toBeTrue();

    $path = "/mcp/business/{$this->company->slug}";

    Passport::actingAs(mcpMember($this->company, [Section::Banking->value]), ['mcp:use']);
    $denied = callMcpTool($path, 'financial-summary-tool', ['period' => 'ytd'], ['X-Api-Key' => $plain])
        ->assertOk()
        ->assertJsonPath('result.isError', true);
    expect($denied->json('result.content.0.text'))->toContain('do not have access');

    Passport::actingAs(mcpMember($this->company, [Section::Reports->value]), ['mcp:use']);
    callMcpTool($path, 'financial-summary-tool', ['period' => 'ytd'])
        ->assertJsonPath('result.isError', false);
});

it('attributes an OAuth proposal to its user, not to an API key left behind', function () {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Owner key', mcpMember($this->company)->id);
    callMcpTool('/mcp/business', 'financial-summary-tool', [], ['X-Api-Key' => $plain])->assertOk();

    $customer = Contact::factory()->customer()->create();
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->selectableForItemAccount()->orderBy('code')->firstOrFail();
    $arguments = [
        'contact_id' => $customer->id,
        'invoice_date' => '2026-03-01',
        'lines' => [['account' => $income->id, 'description' => 'Consulting', 'quantity' => 1, 'unit_price' => 500]],
    ];
    $path = "/mcp/business-actions/{$this->company->slug}";

    Passport::actingAs(mcpMember($this->company, [Section::Reports->value]), ['mcp:use']);
    callMcpTool($path, 'propose-invoice-tool', $arguments)->assertJsonPath('result.isError', true);
    expect(McpWriteProposal::query()->count())->toBe(0);

    $owner = mcpMember($this->company);
    Passport::actingAs($owner, ['mcp:use']);
    callMcpTool($path, 'propose-invoice-tool', $arguments)->assertJsonPath('result.isError', false);

    $proposal = McpWriteProposal::query()->sole();
    expect($proposal->user_id)->toBe($owner->id)
        ->and($proposal->company_api_key_id)->toBeNull();
});
