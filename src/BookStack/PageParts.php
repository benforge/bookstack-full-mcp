<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStackFullMcp\Tools\Operation;
use BookStackFullMcp\Tools\PageAction;
use DomainException;

final readonly class PageParts
{
    private const string PATH = 'pages/{id}';

    public function __construct(private RoutingGateway $gateway)
    {
    }

    /** @param array<string, mixed> $arguments */
    public function call(PageAction $action, array $arguments): GatewayResult
    {
        $id = $arguments['id'];
        $read = new Operation('bookstack_pages_read', 'GET', self::PATH);
        $response = $this->gateway->send($read, ['id' => $id]);
        if ($response->status !== 200) {
            return $response;
        }

        $page = PageSource::from($response);
        if ($action->reads()) {
            return $page->read($action, self::text($arguments, 'section'));
        }

        $payload = self::prepare($page, $action, $arguments);
        $latest = $this->gateway->send($read, ['id' => $id]);
        if ($latest->status !== 200) {
            return $latest;
        }

        PageSource::from($latest)->checkRevision($page->revision);

        return $this->save(['id' => $id] + $payload);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, string>
     */
    private static function prepare(PageSource $page, PageAction $action, array $arguments): array
    {
        $page->checkRevision($arguments['revision_count']);
        $changelog = trim(self::text($arguments, 'changelog'));
        if ($changelog === '') {
            throw new DomainException('Give a change summary.');
        }

        return ['changelog' => $changelog] + $page->edit(
            $action,
            self::text($arguments, 'content'),
            self::text($arguments, 'section'),
            self::text($arguments, 'find'),
        );
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload): GatewayResult
    {
        $saved = $this->gateway->send(new Operation('bookstack_pages_update', 'PUT', self::PATH), $payload);
        if ($saved->status !== 200 || ! is_array($saved->data)) {
            return $saved;
        }

        return new GatewayResult(200, ['id' => $saved->data['id'], 'revision_count' => $saved->data['revision_count']]);
    }

    /** @param array<string, mixed> $arguments */
    private static function text(array $arguments, string $key): string
    {
        return is_string($arguments[$key] ?? null) ? $arguments[$key] : '';
    }
}
