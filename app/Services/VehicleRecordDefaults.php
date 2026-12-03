<?php

namespace App\Services;

use App\Models\User;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use App\Support\VehicleFields;

class VehicleRecordDefaults
{
    /** Keep existing request integrations working without adding payment inputs to vehicles. */
    public static function forNew(array $vehicle, ?User $user): array
    {
        $brand = $vehicle['brand'] ?? self::brandFor($vehicle);
        // BRANCH and REGION are separate explicit inputs. Account defaults must
        // never silently replace a region supplied in the reviewed workbook.
        $region = VehicleFields::normalizeRegion($vehicle['region'] ?? null) ?? '';
        $fees = RfpRates::feesForVehicle($brand, $vehicle['model'] ?? null, $region, null, $vehicle['branch'] ?? null);

        return [
            'brand' => $brand,
            'region' => $region,
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            ...array_intersect_key($fees, array_flip(RfpRates::FEE_FIELDS)),
            // Series codes are assigned when a Request for Payment (or transfer) is created so RFP numbering starts at 001.
            'request_series_code' => null,
            'created_by' => $user?->id,
        ];
    }

    public static function brandFor(array $vehicle, ?array $supportedBrands = null): string
    {
        if ($entry = VehicleBranches::find($vehicle['branch'] ?? null)) {
            return $entry['brand'];
        }
        $brands = VehicleFields::branchBrands($vehicle['branch'] ?? null, $supportedBrands);
        $modelBrand = VehicleBrands::detectBrand($vehicle['model'] ?? null);

        return in_array($modelBrand, $brands, true) ? $modelBrand : ($brands[0] ?? $modelBrand ?? '');
    }
}
