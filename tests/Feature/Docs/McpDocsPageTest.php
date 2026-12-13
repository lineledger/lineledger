<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use App\Support\Mcp\ConnectorUrls;
use Livewire\Livewire;

/*
 * /docs/mcp: the MCP half of the old API page, with the signed-in person's own
 * server URLs and the Claude connector steps; and the Connect an AI assistant
 * box on the organization's edit page that hands over the same URL.
 */

beforeEach(function () {
    config(['app.url' => 'https://ledger.example.com']);
    $this->owner = User::factory()->create();
    $this->company = Company::factory()->create(['name' => 'Maple Leaf Consulting', 'slug' => 'maple-leaf']);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('builds connector URLs on APP_URL, whatever host the page was opened on', function () {
    expect(ConnectorUrls::questions($this->company))->toBe('https://ledger.example.com/mcp/business/maple-leaf')
        ->and(ConnectorUrls::actions($this->company))->toBe('https://ledger.example.com/mcp/business-actions/maple-leaf')
        ->and(ConnectorUrls::questionsWithApiKey())->toBe('https://ledger.example.com/mcp/business');
});

it('shows the signed-in person their own organizations\' server URLs and the Claude steps', function () {
    $other = Company::factory()->create(['slug' => 'not-mine']);

    $this->actingAs($this->owner)->get(route('docs.mcp'))
        ->assertOk()
        ->assertSee('https://ledger.example.com/mcp/business/maple-leaf')
        ->assertDontSee('/mcp/business/not-mine')
        ->assertSeeText('Add LineLedger to Claude')
        ->assertSeeText('Select Add, then Add custom connector.')
        ->assertSeeText('Business Q&A MCP server')
        ->assertSeeText('Agentic writes: let an assistant draft documents')
        ->assertSee(route('docs.api'), escape: false);
});

it('says so instead of giving a URL for an organization with AI features off', function () {
    $this->company->setAiState(['enabled' => false]);

    $this->actingAs($this->owner)->get(route('docs.mcp'))
        ->assertOk()
        ->assertDontSee('https://ledger.example.com/mcp/business/maple-leaf')
        ->assertSeeText('AI features are off for this organization, so assistants cannot connect to it.');
});

it('keeps the REST page to REST and points assistants at the MCP page', function () {
    $this->actingAs($this->owner)->get(route('docs.api'))
        ->assertOk()
        ->assertSeeText('Connecting an AI assistant?')
        ->assertSee(route('docs.mcp'), escape: false)
        ->assertDontSeeText('Business Q&A MCP server');
});

describe('the Connect an AI assistant box', function () {
    beforeEach(function () {
        $this->actingAs($this->owner);
        app()->instance('current_company', $this->company);
    });

    it('offers the read-only server URL to copy', function () {
        Livewire::test('pages::companies.edit', ['company' => $this->company])
            ->assertSeeText('Connect an AI assistant')
            ->assertSeeHtml('value="https://ledger.example.com/mcp/business/maple-leaf"')
            ->assertDontSeeHtml('/mcp/business-actions/maple-leaf')
            ->assertSeeHtml(route('docs.mcp'));
    });

    it('adds the write-enabled URL only once both write switches are on', function () {
        config(['mcp.write_enabled' => true]);

        Livewire::test('pages::companies.edit', ['company' => $this->company])
            ->assertDontSeeHtml('/mcp/business-actions/maple-leaf')
            ->set('agenticWrites', true)
            ->assertSeeHtml('value="https://ledger.example.com/mcp/business-actions/maple-leaf"');
    });

    it('hides the URLs while AI features are off', function () {
        Livewire::test('pages::companies.edit', ['company' => $this->company])
            ->set('aiFeatures', false)
            ->assertDontSeeHtml('value="https://ledger.example.com/mcp/business/maple-leaf"')
            ->assertSeeText('AI assistants cannot connect while AI features are off for this organization.');
    });
});
