<?php

namespace App\Console\Commands;

use App\Models\Unit;
use App\Models\Quota;
use App\Services\MonthlyQuotaService;
use Illuminate\Console\Command;

class BackfillQuotasUnitTenant extends Command
{
    protected $signature = 'backfill:quotas-unit-tenant
                            {--dry-run : Solo muestra lo que se actualizaria, sin escribir}';

    protected $description = 'Asigna unit_tenant_id a las cuotas pendientes de unidades con tenant_pays_quota activo';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $units = Unit::where('tenant_pays_quota', true)->get();

        if ($units->isEmpty()) {
            $this->info('No hay unidades con tenant_pays_quota activo.');

            return 0;
        }

        $updated = 0;
        $skipped = [];

        foreach ($units as $unit) {
            $quotaIds = Quota::where('unit_id', $unit->id)
                ->where('status', 1)
                ->whereNull('unit_tenant_id')
                ->pluck('id');

            if ($quotaIds->isEmpty()) {
                continue;
            }

            $pivotId = MonthlyQuotaService::findActiveTenantPivotId($unit->id);

            if ($pivotId === null) {
                $skipped[] = $unit->number;

                continue;
            }

            $count = $quotaIds->count();

            if (! $dryRun) {
                Quota::whereIn('id', $quotaIds)
                    ->update(['unit_tenant_id' => $pivotId]);
            }

            $updated += $count;

            $this->line(sprintf(
                '  %s -> pivot %d (%d cuota%s)%s',
                $unit->number,
                $pivotId,
                $count,
                $count === 1 ? '' : 's',
                $dryRun ? ' [dry-run]' : ''
            ));
        }

        if ($skipped !== []) {
            $this->warn('Unidades sin inquilino activo, se omiten: '.implode(', ', $skipped));
        }

        $this->info($dryRun
            ? "Dry-run: $updated cuota(s) se actualizarian."
            : "Se actualizaron $updated cuota(s).");

        return 0;
    }
}
