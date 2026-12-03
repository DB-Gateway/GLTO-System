<?php

namespace App\Models;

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
            return route('rfp.show', $this->payment_request_id)
                .(in_array($this->kind, ['registration_review', 'registration_documents', 'rfp_paid'], true)
                    ? '#registration-documents' : '');
        }
        if ($this->area_transfer_request_id) {
            return route('transfers.show', $this->area_transfer_request_id)
                .($this->kind === 'transfer_rejected' ? '#transfer-reason' : '');
        }
        if ($this->customer_transmittal_id) {
            return route('customer-transmittals.show', $this->customer_transmittal_id);
        }

        return route('lto.show', $this->lto_record_id).($this->kind === 'pending_transit'
            ? '#customer-transmittal' : '#dealer-receipt-confirmation');
    }
}
