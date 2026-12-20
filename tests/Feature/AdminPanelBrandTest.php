<?php

use App\Models\Role;
use App\Models\User;

test('login page shows the SAM logo and uses it as favicon', function (): void {
    $this->withoutVite();

    $logo = asset('icon/samsam.png');

    $this->get('/admin/login')
        ->assertOk()
        ->assertSee('<link rel="icon" href="'.$logo.'"', false)
        ->assertSee('src="'.$logo.'"', false);
});

test('signed-in admin sees the panel with the SAM logo', function (): void {
    $this->withoutVite();

    $user = User::factory()->create([
        'role_id' => Role::factory()->create(['can_access_web' => true])->id,
    ]);

    $this->actingAs($user)
        ->get('/admin')
        ->assertOk()
        ->assertSee('src="'.asset('icon/samsam.png').'"', false);
});
