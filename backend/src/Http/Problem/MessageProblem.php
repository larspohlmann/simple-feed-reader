<?php

declare(strict_types=1);

namespace App\Http\Problem;

/** A problem whose detail is the exception's own message. */
final readonly class MessageProblem
{
    public function __construct(
        public string $type,
        public string $title,
        public int $status,
    ) {
    }

    public function buildProblem(\Throwable $exception): ApiProblem
    {
        return new ApiProblem($this->type, $this->title, $this->status, $exception->getMessage());
    }
}
