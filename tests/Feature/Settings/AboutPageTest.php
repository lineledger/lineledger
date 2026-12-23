<?php

use App\Models\User;
use App\Services\Updates\ReleaseChecker;
use App\Support\AppVersion;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['version.app' => '1.6.0-rc.2', 'version.released' => '2026-12-20', 'version.channel' => null, 'version.update_check' => true]);

    $this->fakeGitHub = fn (string $stable = 'v1.5.9', array $all = ['v1.5.9', 'v1.6.0-rc.2']) => Http::fake([
        'api.github.com/*/releases/latest' => Http::response(['tag_name' => $stable, 'published_at' => '2026-12-22T20:00:00Z']),
        'api.github.com/*/releases?*' => Http::response(array_map(
            fn (string $tag): array => ['tag_name' => $tag, 'draft' => false, 'published_at' => '2026-12-20T20:00:00Z'], $all,
        )),
    ]);

    $this->about = fn (?User $user = null) => Livewire::actingAs($user ?? User::factory()->create())->test('pages::settings.about');
});

it('dates the running version as its changelog heading does', function () {
    $version = trim((string) file_get_contents(base_path('VERSION')));
    $released = (require config_path('version.php'))['released'];

    expect((string) file_get_contents(base_path('CHANGELOG.md')))->toContain("## [{$version}] - {$released}\n");
});

it('puts About above Profile and leaves Settings opening Profile', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/settings/about')->assertOk()->assertSeeInOrder(['data-test="nav-about"', route('profile.edit')], false);
    $this->get('/settings')->assertRedirect('/settings/profile');
    Http::assertNothingSent();
});

it('needs a signed-in user', function () {
    $this->get('/settings/about')->assertRedirect(route('login'));
});

it('links the changelog of the running version in a new window', function () {
    ($this->about)()
        ->assertSee('1.6.0-rc.2')
        ->assertSeeHtml('href="https://github.com/lineledger/lineledger/blob/v1.6.0-rc.2/CHANGELOG.md#160-rc2---2026-12-20" target="_blank"');
});

it('compares the install with its own channel', function (string $running, ?string $channel, array $all, ?string $update) {
    config(['version.app' => $running, 'version.channel' => $channel]);
    ($this->fakeGitHub)(all: $all);

    $page = ($this->about)()->call('loadReleases');

    $update === null
        ? $page->assertSeeHtml('data-test="about-up-to-date"')->assertDontSeeHtml('data-test="about-update-available"')
        : $page->assertSee("Update available: {$update}")->assertSeeHtml(AppVersion::releaseUrl($update));
})->with([
    'a candidate on the newest candidate' => ['1.6.0-rc.2', null, ['v1.5.9', 'v1.6.0-rc.2'], null],
    'rc.10 comes after rc.2' => ['1.6.0-rc.2', null, ['v1.6.0-rc.9', 'v1.6.0-rc.10', 'v1.6.0-rc.2'], '1.6.0-rc.10'],
    'the final release follows its candidates' => ['1.6.0-rc.2', null, ['v1.6.0-rc.10', 'v1.6.0'], '1.6.0'],
    'stable is not offered a candidate' => ['1.5.9', null, ['v1.5.9', 'v1.6.0-rc.2'], null],
    'stable behind the latest' => ['1.5.8', null, ['v1.5.9', 'v1.6.0-rc.2'], '1.5.9'],
    'a final release set to next is offered a candidate' => ['1.5.9', 'next', ['v1.5.9', 'v1.6.0-rc.2'], '1.6.0-rc.2'],
    'a candidate set to stable is never moved back' => ['1.6.0-rc.2', 'stable', ['v1.5.9', 'v1.6.0-rc.2'], null],
    'tags that are not versions are ignored' => ['1.6.0-rc.2', null, ['v2', 'nightly', 'v1.6.0-rc.2'], null],
]);

it('ignores draft releases', function () {
    Http::fake([
        'api.github.com/*/releases/latest' => Http::response(['tag_name' => 'v1.5.9']),
        'api.github.com/*/releases?*' => Http::response([['tag_name' => 'v1.7.0', 'draft' => true], ['tag_name' => 'v1.6.0-rc.2', 'draft' => false]]),
    ]);

    expect(app(ReleaseChecker::class)->check()['next']['version'])->toBe('1.6.0-rc.2');
});

it('asks GitHub once for everyone, and says nothing about the install', function () {
    ($this->fakeGitHub)();
    $user = User::factory()->create();

    ($this->about)($user)->call('loadReleases');
    ($this->about)()->assertSeeHtml('data-test="about-up-to-date"')->call('loadReleases');

    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => $request->header('User-Agent') === ['LineLedger'] && ! str_contains($request->url(), (string) $user->email));
});

it('says it could not check when GitHub fails, and tries again after ten minutes', function () {
    Http::fake(['api.github.com/*' => Http::response(status: 503)]);

    ($this->about)()->call('loadReleases')
        ->assertOk()
        ->assertSeeHtml('data-test="about-check-failed"')
        ->assertDontSeeHtml('data-test="about-up-to-date"');

    expect(app(ReleaseChecker::class)->cached())->not->toBeNull();
    $this->travel(11)->minutes();
    expect(app(ReleaseChecker::class)->cached())->toBeNull();
});

it('makes no request and shows no update status when switched off', function () {
    config(['version.update_check' => false]);

    ($this->about)()->call('loadReleases')
        ->assertDontSeeHtml('data-test="about-releases"')
        ->assertDontSeeHtml('wire:init');

    Http::assertNothingSent();
});

it('keeps the update steps, server details and Check again for site admins', function () {
    ($this->fakeGitHub)();
    $adminOnly = ['data-test="about-how-to-update"', 'data-test="about-system-details"', 'data-test="about-check-again"'];

    // One at a time: each one signs in, and the second would take over the first.
    $member = ($this->about)();
    foreach ($adminOnly as $marker) {
        $member->assertDontSeeHtml($marker);
    }
    $member->assertDontSee(PHP_VERSION)->call('checkAgain')->assertForbidden();
    Http::assertNothingSent();

    $admin = ($this->about)(User::factory()->create(['site_admin' => true]));
    foreach ($adminOnly as $marker) {
        $admin->assertSeeHtml($marker);
    }

    $admin->assertSee('PHP: '.PHP_VERSION)->call('checkAgain')->assertSeeHtml('data-test="about-up-to-date"');
    $admin->call('checkAgain');
    Http::assertSentCount(4);
});
