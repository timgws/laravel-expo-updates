<?php

namespace LaravelExpoUpdates\Tests\Unit\Services;

use LaravelExpoUpdates\Tests\TestCase;
use LaravelExpoUpdates\Services\StatsService;
use LaravelExpoUpdates\Models\Project;
use LaravelExpoUpdates\Models\UpdateStat;
use Illuminate\Support\Facades\DB;

class StatsServiceTest extends TestCase
{
    protected $statsService;
    protected $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->statsService = new StatsService();
        $this->project = Project::factory()->create();
    }

    /** @test */
    public function it_records_update_requests()
    {
        $this->statsService->recordRequest($this->project, 'ios', '1.0.0');

        $this->assertDatabaseHas('expo_update_stats', [
            'project_id' => $this->project->id,
            'platform' => 'ios',
            'runtime_version' => '1.0.0',
            'type' => 'request',
            'count' => 1,
        ]);
    }

    /** @test */
    public function it_records_successful_upgrades()
    {
        $this->statsService->recordUpgrade($this->project, 'ios', '1.0.0');

        $this->assertDatabaseHas('expo_update_stats', [
            'project_id' => $this->project->id,
            'platform' => 'ios',
            'runtime_version' => '1.0.0',
            'type' => 'upgrade',
            'count' => 1,
        ]);
    }

    /** @test */
    public function it_increments_existing_stats()
    {
        // Create initial stat
        UpdateStat::create([
            'project_id' => $this->project->id,
            'platform' => 'ios',
            'runtime_version' => '1.0.0',
            'type' => 'request',
            'count' => 1,
            'date' => now()->toDateString()
        ]);

        // Record another request
        $this->statsService->recordRequest($this->project, 'ios', '1.0.0');

        $this->assertDatabaseHas('expo_update_stats', [
            'project_id' => $this->project->id,
            'platform' => 'ios',
            'runtime_version' => '1.0.0',
            'type' => 'request',
            'count' => 2,
        ]);
    }

    /** @test */
    public function it_gets_stats_for_project()
    {
        // Create some test stats
        UpdateStat::create([
            'project_id' => $this->project->id,
            'platform' => 'ios',
            'runtime_version' => '1.0.0',
            'type' => 'request',
            'count' => 5,
            'date' => now()->toDateString()
        ]);

        UpdateStat::create([
            'project_id' => $this->project->id,
            'platform' => 'android',
            'runtime_version' => '1.0.0',
            'type' => 'upgrade',
            'count' => 3,
            'date' => now()->toDateString()
        ]);

        $stats = $this->statsService->getStats($this->project);

        $this->assertCount(2, $stats);
        $counts = collect($stats)->pluck('count')->sort()->values()->all();
        $this->assertEquals([3, 5], $counts);
    }

    /** @test */
    public function it_filters_stats_by_platform()
    {
        // Create some test stats
        UpdateStat::create([
            'project_id' => $this->project->id,
            'platform' => 'ios',
            'runtime_version' => '1.0.0',
            'type' => 'request',
            'count' => 5,
            'date' => now()->toDateString()
        ]);

        UpdateStat::create([
            'project_id' => $this->project->id,
            'platform' => 'android',
            'runtime_version' => '1.0.0',
            'type' => 'request',
            'count' => 3,
            'date' => now()->toDateString()
        ]);

        $stats = $this->statsService->getStats($this->project, 'ios');

        $this->assertCount(1, $stats);
        $this->assertEquals('ios', $stats[0]['platform']);
        $this->assertEquals(5, $stats[0]['count']);
    }

    /** @test */
    public function it_gets_daily_stats()
    {
        // Create stats for different days
        UpdateStat::create([
            'project_id' => $this->project->id,
            'platform' => 'ios',
            'runtime_version' => '1.0.0',
            'type' => 'request',
            'count' => 5,
            'date' => now()->subDays(2)->toDateString()
        ]);

        UpdateStat::create([
            'project_id' => $this->project->id,
            'platform' => 'ios',
            'runtime_version' => '1.0.0',
            'type' => 'request',
            'count' => 3,
            'date' => now()->subDays(1)->toDateString()
        ]);

        UpdateStat::create([
            'project_id' => $this->project->id,
            'platform' => 'ios',
            'runtime_version' => '1.0.0',
            'type' => 'request',
            'count' => 2,
            'date' => now()->toDateString()
        ]);

        $stats = $this->statsService->getDailyStats($this->project, 'ios', 'request', 3);

        $this->assertCount(3, $stats);
        $this->assertEquals(5, $stats[0]['total']);
        $this->assertEquals(3, $stats[1]['total']);
        $this->assertEquals(2, $stats[2]['total']);
    }

    /** @test */
    public function requests_without_manifest_on_the_same_day_increment_a_single_row()
    {
        $this->statsService->recordRequest($this->project, 'ios', '1.0.0');
        $this->statsService->recordRequest($this->project, 'ios', '1.0.0');

        $rows = UpdateStat::where('project_id', $this->project->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(2, $rows[0]->count);
        $this->assertNull($rows[0]->manifest_id);
    }

    /** @test */
    public function requests_for_different_manifests_on_the_same_day_are_counted_apart()
    {
        $first = \LaravelExpoUpdates\Models\Manifest::factory()->create(['project_id' => $this->project->id, 'platform' => 'ios', 'runtime_version' => '1.0.0']);
        $second = \LaravelExpoUpdates\Models\Manifest::factory()->create(['project_id' => $this->project->id, 'platform' => 'ios', 'runtime_version' => '1.0.0']);

        $this->statsService->recordRequest($this->project, 'ios', '1.0.0', $first->id);
        $this->statsService->recordRequest($this->project, 'ios', '1.0.0', $second->id);

        $rows = UpdateStat::where('project_id', $this->project->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $rows->pluck('manifest_id')->all());
        $this->assertSame([1, 1], $rows->pluck('count')->all());

        // the same manifest again increments its own row only
        $this->statsService->recordRequest($this->project, 'ios', '1.0.0', $first->id);
        $this->assertSame(2, UpdateStat::where('manifest_id', $first->id)->value('count'));
        $this->assertSame(1, UpdateStat::where('manifest_id', $second->id)->value('count'));
    }

    /** @test */
    public function the_migration_drops_an_application_added_six_column_index()
    {
        $migration = require __DIR__ . '/../../../database/migrations/2026_12_09_000000_fix_update_stats_unique_index.php';
        $migration->down();
        \Illuminate\Support\Facades\Schema::table('expo_update_stats', function ($table) {
            $table->unique(['project_id', 'platform', 'runtime_version', 'type', 'date', 'manifest_id'], 'expo_stats_manifest_unique_index');
        });

        $migration->up();

        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasIndex('expo_update_stats', 'expo_stats_manifest_unique_index'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasIndex('expo_update_stats', 'expo_stats_unique_index'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasIndex('expo_update_stats', 'expo_stats_manifest_key_unique_index'));
    }
}
