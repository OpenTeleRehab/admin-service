<?php

namespace App\Console\Commands;

use App\Jobs\SyncUserRegionProvince;
use App\Models\Clinic;
use App\Models\PhcService;
use App\Models\User;
use Illuminate\Console\Command;

class ResyncUserRegionProvince extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hi:resync-user-region-province
                            {--dry-run : List what would be synced without dispatching anything}
                            {--sync : Run the sync now instead of putting jobs on the queue}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fix the region of clinic/PHC service admins and push the current region/province '
        . 'of every clinic and PHC service to the therapist and patient services';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $dryRun = $this->option('dry-run');
        $sync = $this->option('sync');

        $this->resyncAdmins($dryRun);

        $entities = [];

        foreach (Clinic::all() as $clinic) {
            $entities[] = [SyncUserRegionProvince::ENTITY_REHAB_SERVICE, $clinic->id, $clinic->name];
        }

        foreach (PhcService::all() as $phcService) {
            $entities[] = [SyncUserRegionProvince::ENTITY_PHC_SERVICE, $phcService->id, $phcService->name];
        }

        $failed = 0;

        foreach ($entities as [$entityName, $entityId, $name]) {
            if ($dryRun) {
                $this->line("[dry-run] {$entityName} {$entityId} ({$name})");
                continue;
            }

            if (!$sync) {
                SyncUserRegionProvince::dispatch($entityName, $entityId);
                continue;
            }

            try {
                SyncUserRegionProvince::dispatchSync($entityName, $entityId);
                $this->info("Synced {$entityName} {$entityId} ({$name})");
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("Failed {$entityName} {$entityId} ({$name}): " . $e->getMessage());
            }
        }

        $count = count($entities);
        if ($dryRun) {
            $this->info("{$count} entities would be synced.");
        } elseif ($sync) {
            $this->info("Synced " . ($count - $failed) . " of {$count} entities.");
        } else {
            $this->info("{$count} sync jobs dispatched to the queue.");
        }

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Set users.region_id of clinic admins and PHC service admins to the
     * current region of their clinic / PHC service. Other user types are not touched.
     *
     * @param bool $dryRun
     *
     * @return void
     */
    private function resyncAdmins(bool $dryRun)
    {
        $targets = [];

        foreach (Clinic::all() as $clinic) {
            $targets[] = [User::ADMIN_GROUP_CLINIC_ADMIN, 'clinic_id', $clinic->id, $clinic->region_id, $clinic->name];
        }

        foreach (PhcService::with('province')->get() as $phcService) {
            $targets[] = [
                User::ADMIN_GROUP_PHC_SERVICE_ADMIN,
                'phc_service_id',
                $phcService->id,
                $phcService->province?->region_id,
                $phcService->name,
            ];
        }

        $total = 0;

        foreach ($targets as [$type, $column, $entityId, $regionId, $name]) {
            if (!$regionId) {
                continue;
            }

            $query = User::where('type', $type)
                ->where($column, $entityId)
                ->where(function ($query) use ($regionId) {
                    $query->whereNull('region_id')->orWhere('region_id', '!=', $regionId);
                });

            if ($dryRun) {
                $ids = $query->pluck('id');
                if ($ids->isNotEmpty()) {
                    $this->line(
                        "[dry-run] {$type} " . $ids->implode(', ')
                        . " of {$column} {$entityId} ({$name}) -> region {$regionId}"
                    );
                }
                $total += $ids->count();
                continue;
            }

            $total += $query->update(['region_id' => $regionId]);
        }

        $this->info($dryRun ? "{$total} admins would get a new region." : "{$total} admins got a new region.");
    }
}
