<?php

use App\Actions\Companies\DeleteCompany;
use App\Enums\CompanyRole;
use App\Http\Middleware\RequireTwoFactorConfirmation;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

/*
|--------------------------------------------------------------------------
| A member without a current organization
|--------------------------------------------------------------------------
| The organization a person last used can be deleted while they belong to
| others. Pages outside an organization show its sidebar, whose links need one.
*/

beforeEach(function () {
    // A bookkeeper in two organizations, with none of their own.
    $this->user = User::factory()->create();
    $this->user->companies()->detach();
    $this->first = Company::factory()->create(['name' => 'Alder Books']);
    $this->second = Company::factory()->create(['name' => 'Birch Books']);
    foreach ([$this->first, $this->second] as $company) {
        $company->members()->attach($this->user, ['role' => CompanyRole::Admin->value]);
    }
    $this->user->forceFill(['current_company_id' => $this->second->id])->save();
    $this->user = $this->user->fresh();

    // What an earlier request of this process left must not stand in for it.
    URL::defaults(['company' => null]);
    $this->steppedUp = ['auth.password_confirmed_at' => now()->timestamp, RequireTwoFactorConfirmation::CONFIRMED_AT => now()->timestamp];
});

it('opens every page outside an organization', function (Closure $lose) {
    $lose($this);
    $this->actingAs($this->user->fresh());
    $opened = [];

    foreach (Route::getRoutes() as $route) {
        $page = $route->uri();
        if (! in_array('GET', $route->methods(), true) || ! (str_starts_with($page, 'docs/') || str_starts_with($page, 'settings/')) || str_contains($page, '{')) {
            continue;
        }

        URL::defaults(['company' => null]);
        $response = $this->withSession($this->steppedUp)->get("/{$page}");
        expect($response->status())->toBeLessThan(500, $page);
        $opened[$page] = $response->status();
    }

    expect($opened)->toHaveKeys(['docs/api', 'docs/customers', 'settings/profile', 'settings/security'])
        ->and(array_keys($opened, 200, true))->toContain('docs/api', 'docs/customers', 'settings/profile', 'settings/security')
        ->and($this->user->fresh()->current_company_id)->toBe($this->first->id);
})->with([
    'none is set' => [fn ($test) => $test->user->forceFill(['current_company_id' => null])->save()],
    'it was deleted and still pointed at' => [fn ($test) => $test->second->delete()],
]);

it('moves the other members of a deleted organization to another of theirs', function () {
    app(DeleteCompany::class)->handle($this->second);
    expect($this->user->fresh()->current_company_id)->toBe($this->first->id);

    app(DeleteCompany::class)->handle($this->first);
    expect($this->user->fresh()->current_company_id)->toBeNull();
});

it('logs someone in to another of their organizations, not to setting one up', function () {
    $this->second->delete();

    $this->post(route('login.store'), ['email' => $this->user->email, 'password' => 'password'])
        ->assertRedirect("/{$this->first->slug}/dashboard");
});

it('still sends someone with no organization to set one up', function () {
    $this->user->companies()->detach();
    $this->user->forceFill(['current_company_id' => null])->save();

    $this->actingAs($this->user->fresh())->get(route('docs.api'))->assertRedirect(route('welcome.create-company'));
});
