<?php

namespace Tests\Concerns;

use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use Illuminate\Support\Facades\Storage;

trait CreatesCustomerTransmittals
{
    protected function transmitCustomerRecord(LtoRecord $record): CustomerTransmittal
    {
        $path = 'customer-transmittals/test-'.$record->id.'.pdf';
        Storage::disk('registration_documents')->put($path, "%PDF-1.4\nSigned transmittal");
        $transmittal = CustomerTransmittal::create([
            'type' => 'cash', 'status' => 'Transmitted', 'prepared_by_name' => 'LTO Staff', 'records_count' => 1,
            'vehicles' => [$record->only(['id', 'customer', 'cs_no', 'brand', 'model'])],
            'disk' => 'registration_documents', 'path' => $path, 'original_name' => 'signed-transmittal.pdf',
            'mime_type' => 'application/pdf', 'size' => 27, 'transmitted_at' => now(),
        ]);
        $record->forceFill(['customer_transmittal_id' => $transmittal->id])->save();
        $record->unsetRelation('customerTransmittal');

        return $transmittal;
    }
}
