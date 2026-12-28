<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\Html;
use BookStackFullMcp\Tests\Http\Support\OAuth;

it('offers both decisions for the same pending authorization', function (): void {
    $url = OAuth::authorizationUrl(['code_challenge' => OAuth::pkce()['challenge']]);
    $page = Browser::signedIn('reader')->get($url);
    expect($page->status)->toBe(200);
    $approve = Html::decisionForm($page->body, 'approve');
    $deny = Html::decisionForm($page->body, 'deny');

    expect($approve?->fields['decision'])->toBe('approve')
        ->and($deny?->fields['decision'])->toBe('deny')
        ->and($approve?->fields['authorization'])->not->toBeEmpty()
        ->toBe($deny?->fields['authorization']);
});
