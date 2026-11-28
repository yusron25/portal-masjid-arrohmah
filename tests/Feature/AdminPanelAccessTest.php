<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
});

it('lets admins and editors open the admin panel', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]))
        ->get('/admin')
        ->assertOk();
})->with(['admin', 'editor']);

it('blocks users without a panel role', function () {
    $this->actingAs(User::factory()->create(['role' => 'jamaah']))
        ->get('/admin')
        ->assertForbidden();
});

it('redirects guests to the admin login page', function () {
    $this->get('/admin')->assertRedirect('/admin/login');
});
