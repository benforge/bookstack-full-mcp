<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * Test accounts, clients and content written by tests/Http/bin/seed-content.php.
 */
final class Fixtures
{
    private static ?self $instance = null;

    /**
     * @param array<array-key, mixed> $data
     */
    private function __construct(private readonly array $data) {}

    public static function get(): self
    {
        if (self::$instance instanceof self) {
            return self::$instance;
        }

        $file = FixtureFile::path();
        $content = is_file($file) ? file_get_contents($file) : false;

        if (!is_string($content)) {
            throw new RuntimeException(sprintf('Run tests/Http/bin/setup.sh first. Fixture file not found: %s', $file));
        }

        $data = json_decode($content, true);

        if (!is_array($data)) {
            throw new RuntimeException('The fixture file is not valid JSON.');
        }

        return self::$instance = new self($data);
    }

    public function baseUrl(): string
    {
        return Json::string($this->data, 'base_url');
    }

    public function resource(): string
    {
        return $this->baseUrl() . '/mcp';
    }

    /**
     * The folder of the disposable BookStack instance.
     */
    public function instancePath(): string
    {
        return Json::string($this->data, 'instance_path');
    }

    /**
     * The folder with the private files of the run.
     */
    public function runPath(): string
    {
        return Json::string($this->data, 'run_path');
    }

    public function routesCached(): bool
    {
        return Json::get($this->data, 'route_cache') === true;
    }

    /**
     * The CIMD test client. Its document registers a loopback redirect URI
     * without a port. The client uses an ephemeral port, as Codex does.
     */
    public function cimdClient(): Client
    {
        return new Client(
            $this->cimdClientId(),
            Json::string($this->data, 'cimd.redirect_uri'),
        );
    }

    public function cimdClientId(string $document = 'client.json'): string
    {
        return Json::string($this->data, 'cimd.origin') . '/' . $document;
    }

    /**
     * A client of another metadata server on an allowed origin: "untrusted_cimd", whose certificate
     * the instance does not trust, or "slow_cimd", whose TCP connection and TLS handshake end late.
     */
    public function otherCimdClientId(string $server): string
    {
        return Json::string($this->data, $server . '.origin') . '/client.json';
    }

    /**
     * The client registered in the module settings, with a localhost redirect URI.
     */
    public function preregisteredClient(): Client
    {
        return new Client(
            Json::string($this->data, 'preregistered.client_id'),
            Json::string($this->data, 'preregistered.redirect_uri'),
        );
    }

    /**
     * A second preregistered client, with an HTTPS redirect URI. Its client_id
     * differs from the one of preregisteredClient() only by case.
     */
    public function webClient(): Client
    {
        return new Client(
            Json::string($this->data, 'web_preregistered.client_id'),
            Json::string($this->data, 'web_preregistered.redirect_uri'),
        );
    }

    public function adminToken(): string
    {
        return Json::string($this->data, 'admin_token');
    }

    public function nativeReadAs(string $account, string $path): HttpResponse
    {
        return $this->nativeAs($account, 'GET', $path);
    }

    /**
     * Calls the native BookStack REST API with the native token of a test account.
     *
     * @param array<array-key, mixed> $payload
     */
    public function nativeAs(string $account, string $method, string $path, array $payload = []): HttpResponse
    {
        $url = $this->baseUrl() . '/api/' . $path;
        $headers = $this->nativeHeaders($account);

        return $payload === [] ? Http::send($method, $url, $headers) : Http::json($method, $url, $payload, $headers);
    }

    /**
     * Sends a multipart form with one file to the native BookStack REST API,
     * with the native token of a test account, as a REST client uploads a file.
     *
     * @param array<string, int|string> $fields
     */
    public function nativeUploadAs(string $account, string $path, array $fields, string $fileName, string $bytes): HttpResponse
    {
        $boundary = 'bsfm-' . bin2hex(random_bytes(12));
        $body = '';

        foreach ($fields as $name => $value) {
            $body .= sprintf("--%s\r\nContent-Disposition: form-data; name=\"%s\"\r\n\r\n%s\r\n", $boundary, $name, $value);
        }

        $body .= sprintf(
            "--%s\r\nContent-Disposition: form-data; name=\"file\"; filename=\"%s\"\r\nContent-Type: application/octet-stream\r\n\r\n%s\r\n--%s--\r\n",
            $boundary,
            $fileName,
            $bytes,
            $boundary,
        );

        return Http::send('POST', $this->baseUrl() . '/api/' . $path, $this->nativeHeaders($account) + [
            'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
        ], $body);
    }

    /**
     * @return array<string, string>
     */
    private function nativeHeaders(string $account): array
    {
        $contents = file_get_contents($this->runPath() . '/' . $account . '-token.json');
        $token = is_string($contents) ? json_decode($contents, true, flags: JSON_THROW_ON_ERROR) : null;

        if (!is_array($token)) {
            throw new RuntimeException('Run tests/Http/bin/setup.sh to seed the native test tokens.');
        }

        return ['Authorization' => Json::string($token, 'token'), 'Accept' => 'application/json'];
    }

    public function email(string $user): string
    {
        return Json::string($this->data, 'users.' . $user . '.email');
    }

    public function password(string $user): string
    {
        return Json::string($this->data, 'users.' . $user . '.password');
    }

    public function userId(string $user): int
    {
        return Json::int($this->data, 'users.' . $user . '.id');
    }

    public function roleId(string $role): int
    {
        return Json::int($this->data, 'roles.' . $role);
    }

    public function bookId(): int
    {
        return Json::int($this->data, 'book_id');
    }

    /**
     * A second existing book. It holds the chapter of chapterId().
     */
    public function secondBookId(): int
    {
        return Json::int($this->data, 'second_book_id');
    }

    public function chapterId(): int
    {
        return Json::int($this->data, 'chapter_id');
    }

    /**
     * A book or a chapter that only the admin sees: "book" or "chapter".
     * The hidden chapter is in the book of bookId().
     */
    public function hiddenParentId(string $type): int
    {
        return Json::int($this->data, 'hidden.' . $type);
    }

    public function pageId(string $page): int
    {
        return Json::int($this->data, 'pages.' . $page);
    }

    /**
     * @return list<string>
     */
    public function contentPermissions(): array
    {
        return array_values(array_filter(Json::array($this->data, 'content_permissions'), is_string(...)));
    }

    /**
     * @return array{host: string, port: int, name: string, user: string, prefix: string}
     */
    public function database(): array
    {
        return [
            'host' => Json::string($this->data, 'database.host'),
            'port' => Json::int($this->data, 'database.port'),
            'name' => Json::string($this->data, 'database.name'),
            'user' => Json::string($this->data, 'database.user'),
            'prefix' => Json::string($this->data, 'database.prefix'),
        ];
    }

    /**
     * Calls the native BookStack REST API with the admin token of the fixtures.
     *
     * @param array<array-key, mixed> $payload
     */
    public function nativeApi(string $method, string $path, array $payload = []): HttpResponse
    {
        $url = $this->baseUrl() . '/api/' . $path;
        $headers = ['Authorization' => $this->adminToken(), 'Accept' => 'application/json'];

        if ($payload === []) {
            return Http::send($method, $url, $headers);
        }

        return Http::json($method, $url, $payload, $headers);
    }
}
