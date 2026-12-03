<?php

use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\PermissionAction;
use App\Enums\PredefinedRole;
use App\Models\Company;
use App\Models\ReportGroup;
use App\Models\User;
use App\Support\Access\Grant;
use Livewire\Livewire;

/*
 * A combined report group shows each company's full statements, so it needs
 * what the company's own statement pages need: financial reports, Print to
 * export, and the company's two-factor policy.
 */

beforeEach(function () {
    $this->own = Company::factory()->create();
    $this->other = Company::factory()->create();

    $this->groupFor = function (User $user): ReportGroup {
        $this->own->members()->syncWithoutDetaching([$user->id => ['role' => CompanyRole::Owner->value]]);
        $group = ReportGroup::create(['user_id' => $user->id, 'name' => 'Combined', 'currency_code' => 'CAD']);
        $group->companies()->attach([$this->own->id, $this->other->id]);

        return $group;
    };
});

it('refuses a role with some reports but not the financial ones', function (PredefinedRole $role) {
    $member = predefinedRoleMember($this->other, $role);
    $group = ($this->groupFor)($member);

    foreach (['trial-balance', 'balance-sheet', 'income-statement', 'cash-flow', 'edit'] as $page) {
        $this->actingAs($member)->get(route("report-groups.{$page}", ['reportGroup' => $group]))->assertForbidden();
    }

    expect(ReportGroup::canReportOn($member, $this->other))->toBeFalse();
})->with([PredefinedRole::Sales, PredefinedRole::PayrollManager, PredefinedRole::Purchasing]);

it('shows the statements to a member who may view them, and exports only with Print', function () {
    $viewer = grantedMember($this->other, [Activity::ReportsFinancial->value => Grant::partial(PermissionAction::View)]);
    $group = ($this->groupFor)($viewer);

    Livewire::actingAs($viewer)->test('pages::report-groups.trial-balance', ['reportGroup' => $group])
        ->assertOk()
        ->assertDontSee('exportCsv')
        ->call('exportCsv')
        ->assertForbidden();

    $printer = grantedMember($this->other, [Activity::ReportsFinancial->value => Grant::full()]);

    Livewire::actingAs($printer)->test('pages::report-groups.trial-balance', ['reportGroup' => ($this->groupFor)($printer)])
        ->call('exportCsv')
        ->assertFileDownloaded();
});

it('applies a member company\'s two-factor policy', function () {
    $user = User::factory()->create();
    $this->other->members()->attach($user, ['role' => CompanyRole::Owner->value]);
    $group = ($this->groupFor)($user);

    expect($group->isVisibleTo($user))->toBeTrue();

    $this->other->update(['require_two_factor' => true]);

    expect($group->fresh()->isVisibleTo($user))->toBeFalse();
});
