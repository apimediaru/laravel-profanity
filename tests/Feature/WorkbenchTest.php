<?php

it('demonstrates the filter and uses the configured mask', function (): void {
    $this->get('/')
        ->assertOk()
        ->assertSee('*****.');

    config(['profanity.mask' => '•']);
    app()->forgetScopedInstances();

    $this->get('/')
        ->assertOk()
        ->assertSee('•••••.');
});
