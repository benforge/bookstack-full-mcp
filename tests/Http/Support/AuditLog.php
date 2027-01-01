<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

final class AuditLog
{
    /**
     * @param array<string, mixed> $query
     *
     * @return array<array-key, mixed>
     */
    public static function read(array $query): array
    {
        $response = Fixtures::get()->nativeApi('GET', 'audit-log?' . http_build_query($query));
        expect($response->status)->toBe(200);

        return $response->json();
    }

    /** @return list<array{string, int}> */
    public static function entries(string $type, int $id): array
    {
        $log = self::read([
            'filter' => ['loggable_type' => $type, 'loggable_id' => $id],
            'sort' => 'id',
        ]);

        return array_values(array_map(
            static fn (mixed $row): array => [Json::string((array) $row, 'type'), Json::int((array) $row, 'user_id')],
            Json::array($log, 'data'),
        ));
    }
}
