<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\ResourceContext;
use League\OAuth2\Server\Exception\OAuthServerException;

/*
 * A token request keeps the resource of its grant (RFC 8707). It cannot name
 * another resource than the one the grant was issued for.
 */

function resourceRefusal(callable $action): OAuthServerException
{
    try {
        $action();
    } catch (OAuthServerException $exception) {
        return $exception;
    }

    throw new RuntimeException('The resource context accepted the request.');
}

it('refuses a request whose resource is not the resource of the grant', function (): void {
    $context = new ResourceContext();
    $context->resource = 'https://wiki.example.test/mcp';

    $refusal = resourceRefusal(static fn () => $context->bindTo('https://old.example.test/mcp'));

    expect($refusal->getHttpStatusCode())->toBe(400)
        ->and($refusal->getPayload())->toBe([
            'error' => 'invalid_target',
            'error_description' => 'The requested resource is invalid.',
            'hint' => 'The resource does not match the grant.',
        ])
        ->and($context->resource)->toBe('https://wiki.example.test/mcp');
});

it('refuses to issue a token when the request named no resource', function (): void {
    $refusal = resourceRefusal(static fn (): string => (new ResourceContext())->require());

    expect($refusal->getHttpStatusCode())->toBe(400)
        ->and($refusal->getPayload())->toBe([
            'error' => 'invalid_target',
            'error_description' => 'The requested resource is invalid.',
            'hint' => 'The resource is unknown for this request.',
        ]);
});

it('keeps the resource of the grant when the request names the same resource or none', function (?string $requested): void {
    $context = new ResourceContext();
    $context->resource = $requested;

    $context->bindTo('https://wiki.example.test/mcp');

    expect($context->require())->toBe('https://wiki.example.test/mcp');
})->with(['the same resource' => ['https://wiki.example.test/mcp'], 'no resource' => [null]]);
