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
    ) {
    }

    public function message(): string
    {
        if ($this->data instanceof ImageContent) {
            return '';
        }

        if (is_string($this->data)) {
            return substr($this->data, 0, 200);
        }

        // An API error has an error object. Some controllers answer with a message
        // only. The permission middleware of a controller gives the error as a string.
        $error = $this->data['error'] ?? null;
        $message = match (true) {
            is_array($error) => $error['message'] ?? null,
            is_string($error) => $error,
            default => $this->data['message'] ?? null,
        };

        $text = is_string($message) ? $message : substr((string) json_encode($this->data), 0, 200);

        return is_array($error) ? $text . $this->validationDetails($error['validation'] ?? null) : $text;
    }

    private function validationDetails(mixed $validation): string
    {
        if ($this->status !== 422 || ! is_array($validation)) {
            return '';
        }

        $details = '';
        foreach (array_filter($validation, is_array(...)) as $field => $messages) {
            foreach (array_filter($messages, is_string(...)) as $message) {
                $details .= "\n$field: $message";
            }
        }

        return $details;
    }
}
