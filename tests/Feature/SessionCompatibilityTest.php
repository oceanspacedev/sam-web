<?php

test('an existing browser session keeps its login and csrf token', function (): void {
    $session = app('session')->driver();
    $loginKey = auth('web')->getName();
    $session->getHandler()->write($session->getId(), serialize([
        $loginKey => 42,
        '_token' => 'existing-csrf-token',
    ]));

    $session->start();

    expect($session->get($loginKey))->toBe(42)
        ->and($session->token())->toBe('existing-csrf-token');
});
