<?php

namespace SilverShop\Invoicing\Check;

/**
 * What a {@link DocumentValidator} found: errors keep a document from being issued, warnings are for staff to look at.
 */
final class DocumentCheck
{
    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly array $errors = [],
        public readonly array $warnings = []
    ) {
    }

    public function isOk(): bool
    {
        return !$this->errors;
    }

    public function withError(string $message): self
    {
        return new self([...$this->errors, $message], $this->warnings);
    }

    public function withWarning(string $message): self
    {
        return new self($this->errors, [...$this->warnings, $message]);
    }

    public function merge(self $other): self
    {
        return new self([...$this->errors, ...$other->errors], [...$this->warnings, ...$other->warnings]);
    }

    /**
     * The errors as one message.
     */
    public function message(): string
    {
        return implode(' ', $this->errors);
    }
}
