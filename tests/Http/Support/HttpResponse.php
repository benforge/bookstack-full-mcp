<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

final readonly class HttpResponse
{
    /**
     * @param array<string, list<string>> $headers lower-case header names
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {
    }

    public function validationDetails(): string
    {
        $body = $this->json();
        if ($this->status !== 422 || Json::get($body, 'error.validation') === null) {
            return '';
        }

        $details = '';
        foreach (Json::array($body, 'error.validation') as $field => $messages) {
            if (! is_array($messages)) {
                throw new RuntimeException('Expected validation messages for ' . $field);
            }
            foreach (array_keys($messages) as $key) {
                $details .= "\n$field: " . Json::string($messages, (string) $key);
            }
        }

        return $details;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);

        if (! is_array($decoded)) {
            throw new RuntimeException(sprintf('Expected a JSON body, got HTTP %d: %s', $this->status, substr($this->body, 0, 300)));
        }

        return $decoded;
    }

    /**
     * @return array<string, string>
     */
    public function locationQuery(): array
    {
        $location = $this->header('Location') ?? '';
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $result = [];

        foreach ($query as $key => $value) {
            if (is_string($value)) {
                $result[(string) $key] = $value;
            }
        }

        return $result;
    }
}
