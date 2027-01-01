<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

final readonly class Form
{
    /**
     * @param array<string, string> $fields
     */
    public function __construct(
        public string $action,
        public array $fields,
    ) {
    }

    public function without(string $field): self
    {
        $fields = $this->fields;
        unset($fields[$field]);

        return new self($this->action, $fields);
    }
}
