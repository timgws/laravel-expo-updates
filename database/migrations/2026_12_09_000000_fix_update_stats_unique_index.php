<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Make the stats unique index match the upsert in StatsService.
 *
 * StatsService upserts on (project_id, platform, runtime_version, type, date, manifest_id)
 * but expo_stats_unique_index only covers the first five columns. SQLite and PostgreSQL
 * reject the upsert (no index matches the ON CONFLICT target) and MySQL merges the
 * requests of different manifests into one row.
 *
 * Why a manifest_key column instead of putting manifest_id in the index:
 * - In a unique index NULL never equals NULL, so requests without a manifest would each
 *   create a new row instead of incrementing count.
 * - A sentinel value in manifest_id is not possible: it is a foreign key to expo_manifests.
 * - Partial indexes (WHERE manifest_id IS NULL / IS NOT NULL) do not exist in MySQL.
 * manifest_key is NOT NULL, holds manifest_id or '' when there is none, and is set by
 * StatsService and the UpdateStat model. One plain unique index then works the same way
 * on MySQL, SQLite and PostgreSQL, and the upsert can always target it.
 */
return new class extends Migration
{
    private const TABLE = 'expo_update_stats';
    private const COLUMNS = ['project_id', 'platform', 'runtime_version', 'type', 'date', 'manifest_key'];

    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'manifest_key')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string('manifest_key', 36)->default('')->after('manifest_id');
            });
        }

        DB::table(self::TABLE)->whereNotNull('manifest_id')->update(['manifest_key' => DB::raw('manifest_id')]);

        // Create the new index before dropping the old ones: on MySQL the foreign key on
        // project_id needs an index that starts with project_id at all times.
        if (! Schema::hasIndex(self::TABLE, 'expo_stats_manifest_key_unique_index')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(self::COLUMNS, 'expo_stats_manifest_key_unique_index');
            });
        }

        // expo_stats_manifest_unique_index: 6-column index some applications added
        // themselves while waiting for this fix.
        foreach (['expo_stats_unique_index', 'expo_stats_manifest_unique_index'] as $index) {
            if (Schema::hasIndex(self::TABLE, $index)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($index) {
                    $table->dropUnique($index);
                });
            }
        }
    }

    public function down(): void
    {
        // Rows of different manifests on the same day would violate the old 5-column index:
        // merge them back into one row per day before restoring it.
        $groups = DB::table(self::TABLE)
            ->select('project_id', 'platform', 'runtime_version', 'type', 'date', DB::raw('SUM(count) as total'), DB::raw('MIN(id) as keep_id'))
            ->groupBy('project_id', 'platform', 'runtime_version', 'type', 'date')
            ->havingRaw('COUNT(*) > 1')
            ->get();
        foreach ($groups as $g) {
            DB::table(self::TABLE)->where('id', $g->keep_id)->update(['count' => $g->total]);
            DB::table(self::TABLE)
                ->where(['project_id' => $g->project_id, 'platform' => $g->platform, 'runtime_version' => $g->runtime_version, 'type' => $g->type, 'date' => $g->date])
                ->where('id', '!=', $g->keep_id)
                ->delete();
        }

        if (! Schema::hasIndex(self::TABLE, 'expo_stats_unique_index')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['project_id', 'platform', 'runtime_version', 'type', 'date'], 'expo_stats_unique_index');
            });
        }
        if (Schema::hasIndex(self::TABLE, 'expo_stats_manifest_key_unique_index')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique('expo_stats_manifest_key_unique_index');
            });
        }
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropColumn('manifest_key');
        });
    }
};
