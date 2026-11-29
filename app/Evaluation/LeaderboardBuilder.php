<?php

namespace App\Evaluation;

use App\Enums\EvaluationType;
use App\Enums\ResultStatus;
use App\Evaluation\Arena\ArenaService;
use App\Models\Result;
use App\Models\Run;
use App\Runs\HumanRating;
use App\Scenarios\ScenarioDisplay;
use App\Support\Stats;
use Illuminate\Support\Collection;

/**
 * Cross-run model leaderboard: every finished answer of every run is pooled per model.
 * Judge scores are left out on purpose: different judges are not comparable.
 */
final class LeaderboardBuilder
{
    public function __construct(
        private readonly ReferenceAccuracyCalculator $accuracy,
        private readonly ArenaService $arena,
    ) {}

    /**
     * @return list<LeaderRow> models with reference accuracy first (lower MAE better), then by success rate
     */
    public function build(): array
    {
        $results = Result::query()
            ->where('status', '!=', ResultStatus::Pending)
            ->with(['model.provider', 'run', 'datasetItem', 'evaluations' => fn ($q) => $q->where('type', EvaluationType::Human)])
            ->get();
        $scoreFields = $results->pluck('run')->unique('id')
            ->mapWithKeys(fn (Run $run) => [$run->id => (new ScenarioDisplay($run->definition()))->scoreField()]);
        $elo = $this->arena->leaderboard();

        $rows = $results->groupBy('model_id')->map(fn (Collection $group) => $this->row($group, $scoreFields, $elo));

        return $rows->sortBy(fn (LeaderRow $r) => [$r->accuracy === null ? 1 : 0, $r->accuracy->mae ?? 0, -($r->ok / max(1, $r->answers))])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Result>  $results
     * @param  Collection<int, ?string>  $scoreFields  run id => score field
     * @param  array<string, EloRating>  $elo
     */
    private function row(Collection $results, Collection $scoreFields, array $elo): LeaderRow
    {
        $ok = $results->where('status', ResultStatus::Ok);
        $model = $results->first()->model;

        return new LeaderRow(
            model: $model,
            runs: $results->pluck('run_id')->unique()->count(),
            answers: $results->count(),
            ok: $ok->count(),
            errorRate: 1 - $ok->count() / $results->count(),
            jsonValidRate: Stats::rate($ok->pluck('json_valid')->all()),
            schemaValidRate: Stats::rate($ok->pluck('schema_valid')->all()),
            latencyP50: Stats::percentile($ok->pluck('latency_ms')->filter(fn ($v) => $v !== null)->values()->all(), 50),
            accuracy: $this->accuracy->calculate($this->referencePairs($ok, $scoreFields)),
            humanRating: Stats::mean($ok->flatMap(fn (Result $r) => $r->evaluations->where('metric', HumanRating::METRIC)->pluck('value'))->values()->all()),
            elo: $elo[$model->ref()] ?? null,
        );
    }

    /**
     * Mean score per (run, item) against the item's reference score.
     *
     * @param  Collection<int, Result>  $results
     * @param  Collection<int, ?string>  $scoreFields
     * @return array<int, array{expected: int, predicted: float}>
     */
    private function referencePairs(Collection $results, Collection $scoreFields): array
    {
        $pairs = [];
        $groups = $results->filter(fn (Result $r) => $r->datasetItem?->expected_score !== null)
            ->groupBy(fn (Result $r) => $r->run_id.':'.$r->dataset_item_id);

        foreach ($groups as $group) {
            $field = $scoreFields[$group->first()->run_id] ?? null;
            $scores = $group->map(fn (Result $r) => $field !== null ? ($r->parsed_json[$field] ?? null) : null)->filter(fn ($v) => is_numeric($v));
            if ($scores->isNotEmpty()) {
                $pairs[] = ['expected' => (int) $group->first()->datasetItem->expected_score, 'predicted' => (float) $scores->avg()];
            }
        }

        return $pairs;
    }
}
