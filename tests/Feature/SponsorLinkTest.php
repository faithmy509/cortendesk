<?php

it('does not show a sponsor link in the sidebar', function () {
    $this->actingAs(\App\Models\User::factory()->create())->get('/')
        ->assertOk()
        ->assertDontSee('https://cortendesk.com/sponsor', false)
        ->assertDontSee('sponsor_ourdesk');
});
