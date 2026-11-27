<?php

declare(strict_types=1);

namespace DocumentToMarkdown\DTO;

use DocumentToMarkdown\RunStatus;
use DocumentToMarkdown\Support\Value;
use InvalidArgumentException;
use JsonSerializable;

/** Handle of an Apify run: keep `$id` to look the run up or collect its results later. */
final readonly class Run implements JsonSerializable
{
    public function __construct(
        public string $id,
        public RunStatus $status,
        public ?string $defaultDatasetId = null,
        public ?string $startedAt = null,
        public ?string $finishedAt = null,
        public ?string $statusMessage = null,
        public ?string $actId = null,
    ) {}

    /**
     * @param  array<mixed>  $data
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $data): self
    {
        $status = Value::string($data, 'status');

        return new self(
            id: Value::string($data, 'id'),
            status: RunStatus::tryFrom($status)
                ?? throw new InvalidArgumentException("Field 'status' has the unknown value '{$status}'"),
            defaultDatasetId: Value::nullableString($data, 'defaultDatasetId'),
            startedAt: Value::nullableString($data, 'startedAt'),
            finishedAt: Value::nullableString($data, 'finishedAt'),
            statusMessage: is_string($data['statusMessage'] ?? null) ? $data['statusMessage'] : null,
            actId: Value::nullableString($data, 'actId'),
        );
    }

    public function isFinished(): bool
    {
        return $this->status->isFinished();
    }

    public function isSuccessful(): bool
    {
        return $this->status === RunStatus::Succeeded;
    }

    /**
     * Apify's field names, so the result can be passed back to `fromArray()`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'defaultDatasetId' => $this->defaultDatasetId,
            'startedAt' => $this->startedAt,
            'finishedAt' => $this->finishedAt,
            'statusMessage' => $this->statusMessage,
            'actId' => $this->actId,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
