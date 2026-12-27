<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

/**
 * The HTTP status and the body of a BookStack API response.
 */
final readonly class GatewayResult
{
    /**
     * @param array<array-key, mixed>|string|ImageContent $data decoded JSON, or the raw body
     */
    public function __construct(
        public int $status,
        public array|string|ImageContent $data,
    ) {}

    public function message(): string
    {
        if ($this->data instanceof ImageContent) {
            return '';
        }

        if (is_string($this->data)) {
            return substr($this->data, 0, 200);
        }

        // An API error has an error object. Some controllers answer with a message only.
        $error = $this->data['error'] ?? null;
        $message = is_array($error) ? ($error['message'] ?? null) : ($this->data['message'] ?? null);

        return is_string($message) ? $message : substr((string) json_encode($this->data), 0, 200);
    }
}
