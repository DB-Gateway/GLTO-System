<?php

namespace App\Support;

use App\Models\User;

class VehicleStatusFilters
{
    private const TRANSFER_LABELS = [
        'registration_transfer' => 'Outgoing Transfer',
        'incoming_transfer' => 'Incoming Transfer',
        'rejected_transfer' => 'Rejected Transfer',
    ];

    private const LABELS = [
        '' => 'Vehicle Uploaded',
        'completed_registration' => WorkflowStatusLabel::COMPLETED_REGISTRATION,
        'registration_pending' => 'LTO Registration · Pending',
        'registration_completed' => 'LTO Registration · Completed',
        'for_request' => WorkflowStatusLabel::FOR_RFP_REGISTRATION,
        'short_payment' => WorkflowStatusLabel::FOR_RFP_SHORT_PAYMENT,
        'registered' => WorkflowStatusLabel::COMPLETED_REGISTRATION,
        'need_of_or' => 'Official Receipt - copy',
        'need_of_cr' => 'Certificate of Registration - copy',
        'no_physical_plate' => 'Physical Plate',
    ];

    private static function transfers(User $user): array
    {
        if (! $user->can('view-area-transfers')) {
            return [];
        }

        $options = self::TRANSFER_LABELS;
        if (($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess()) {
            unset($options['incoming_transfer']);
        }

        return $options;
    }

    public static function completionOptions(User $user): array
    {
        if ($user->isCNC()) {
            return [
                '' => 'Vehicles Uploaded',
                'completed_registration' => WorkflowStatusLabel::COMPLETED_REGISTRATION,
                'registration_pending' => 'For LTO Registration Processing · Pending',
                'registration_completed' => 'For LTO Registration Processing · Completed',
                'original_cr_available' => 'Certificate of Registration - original',
                'pending_or_financing' => 'Official Receipt - copy',
                'pending_cr_financing' => 'Certificate of Registration - copy',
            ];
        }

        $options = self::LABELS;

        if ($user->isLtoUser() || $user->isDealers()) {
            $options['original_cr_confirmed'] = 'Original Certificate of Registration';
        }

        if (! $user->isLTOStaff()) {
            unset($options['completed_registration']);
        }
        if ($user->isDealerPortalViewer()) {
            unset($options['for_request'], $options['short_payment'], $options['registered']);
        }

        return $options + self::transfers($user);
    }

    public static function dashboardOverviewLabels(User $user): array
    {
        return [
            'vehicle_statuses' => 'Vehicle',
            'request_payment_statuses' => 'Request for Payment',
            'registration_statuses' => $user->isCNC() ? 'For LTO Registration Processing' : 'LTO Registration Status',
            'transmittal_from_lto_statuses' => 'Transmittal from LTO',
            'original_cr_statuses' => 'Certificate of Registration',
            'customer_transmittal_statuses' => 'Transmittals',
        ];
    }
}
