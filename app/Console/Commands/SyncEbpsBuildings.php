<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\EbpsBuildingController;
use App\Services\EBPS\FlatBuildingPayload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncEbpsBuildings extends Command
{
    protected $signature = 'ebps:sync-buildings
        {--ebps-id= : Sync only this building permit ID}
        {--dry-run : Validate source IDs and stages without writing buildings}';

    protected $description = 'Create or update buildings from existing eBPS flat-table rows';

    public function handle(FlatBuildingPayload $mapper, EbpsBuildingController $controller): int4
    {
        $dryRun = (bool) $this->option('dry-run');
        $processed = 0;
        $failed = 0;
        $query = DB::table('ebps_flat_table.ebps_building_info');
        if ($this->option('ebps-id') !== null) {
            $query->where('bldgprmt_tid', $this->option('ebps-id'));
        }

        try {
            foreach ($query->orderBy('bldgprmt_tid')->cursor() as $row) {
                try {
                    [$type, $payload] = $mapper->fromRow($row);
                    if ($dryRun) {
                        $this->line("Would sync {$payload['BldgPrmt_TID']} ({$type})");
                    } else {
                        // Each row is atomic, including restoring soft-deleted buildings.
                        $building = DB::transaction(function () use ($controller, $type, $payload) {
                            return $controller->syncBuildingFromEbps($type, $payload);
                        });
                        $this->line("Synced {$payload['BldgPrmt_TID']} -> {$building->bin}");
                    }
                    $processed++;
                } catch (\Throwable $e) {
                    $failed++;
                    $this->error('EBPS ' . ($row->bldgprmt_tid ?? '(missing ID)') . ': ' . $e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            $this->error('Unable to read EBPS flat table: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info(($dryRun ? 'Dry run' : 'Sync') . ": {$processed} " . ($dryRun ? 'eligible' : 'synced') . ", {$failed} failed.");
        if ($processed === 0 && $failed === 0) {
            $this->warn('No matching eBPS rows found.');
        }
        if ($dryRun) {
            $this->comment('No data written. Database constraints and geometry are checked only during a real sync.');
        }
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
