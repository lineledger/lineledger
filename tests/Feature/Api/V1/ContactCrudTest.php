<?php

use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->plain = $plain;
    $this->h = ['Authorization' => "Bearer {$plain}"];
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('creates, lists, shows, updates and deletes a vendor', function () {
    $id = $this->postJson('/api/v1/vendors', ['display_name' => 'Acme Supply'], $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.is_vendor', true)
        ->json('data.id');

    $this->getJson('/api/v1/vendors', $this->h)->assertStatus(200)->assertJsonPath('meta.total', 1);
    $this->getJson("/api/v1/vendors/{$id}", $this->h)->assertStatus(200)->assertJsonPath('data.display_name', 'Acme Supply');

    $this->patchJson("/api/v1/vendors/{$id}", ['display_name' => 'Acme Supplies Inc'], $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.display_name', 'Acme Supplies Inc');

    $this->deleteJson("/api/v1/vendors/{$id}", [], $this->h)->assertStatus(204);
    $this->getJson("/api/v1/vendors/{$id}", $this->h)->assertStatus(404);
});

it('does not surface a customer under the vendors role', function () {
    app()->instance('current_company', $this->company);
    $customer = Contact::create(['display_name' => 'Buyer', 'is_customer' => true]);
    app()->forgetInstance('current_company');

    $this->getJson("/api/v1/vendors/{$customer->id}", $this->h)->assertStatus(404);
    $this->getJson("/api/v1/customers/{$customer->id}", $this->h)->assertStatus(200);
});

it('forbids vendor writes with a purchases:read key', function () {
    ['plaintext' => $ro] = CompanyApiKey::mint($this->company, 'RO', null, ['purchases:read']);

    $this->getJson('/api/v1/vendors', ['Authorization' => "Bearer {$ro}"])->assertStatus(200);
    $this->postJson('/api/v1/vendors', ['display_name' => 'X'], ['Authorization' => "Bearer {$ro}"])->assertStatus(403);
});

it('reads and writes a customer\'s default estimate email message, keeping it when left out', function () {
    $id = $this->postJson('/api/v1/customers', ['display_name' => 'Acme', 'estimate_email_message' => 'Our quote.'], $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.estimate_email_message', 'Our quote.')
        ->assertJsonPath('data.invoice_email_message', null)
        ->json('data.id');

    $this->patchJson("/api/v1/customers/{$id}", ['display_name' => 'Acme Ltd'], $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.estimate_email_message', 'Our quote.');

    $this->patchJson("/api/v1/customers/{$id}", ['display_name' => 'Acme Ltd', 'estimate_email_message' => str_repeat('a', 2001)], $this->h)
        ->assertStatus(422);
});

it('reads and writes a customer\'s default invoice email message, keeping it when left out', function () {
    $id = $this->postJson('/api/v1/customers', ['display_name' => 'Acme'], $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.invoice_email_message', null)
        ->json('data.id');

    $this->patchJson("/api/v1/customers/{$id}", ['display_name' => 'Acme', 'invoice_email_message' => 'Just for Acme.'], $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.invoice_email_message', 'Just for Acme.');

    $this->patchJson("/api/v1/customers/{$id}", ['display_name' => 'Acme Inc'], $this->h)->assertStatus(200);
    $this->getJson("/api/v1/customers/{$id}", $this->h)->assertJsonPath('data.invoice_email_message', 'Just for Acme.');

    $this->patchJson("/api/v1/customers/{$id}", ['display_name' => 'Acme Inc', 'invoice_email_message' => null], $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.invoice_email_message', null);

    $this->postJson('/api/v1/customers', ['display_name' => 'Wordy', 'invoice_email_message' => str_repeat('a', 2001)], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['invoice_email_message']);
});
