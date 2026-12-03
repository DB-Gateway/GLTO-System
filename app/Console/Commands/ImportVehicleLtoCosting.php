<?php

namespace App\Console\Commands;

use App\Models\ModelFeeReference;
use App\Services\RfpRates;
use App\Services\VehicleLtoCosting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class ImportVehicleLtoCosting extends Command
{
    protected $signature = 'fees:import-costing {--dry-run : Preview the full 2026 workbook fee changes without saving}';

    protected $description = 'Apply the complete 2026 vehicle fee breakdowns, preserving saved requests';

    public function handle(): int
    {
        $changes = VehicleLtoCosting::plan(overwrite: true);
        $created = count(array_filter($changes, fn ($row) => $row['id'] === null));
        $this->line('Source: '.VehicleLtoCosting::SOURCE);
        $this->line(count($changes).' changes: '.$created.' new model presets, '.(count($changes) - $created).' existing presets to update.');
        $this->table(['Action', 'Brand', 'Model', 'Area', 'LTO', 'PNP', 'MISC', 'Convenience', 'Service', 'Total', 'Workbook range'], array_map(fn ($row) => [
            $row['id'] === null ? 'Add' : 'Update', $row['brand'], $row['model'], $row['region'],
            ...array_map(fn ($field) => number_format((float) ($row[$field] ?? 0), 2, '.', ''), ['lto_fee', 'pnp_fee', 'misc_fee', 'convenience_fee', 'service_fee']),
            number_format(RfpRates::feeTotal($row), 2, '.', ''), $row['source'],
        ], $changes));
        $missing = VehicleLtoCosting::missingPrices();
        $this->warn(count($missing).' workbook models have no LTO price. Existing estimates are retained; no price is invented.');
        if ($this->option('dry-run')) {
            $this->info('Preview only. No database changes were made.');

            return self::SUCCESS;
        }
        if ($changes === []) {
            $this->info('All complete workbook presets are already current.');

            return self::SUCCESS;
        }

        $backup = 'fee-costing-backups/'.now()->format('Ymd-His-u').'.json';
        $saved = Storage::disk('local')->put($backup, json_encode([
            'source' => VehicleLtoCosting::SOURCE,
            'existing_fees' => ModelFeeReference::orderBy('id')->get()->toArray(),
            'planned_changes' => $changes,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        if (! $saved) {
            $this->error('The fee backup could not be saved. No database changes were made.');

            return self::FAILURE;
        }
        VehicleLtoCosting::apply($changes);
        $this->info('Complete workbook fee presets imported. Backup: '.Storage::disk('local')->path($backup));

        return self::SUCCESS;
    }
}
