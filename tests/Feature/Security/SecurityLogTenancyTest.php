<?php

use App\Enums\CompanyRole;
use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use Livewire\Livewire;

/*
 * A security log row is filed under the organization the event happened in, and
 * an organization reads only rows about itself.
 */

beforeEach(function () {
    $this->a = Company::factory()->create(['name' => 'Alpha']);
    $this->b = Company::factory()->create(['name' => 'Bravo']);
    $this->user = User::factory()->create();
    $this->user->companyMemberships()->delete(); // the factory's personal company
    $this->a->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->recorder = app(SecurityLogRecorder::class);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('files an event under the organization it happened in, not the one last opened', function () {
    $this->b->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->user->forceFill(['current_company_id' => $this->a->id])->save();

    $row = $this->recorder->record(SecurityEvent::ApiKeyCreated, $this->user, metadata: ['company_id' => $this->b->id], company: $this->b);
    expect($row->company_id)->toBe($this->b->id);

    expect($this->recorder->record(SecurityEvent::RoleUpdated, $this->user)->company_id)->toBeNull();
});

it('files an account event only when the person is in one organization', function () {
    expect($this->recorder->record(SecurityEvent::LoginSucceeded, $this->user)->company_id)->toBe($this->a->id);

    $this->b->members()->attach($this->user, ['role' => CompanyRole::Accountant->value]);

    expect($this->recorder->record(SecurityEvent::LoginSucceeded, $this->user)->company_id)->toBeNull();
});

it('never files what the platform operator did under an organization', function () {
    expect($this->recorder->record(SecurityEvent::UserDisabled, $this->user, metadata: ['actor' => 'ops@example.com', 'reason' => 'x'])->company_id)->toBeNull();
});

it('records the organization at every place that knows it', function () {
    $offenders = [];

    foreach ([...glob(app_path('Actions/Access/*.php')), ...glob(app_path('Actions/Companies/Members/*.php'))] as $file) {
        $source = file_get_contents($file);

        preg_match_all('/recorder->record\(.*?\);/s', $source, $calls);

        foreach ($calls[0] as $call) {
            if (! str_contains($call, 'company: $company')) {
                $offenders[] = basename($file);
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('hides rows about other organizations and the operator, and private metadata', function () {
    $this->actingAs($this->user);
    app()->instance('current_company', $this->a);

    foreach ([
        [SecurityEvent::CompanySwitched, ['from_company_slug' => 'secret-other-org', 'to_company_slug' => $this->a->slug], $this->a->id],
        [SecurityEvent::RoleCreated, ['company_id' => $this->b->id, 'role_name' => 'Bravo only'], $this->a->id],
        [SecurityEvent::UserDisabled, ['actor' => 'ops@example.com', 'reason' => 'Fraud review'], $this->a->id],
        [SecurityEvent::RoleDeleted, ['company_id' => $this->b->id, 'role_name' => 'Filed under Bravo'], $this->b->id],
        [SecurityEvent::RoleUpdated, ['company_id' => $this->a->id, 'role_name' => 'Alpha role'], $this->a->id],
    ] as [$event, $metadata, $companyId]) {
        SecurityLog::query()->create(['recorded_at' => now(), 'user_id' => $this->user->id, 'company_id' => $companyId, 'event' => $event->value, 'metadata' => $metadata]);
    }

    Livewire::test('pages::reports.audit-log', ['company' => $this->a])
        ->set('view', 'security')
        ->assertSee('Alpha role')
        ->assertDontSee('secret-other-org')
        ->assertDontSee('Bravo only')
        ->assertDontSee('Filed under Bravo')
        ->assertDontSee('Fraud review')
        ->assertDontSee('ops@example.com');
});
