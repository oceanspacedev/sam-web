<?php

it('shows the public support page with a contact address', function (): void {
    $this->get('/support')
        ->assertOk()
        ->assertSee('Bantuan SAM')
        ->assertSee('mailto:irfan@completeselular.com', false)
        ->assertSee(url('/privacy-policy'), false);
});

it('redirects the Indonesian alias to the support page', function (): void {
    $this->get('/bantuan')->assertRedirect('/support');
});
