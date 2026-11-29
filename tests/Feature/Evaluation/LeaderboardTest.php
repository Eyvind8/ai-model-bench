<?php

namespace Tests\Feature\Evaluation;

use App\Evaluation\LeaderboardBuilder;
use App\Models\LlmModel;
use App\Models\Run;
use App\Runs\RunLauncher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\SeedsBench;
use Tests\TestCase;

class LeaderboardTest extends TestCase
{
    use SeedsBench;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake(syncWithCarbon: true);
        $this->seedBench();
        $this->useTestProviders(['groq' => [
            'limits' => ['rpm' => 1000, 'min_interval_ms' => 0],
            'models' => ['llama-x' => ['json' => false]],
        ]]);
        $this->artisan('bench:models:sync')->assertSuccessful();

        Http::fake(['api.groq.com/*' => fn (Request $r) => $r['model'] === 'llama-x'
            ? Http::response(['error' => ['message' => 'boom']], 500)
            : Http::response($this->chatReply(8))]);
        config(['bench.retry.max' => 0]);

        foreach ([1, 2] as $_) {
            $this->post('/runs', [
                'scenario_id' => $this->digest()->id,
                'dataset_id' => $this->dataset->id,
                'model_ids' => [$this->qwen()->id, LlmModel::query()->where('model_id', 'llama-x')->value('id')],
            ]);
            $this->app->make(RunLauncher::class)->runInline(Run::query()->latest('id')->firstOrFail());
        }
    }

    public function test_leaderboard_pools_all_runs(): void
    {
        $rows = collect($this->app->make(LeaderboardBuilder::class)->build())->keyBy(fn ($r) => $r->model->model_id);

        $qwen = $rows['qwen/qwen3-32b'];
        $this->assertSame(2, $qwen->runs);
        $this->assertSame(4, $qwen->answers);              // 2 runs x 2 items
        $this->assertSame(4, $qwen->ok);
        $this->assertEqualsWithDelta(0.0, $qwen->errorRate, 1e-9);
        $this->assertEqualsWithDelta(1.0, $qwen->schemaValidRate, 1e-9);
        $this->assertSame(2, $qwen->accuracy?->count);     // "Rate cut" (ref 9) in each run
        $this->assertEqualsWithDelta(1.0, $qwen->accuracy->mae, 1e-9);

        $llama = $rows['llama-x'];
        $this->assertSame(0, $llama->ok);
        $this->assertEqualsWithDelta(1.0, $llama->errorRate, 1e-9);
        $this->assertNull($llama->accuracy);

        $this->assertSame('qwen/qwen3-32b', $rows->keys()->first(), 'models with reference accuracy rank first');
    }

    public function test_dashboard_shows_leaders(): void
    {
        $this->get('/')->assertOk()->assertSee('Лідери')->assertSee('groq:qwen/qwen3-32b')->assertSee('groq:llama-x');
    }

    public function test_dashboard_without_runs_has_no_leaders_table(): void
    {
        Run::query()->get()->each->delete();

        $this->get('/')->assertOk()->assertDontSee('MAE');
    }
}
