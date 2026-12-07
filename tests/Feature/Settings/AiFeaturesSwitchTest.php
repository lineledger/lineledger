<?php

use App\Enums\CompanyRole;
use App\Enums\InsightCategory;
use App\Enums\InsightSource;
use App\Enums\SecurityEvent;
use App\Jobs\Inbox\ProcessInboxItem;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\InboxItem;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\Inbox\OCR\Contracts\ReceiptIntelligence;
use App\Services\Insights\Contracts\InsightDetector;
use App\Services\Insights\Contracts\InsightNarrator;
use App\Services\Insights\DailyInsightGenerator;
use App\Services\Insights\InsightCandidate;
use App\Services\Insights\InsightSelector;
use App\Services\Insights\NarratedInsight;
use App\Services\Insights\NarrationContext;
use App\Services\Insights\TemplateInsightNarrator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Each organization has one master switch for AI (organization settings →
 * AI features), on by default. Off stops every AI feature for it, whatever
 * the feature's own opt-in says, and keeps those opt-ins for when it is turned
 * back on. The MCP half is in tests/Feature/Mcp/AiFeaturesOffTest.php; the
 * bank-import and category-suggestion halves sit with those features' tests.
 */

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->company = Company::factory()->create(['timezone' => 'UTC']);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    $this->owner->switchCompany($this->company);

    $this->actingAs($this->owner);
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

/** Turn on every operator-level AI switch, so each organization switch is offered. */
function aiSwitchOperatorOffersEverything(): void
{
    config([
        'services.anthropic.key' => 'test-key',
        'insights.ai.enabled' => true,
        'banking.statement_import.ai.enabled' => true,
        'inbox.ai.enabled' => true,
        'inbox.ai.driver' => 'http',
        'mcp.write_enabled' => true,
    ]);
}

/** Opt the organization in to all four AI features. */
function aiSwitchOptInToEverything(Company $company): void
{
    $company->setInsightsState(['ai_narration' => true]);
    $company->setInboxState(['ocr_enabled' => true]);
    $company->setBankingState(['ai_import' => true]);
    $company->setMcpState(['agentic_writes' => true]);
}

describe('the setting', function () {
    it('is on until someone turns it off', function () {
        expect($this->company->aiFeaturesEnabled())->toBeTrue();
    });

    it('overrides every AI opt-in while off, and keeps them for when it is back on', function () {
        aiSwitchOptInToEverything($this->company);

        expect($this->company->insightsAiNarrationEnabled())->toBeTrue()
            ->and($this->company->inboxOcrEnabled())->toBeTrue()
            ->and($this->company->bankImportAiEnabled())->toBeTrue()
            ->and($this->company->agenticWritesEnabled())->toBeTrue();

        $this->company->setAiState(['enabled' => false]);
        $off = $this->company->fresh();

        expect($off->aiFeaturesEnabled())->toBeFalse()
            ->and($off->insightsAiNarrationEnabled())->toBeFalse()
            ->and($off->inboxOcrEnabled())->toBeFalse()
            ->and($off->bankImportAiEnabled())->toBeFalse()
            ->and($off->agenticWritesEnabled())->toBeFalse()
            // The choices themselves are untouched.
            ->and($off->insightsAiNarrationOptedIn())->toBeTrue()
            ->and($off->inboxOcrOptedIn())->toBeTrue()
            ->and($off->bankImportAiOptedIn())->toBeTrue()
            ->and($off->agenticWritesOptedIn())->toBeTrue();

        $off->setAiState(['enabled' => true]);
        $on = $this->company->fresh();

        expect($on->insightsAiNarrationEnabled())->toBeTrue()
            ->and($on->inboxOcrEnabled())->toBeTrue()
            ->and($on->bankImportAiEnabled())->toBeTrue()
            ->and($on->agenticWritesEnabled())->toBeTrue();
    });

    it('never turns a feature on by itself', function () {
        // On, with nothing opted in: every feature is still off.
        expect($this->company->aiFeaturesEnabled())->toBeTrue()
            ->and($this->company->insightsAiNarrationEnabled())->toBeFalse()
            ->and($this->company->inboxOcrEnabled())->toBeFalse()
            ->and($this->company->bankImportAiEnabled())->toBeFalse()
            ->and($this->company->agenticWritesEnabled())->toBeFalse();
    });
});

describe('the organization settings page', function () {
    it('shows the switch on, even when the server has no AI configured', function () {
        Livewire::test('pages::companies.edit', ['company' => $this->company])
            ->assertSee('Allow AI features')
            ->assertSet('aiFeatures', true);
    });

    it('lets an owner turn AI features off and back on, and logs each change', function () {
        Livewire::test('pages::companies.edit', ['company' => $this->company])
            ->set('aiFeatures', false)
            ->assertSet('aiFeatures', false);

        expect($this->company->fresh()->aiFeaturesEnabled())->toBeFalse();

        // Re-mount from a fresh model: mount() reads the saved flag.
        Livewire::test('pages::companies.edit', ['company' => $this->company->fresh()])
            ->assertSet('aiFeatures', false)
            ->set('aiFeatures', true);

        expect($this->company->fresh()->aiFeaturesEnabled())->toBeTrue();

        $logged = SecurityLog::query()
            ->where('event', SecurityEvent::AiFeaturesSettingChanged->value)
            ->where('company_id', $this->company->id)
            ->orderBy('id')
            ->get();

        // Key by key: MySQL's JSON column does not keep the order they were written in.
        expect($logged)->toHaveCount(2)
            ->and($logged[0]->user_id)->toBe($this->owner->id)
            ->and($logged[0]->metadata['from'])->toBeTrue()
            ->and($logged[0]->metadata['to'])->toBeFalse()
            ->and($logged[1]->metadata['from'])->toBeFalse()
            ->and($logged[1]->metadata['to'])->toBeTrue();
    });

    it('leaves the other settings as they were', function () {
        aiSwitchOptInToEverything($this->company);
        $this->company->setTransactionDeletionAllowed(false);

        Livewire::test('pages::companies.edit', ['company' => $this->company->fresh()])
            ->set('aiFeatures', false);

        $fresh = $this->company->fresh();

        expect($fresh->aiFeaturesEnabled())->toBeFalse()
            ->and($fresh->insightsAiNarrationOptedIn())->toBeTrue()
            ->and($fresh->inboxOcrOptedIn())->toBeTrue()
            ->and($fresh->bankImportAiOptedIn())->toBeTrue()
            ->and($fresh->agenticWritesOptedIn())->toBeTrue()
            ->and($fresh->allowsTransactionDeletion())->toBeFalse();
    });

    it('keeps a member who can’t change settings from flipping it', function () {
        $member = User::factory()->create();
        $this->company->members()->attach($member, ['role' => CompanyRole::Custom->value]);
        $this->actingAs($member);

        Livewire::test('pages::companies.edit', ['company' => $this->company])
            ->set('aiFeatures', false)
            ->assertForbidden();

        expect($this->company->fresh()->aiFeaturesEnabled())->toBeTrue()
            ->and(SecurityLog::query()->where('event', SecurityEvent::AiFeaturesSettingChanged->value)->exists())->toBeFalse();
    });

    it('greys out the AI opt-ins while AI features are off', function () {
        aiSwitchOperatorOffersEverything();

        $on = Livewire::test('pages::companies.edit', ['company' => $this->company])
            ->assertDontSee('Not in effect while AI features are off for this organization.')
            ->html();

        expect(fluxSwitchRendersDisabled($on, 'company-insights-ai-input'))->toBeFalse()
            ->and(fluxSwitchRendersDisabled($on, 'company-bank-import-ai-input'))->toBeFalse()
            ->and(fluxSwitchRendersDisabled($on, 'company-agentic-writes-input'))->toBeFalse()
            ->and(fluxSwitchRendersDisabled($on, 'company-ai-features-input'))->toBeFalse();

        $this->company->setAiState(['enabled' => false]);

        $off = Livewire::test('pages::companies.edit', ['company' => $this->company->fresh()])
            ->assertSee('Not in effect while AI features are off for this organization.')
            ->html();

        expect(fluxSwitchRendersDisabled($off, 'company-insights-ai-input'))->toBeTrue()
            ->and(fluxSwitchRendersDisabled($off, 'company-bank-import-ai-input'))->toBeTrue()
            ->and(fluxSwitchRendersDisabled($off, 'company-agentic-writes-input'))->toBeTrue()
            // The master switch itself always works.
            ->and(fluxSwitchRendersDisabled($off, 'company-ai-features-input'))->toBeFalse();
    });

    it('shows a saved opt-in as on, and still lets it be turned off, while AI features are off', function () {
        aiSwitchOperatorOffersEverything();
        aiSwitchOptInToEverything($this->company);
        $this->company->setAiState(['enabled' => false]);

        $component = Livewire::test('pages::companies.edit', ['company' => $this->company->fresh()])
            ->assertSet('insightsAiNarration', true)
            ->assertSet('bankImportAi', true)
            ->assertSet('agenticWrites', true);

        expect(fluxSwitchRendersDisabled($component->html(), 'company-insights-ai-input'))->toBeFalse()
            ->and(fluxSwitchRendersDisabled($component->html(), 'company-bank-import-ai-input'))->toBeFalse()
            ->and(fluxSwitchRendersDisabled($component->html(), 'company-agentic-writes-input'))->toBeFalse();

        $component
            ->set('insightsAiNarration', false)
            ->set('bankImportAi', false)
            ->set('agenticWrites', false);

        $fresh = $this->company->fresh();

        expect($fresh->insightsAiNarrationOptedIn())->toBeFalse()
            ->and($fresh->bankImportAiOptedIn())->toBeFalse()
            ->and($fresh->agenticWritesOptedIn())->toBeFalse();
    });

    it('refuses a request that opts in to an AI feature while AI features are off', function (string $property, string $reader) {
        aiSwitchOperatorOffersEverything();
        $this->company->setAiState(['enabled' => false]);

        Livewire::test('pages::companies.edit', ['company' => $this->company->fresh()])
            ->set($property, true)
            ->assertSet($property, false);

        expect($this->company->fresh()->{$reader}())->toBeFalse();
    })->with([
        'daily insight' => ['insightsAiNarration', 'insightsAiNarrationOptedIn'],
        'bank import' => ['bankImportAi', 'bankImportAiOptedIn'],
        'assistant writes' => ['agenticWrites', 'agenticWritesOptedIn'],
    ]);
});

describe('receipt reading (Settings → Inbox email)', function () {
    beforeEach(fn () => aiSwitchOperatorOffersEverything());

    it('greys out the switch and says why while AI features are off', function () {
        $on = Livewire::test('pages::settings.inbox-email')
            ->assertDontSee('Not in effect while AI features are off for this organization.');

        expect(fluxSwitchRendersDisabled($on->html(), 'ocr-enabled'))->toBeFalse();

        $this->company->setAiState(['enabled' => false]);

        $off = Livewire::test('pages::settings.inbox-email')
            ->assertSee('Not in effect while AI features are off for this organization.')
            ->assertSee('Open organization settings');

        expect(fluxSwitchRendersDisabled($off->html(), 'ocr-enabled'))->toBeTrue();
    });

    it('refuses to turn receipt reading on while AI features are off', function () {
        $this->company->setAiState(['enabled' => false]);

        Livewire::test('pages::settings.inbox-email')
            ->set('ocrEnabled', true)
            ->call('saveOcr')
            ->assertSet('ocrEnabled', false);

        expect($this->company->fresh()->inboxOcrOptedIn())->toBeFalse();
    });

    it('shows a saved choice as on and still lets it be turned off while AI features are off', function () {
        $this->company->setInboxState(['ocr_enabled' => true]);
        $this->company->setAiState(['enabled' => false]);

        $component = Livewire::test('pages::settings.inbox-email')->assertSet('ocrEnabled', true);

        expect(fluxSwitchRendersDisabled($component->html(), 'ocr-enabled'))->toBeFalse();

        $component->set('ocrEnabled', false)->call('saveOcr');

        expect($this->company->fresh()->inboxOcrOptedIn())->toBeFalse();
    });
});

describe('what stops', function () {
    beforeEach(function () {
        CarbonImmutable::setTestNow('2026-06-27 12:00:00');
        aiSwitchOptInToEverything($this->company);
    });

    it('writes the daily insight from the template while AI features are off', function () {
        $ai = new class implements InsightNarrator
        {
            public int $calls = 0;

            public function narrate(array $candidates, NarrationContext $context): NarratedInsight
            {
                $this->calls++;

                return new NarratedInsight($candidates[0]->key, 'AI headline', 'AI body', InsightSource::Ai);
            }
        };

        $detector = new class implements InsightDetector
        {
            public function key(): string
            {
                return 'ai-switch-test';
            }

            public function category(): InsightCategory
            {
                return InsightCategory::Hygiene;
            }

            public function detect(Company $company, CarbonImmutable $today): array
            {
                return [new InsightCandidate(key: 'ai-switch-test', category: InsightCategory::Hygiene, score: 80, facts: [], headline: 'Template headline', body: 'Template body', urgent: false)];
            }

            public function cta(Company $company): ?array
            {
                return null;
            }
        };

        $generator = fn () => new DailyInsightGenerator(narrator: $ai, template: new TemplateInsightNarrator, selector: new InsightSelector, detectors: [$detector]);

        $this->company->setAiState(['enabled' => false]);
        $company = $this->company->fresh();

        $insight = $generator()->generate($company, $company->currentDateTime());

        expect($insight->source)->toBe(InsightSource::Template)
            ->and($ai->calls)->toBe(0);

        $insight->delete();
        $company->setAiState(['enabled' => true]);

        expect($generator()->generate($company->fresh(), $company->currentDateTime())->source)->toBe(InsightSource::Ai)
            ->and($ai->calls)->toBe(1);
    });

    it('leaves an inbox document for manual review while AI features are off', function () {
        Storage::fake('local');

        $ocr = new class implements ReceiptIntelligence
        {
            public int $calls = 0;

            public function isEnabled(): bool
            {
                return true;
            }

            public function extract(string $absolutePath, string $mime): ?array
            {
                $this->calls++;

                return ['vendor' => 'Staples', 'amount_cents' => 4250];
            }

            public function lastError(): ?string
            {
                return null;
            }
        };

        $stage = function (): InboxItem {
            $item = InboxItem::create(['source' => 'upload', 'status' => 'pending', 'original_filename' => 'receipt.pdf', 'mime' => 'application/pdf', 'created_by_user_id' => $this->owner->id]);
            $path = 'attachments/'.$this->company->id.'/inbox_items/'.$item->id.'/'.Str::ulid().'.pdf';
            Storage::disk('local')->put($path, '%PDF-1.4 receipt');
            $attachment = Attachment::create([
                'attachable_type' => $item->getMorphClass(), 'attachable_id' => $item->id, 'disk' => 'local', 'path' => $path,
                'original_filename' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 16, 'uploaded_by_id' => $this->owner->id,
            ]);
            $item->forceFill(['attachment_id' => $attachment->id])->save();

            return $item;
        };

        $this->company->setAiState(['enabled' => false]);

        // The job is handed its intelligence before it binds the organization.
        $first = $stage->call($this);
        app()->forgetInstance('current_company');
        (new ProcessInboxItem($first->id))->handle($ocr);

        expect($ocr->calls)->toBe(0)
            ->and($first->fresh()->status->value)->toBe('needs_review')
            ->and($first->fresh()->extracted)->toBeNull();

        $this->company->fresh()->setAiState(['enabled' => true]);
        app()->instance('current_company', $this->company);
        $second = $stage->call($this);
        app()->forgetInstance('current_company');
        (new ProcessInboxItem($second->id))->handle($ocr);

        expect($ocr->calls)->toBe(1)
            ->and($second->fresh()->extracted['vendor'])->toBe('Staples');
    });
});
