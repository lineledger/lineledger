<?php

use App\Models\User;

it('renders the API reference docs page with the embedded spec viewer', function () {
    $response = $this->actingAs(User::factory()->create())->get(route('docs.api'));

    $response->assertStatus(200)
        ->assertSee('Interactive reference')
        ->assertSee('/api/v1/openapi.json', escape: false)
        ->assertSee('redoc.standalone.js', escape: false);
});

it('loads a pinned Redoc 3 as an ES module, which renders OpenAPI 3.2', function () {
    // Redoc 3's standalone bundle is an ES module that reads the <redoc> tag
    // itself; as a classic script under `latest` the reference rendered blank.
    $response = $this->actingAs(User::factory()->create())->get(route('docs.api'));

    $response->assertSee('<script type="module" src="https://cdn.redoc.ly/redoc/v3.', escape: false)
        ->assertDontSee('redoc/latest', escape: false)
        ->assertSee('disable-telemetry', escape: false);
});

it('sends people building a connect link to the section of the guide that explains it', function () {
    // The page names the section by number, in text no link checker reads: a
    // section added above it in docs/api-v1.md moves it.
    $guide = (string) file_get_contents(base_path('docs/api-v1.md'));
    expect(preg_match('/^### (\d+\.\d+) Connect link\b/m', $guide, $heading))->toBe(1);

    $user = User::factory()->create();

    $this->actingAs($user)->get(route('docs.api'))
        ->assertOk()
        ->assertSee("(docs/api-v1.md in the source, section {$heading[1]})", escape: false);

    $this->actingAs($user)->get(route('docs.api', ['lang' => 'fr']))
        ->assertOk()
        ->assertSee("(docs/api-v1.md dans le code source, section {$heading[1]})", escape: false);
});

it('links the online store walkthrough by the number and the anchor it has in the guide', function () {
    $guide = (string) file_get_contents(base_path('docs/api-v1.md'));
    expect(preg_match('/^### ((\d+)\.(\d+) Syncing an online store \(beta\))$/m', $guide, $heading))->toBe(1);

    $number = "{$heading[2]}.{$heading[3]}";
    $anchor = $heading[2].$heading[3].'-syncing-an-online-store-beta';
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('docs.api'))
        ->assertOk()
        ->assertSee("docs/api-v1.md#{$anchor}\"", escape: false)
        ->assertSee('The WooCommerce integration is in beta')
        ->assertSee("(docs/api-v1.md in the source, section {$number})", escape: false);

    $this->actingAs($user)->get(route('docs.api', ['lang' => 'fr']))
        ->assertOk()
        ->assertSee("(docs/api-v1.md dans le code source, section {$number})", escape: false)
        ->assertSee('L’intégration WooCommerce est en version bêta');
});
