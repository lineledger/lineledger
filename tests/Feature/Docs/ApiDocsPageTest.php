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
