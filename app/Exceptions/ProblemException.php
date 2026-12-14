<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

class ProblemException extends Exception
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly int $status,
        public readonly string $problemCode,
        public readonly string $title,
        string $detail,
        public readonly array $extra = [],
    ) {
        parent::__construct($detail);
    }

    public static function validation(array $errors): self
    {
        return new self(422, 'validation', 'Validation failed', 'The request is not valid.', ['errors' => $errors]);
    }

    public static function slotTaken(): self
    {
        return new self(409, 'slot_taken', 'Slot taken', 'That slot already has a live reservation.');
    }

    public function render(): JsonResponse
    {
        return response()->json(
            [
                'type' => 'about:blank',
                'title' => $this->title,
                'status' => $this->status,
                'detail' => $this->getMessage(),
                'code' => $this->problemCode,
            ] + $this->extra,
            $this->status,
            ['Content-Type' => 'application/problem+json'],
        );
    }
}
