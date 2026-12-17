<?php

namespace App\Models;

use App\Support\UnifiedShowUrl;
use Illuminate\Database\Eloquent\Model;

class LtoNotification extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public function markAsRead(): void
    {
        static::query()->whereKey($this->id)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function destination(): string
    {
        if ($this->payment_request_id) {
            $rfp = PaymentRequest::query()->find($this->payment_request_id);
            $hash = in_array($this->kind, ['registration_review', 'registration_documents', 'rfp_paid'], true)
                ? '#registration-documents'
                : '#section-request';

            return $rfp
                ? UnifiedShowUrl::forRfp($rfp, hash: $hash)
                : route('rfp.show', $this->payment_request_id).($hash === '#section-request' ? '' : $hash);
        }
        if ($this->area_transfer_request_id) {
            $transfer = AreaTransferRequest::query()->find($this->area_transfer_request_id);
            $hash = $this->kind === 'transfer_rejected' ? '#transfer-reason' : '#section-transfer';

            return $transfer
                ? UnifiedShowUrl::forTransfer($transfer, hash: $hash)
                : route('transfers.show', $this->area_transfer_request_id).($hash === '#section-transfer' ? '' : $hash);
        }
        if ($this->customer_transmittal_id) {
            $transmittal = CustomerTransmittal::query()->find($this->customer_transmittal_id);

            return $transmittal
                ? UnifiedShowUrl::forTransmittal($transmittal)
                : route('customer-transmittals.show', $this->customer_transmittal_id);
        }

        return route('lto.show', ['record' => $this->lto_record_id, 'section' => 'vehicle']).($this->kind === 'pending_transit'
            ? '#customer-transmittal' : '#dealer-receipt-confirmation');
    }
}
