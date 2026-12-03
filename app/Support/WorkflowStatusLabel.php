<?php

namespace App\Support;

class WorkflowStatusLabel
{
    public const FOR_RFP_REGISTRATION = 'For RFP Registration';

    public const FOR_RFP_SHORT_PAYMENT = 'For RFP Short Payment';

    public const COMPLETED_REGISTRATION = 'Completed Registration';

    public static function for(string $status): string
    {
        return match (strtoupper(trim($status))) {
            'REGISTRATION', 'FOR REQUEST', 'FOR_REQUEST' => self::FOR_RFP_REGISTRATION,
            'SHORT PAYMENT', 'FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED', 'SHORT_PAYMENT' => self::FOR_RFP_SHORT_PAYMENT,
            'CLOSED', 'REGISTERED' => self::COMPLETED_REGISTRATION,
            'CLOSED (OR/CR CONFIRMED)', 'REGISTERED (OR/CR CONFIRMED)' => self::COMPLETED_REGISTRATION.' (OR/CR Confirmed)',
            'PENDING TRANSMITTAL (LTO)' => 'Pending Transmittal (LTO)',
            'PENDING TRANSMITTAL (DEALER)' => 'Pending Transmittal (Dealer)',
            'PENDING TRANSMITTAL (CNC)' => 'Pending Transmittal (CNC)',
            'PENDING TRANSIT', 'PENDING TRANSMITTAL', 'INCOMPLETE TRANSMITTAL', 'PARTIAL COMPLETED', 'PARTIALLY COMPLETED' => 'Pending Transmittal',
            'TRANSMITTED', 'COMPLETED' => 'Completed Transmittal',
            default => $status,
        };
    }
}
