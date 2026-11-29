<?php

namespace App\Evaluation;

use App\Models\LlmModel;

final readonly class LeaderRow
{
    public function __construct(
        public LlmModel $model,
        public int $runs,
        public int $answers,
        public int $ok,
        public ?float $errorRate,
        public ?float $jsonValidRate,
        public ?float $schemaValidRate,
        public ?float $latencyP50,
        public ?ReferenceAccuracy $accuracy,
        public ?float $humanRating,
        public ?EloRating $elo,
    ) {}
}
