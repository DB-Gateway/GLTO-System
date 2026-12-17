<?php

namespace Database\Seeders;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Services\RfpRates;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(RegionalLtoAccountsSeeder::class);
        $this->call(RegionalDealerAccountsSeeder::class);
        $this->call(DealerGmAccountsSeeder::class);
        $this->call(BranchGmAccountsSeeder::class);
        $this->call(CentralAdminAccountsSeeder::class);

        // 1. Seed the other development accounts.
        $users = [
            [
                'name' => 'Gateway IT Admin',
                'username' => 'itadmin',
                'email' => 'admin@glps.gateway.com',
                'role' => User::ROLE_IT_ADMIN,
                'brand' => null,
                'branch' => 'Head Office',
                'region' => 'ALL',
                'accessible_areas' => User::REGIONS,
                'password' => Hash::make('password'),
            ],
            [
                'name' => 'Ms. Cora',
                'username' => 'ltoadmin',
                'email' => 'ltoadmin@glps.gateway.com',
                'role' => User::ROLE_LTO_ADMIN,
                'brand' => null,
                'branch' => 'Head Office',
                'region' => 'ALL',
                'accessible_areas' => User::REGIONS,
                'password' => Hash::make('password'),
            ],
        ];

        foreach ($users as $userData) {
            User::updateOrCreate(
                ['email' => $userData['email']],
                $userData
            );
        }

        // 2. Seed Model Fee References, Payees, and Regional Presets from canonical 2026 Fee Schedule
        $this->call(ScheduledFeesSeeder::class);

        // 3. Seed LTO Records from the sheet1_seed_data.csv file
        $csvPath = storage_path('app/sheet1_seed_data.csv');
        if (file_exists($csvPath)) {
            $handle = fopen($csvPath, 'r');
            $header = fgetcsv($handle); // skip header row

            $count = 0;
            while (($row = fgetcsv($handle)) !== false) {
                if (empty($row[7]) || empty($row[8])) {
                    continue; // Skip empty rows
                }

                $branch = trim($row[1] ?: $row[2]);
                $region = trim($row[3]) ?: 'NCR';
                $releaseDate = ! empty($row[4]) ? $this->parseDate($row[4]) : null;
                $docsDate = ! empty($row[5]) ? $this->parseDate($row[5]) : null;
                $agingDays = (int) ($row[6] ?? 0);
                $brand = trim($row[7]);
                $model = trim($row[8]);
                $customer = trim($row[9]);
                $csNo = trim($row[10]);
                $engineNo = trim($row[11]);
                $chassisNo = trim($row[12]);

                $ltoFee = (float) str_replace([',', '₱', ' '], '', $row[13] ?? 0);
                $pnpFee = (float) str_replace([',', '₱', ' '], '', $row[14] ?? 200);
                $miscFee = (float) str_replace([',', '₱', ' '], '', $row[15] ?? 670);
                $totalFee = (float) str_replace([',', '₱', ' '], '', $row[16] ?? 0);

                $requestSeriesCode = trim($row[17] ?? '');
                $ltoCode = trim($row[18] ?? '');
                $ltoCodeDate = trim($row[19] ?? '');
                $ltoOrDate = trim($row[20] ?? '');
                $ltoCrDate = trim($row[21] ?? '');
                $mvFileNo = trim($row[22] ?? '');
                $plateEndingRequest = trim($row[23] ?? '');
                $plateAssignment = trim($row[24] ?? '');
                $plateAvailableDate = trim($row[25] ?? '');
                $excess = (float) str_replace([',', '₱', ' '], '', $row[26] ?? 0);
                $feedback = trim($row[27] ?? '');

                // Processor determination
                $processor = 'Augusto Ceasar Cruz';
                $procType = 'in_house';
                if (stripos($requestSeriesCode, 'RSC') !== false || stripos($feedback, 'rehistro') !== false) {
                    $processor = 'Rehistro PH';
                    $procType = 'outsource';
                }

                // Status logic based on data
                $status = 'Released';
                if (! empty($plateAssignment) && ! empty($ltoCrDate)) {
                    $status = 'Registered';
                } elseif (! empty($ltoOrDate)) {
                    $status = 'Under Registration';
                } elseif (! empty($requestSeriesCode)) {
                    $status = 'Funds Requested';
                } elseif (! empty($customer)) {
                    $status = 'Encoded';
                }

                // Plate Ending Fee rule: 5K for 1-6,9,0 and 8K for 7,8
                $endingDigit = LtoRecord::extractPlateEndingDigit($plateAssignment ?: $plateEndingRequest);
                $plateEndingFee = 0;
                if ($endingDigit !== null) {
                    $plateEndingFee = LtoRecord::calculatePlateEndingFee($endingDigit, $ltoFee);
                }

                LtoRecord::create([
                    'brand' => $brand,
                    'branch' => $branch,
                    'region' => $region,
                    'release_date' => $releaseDate,
                    'docs_received_date' => $docsDate,
                    'aging_days' => $agingDays,
                    'model' => $model,
                    'customer' => $customer,
                    'cs_no' => $csNo,
                    'engine_no' => $engineNo,
                    'chassis_no' => $chassisNo,
                    'lto_fee' => $ltoFee,
                    'pnp_fee' => $pnpFee,
                    'misc_fee' => $miscFee,
                    'total_fee' => $totalFee ?: ($ltoFee + $pnpFee + $miscFee),
                    'request_series_code' => $requestSeriesCode,
                    'lto_code' => $ltoCode,
                    'lto_code_date' => $ltoCodeDate,
                    'lto_or_date' => $ltoOrDate,
                    'lto_cr_date' => $ltoCrDate,
                    'mv_file_no' => $mvFileNo,
                    'plate_ending_request' => $plateEndingRequest,
                    'plate_assignment' => $plateAssignment,
                    'plate_available_date' => $plateAvailableDate,
                    'excess' => $excess,
                    'lto_coordinator_feedback' => $feedback,
                    'status' => $status,
                    'processor_type' => $procType,
                    'processor_name' => $processor,
                    'plate_ending_fee' => $plateEndingFee,
                    'payment_method' => 'Check',
                    'check_pay_to' => $processor,
                ]);

                $count++;
            }
            fclose($handle);
        }

        // 4. Create sample initial Request For Payment forms
        $staffUser = User::where('role', User::ROLE_LTO_STAFF)->first();
        $supervisorUser = User::where('role', User::ROLE_LTO_SUPERVISOR)->first();

        // Sample RFP 1: Initial Registration Fees
        $sampleRecords = LtoRecord::where('request_series_code', 'NIS NCR-03-001-26')->get();
        if ($sampleRecords->isNotEmpty()) {
            $totalAmount = $sampleRecords->sum('total_fee');
            $rfp = PaymentRequest::firstOrCreate(
                ['rfp_number' => 'RFP-2026-03-0001'],
                [
                    'request_type' => 'LTO Registration Fees',
                    'from_region' => 'NCR',
                    'brand' => 'NISSAN',
                    'request_series_code' => 'NIS NCR-03-001-26',
                    'batch_no' => 'Batch 01',
                    'payment_mode' => 'Check',
                    'check_pay_to' => 'NCR',
                    'total_amount' => $totalAmount,
                    'amount_in_words' => 'Sample initial funds for batch 01',
                    'purpose' => 'Payment for initial LTO registration fees (PNP, Misc, LTO) for daily released units.',
                    'status' => 'Approved',
                    'requested_by' => $staffUser?->id,
                    'approved_by' => $supervisorUser?->id,
                    'requested_date' => '2026-03-05',
                    'approved_date' => '2026-03-06',
                ]
            );

            if ($rfp->wasRecentlyCreated) {
                foreach ($sampleRecords as $rec) {
                    PaymentRequestItem::create([
                        'payment_request_id' => $rfp->id,
                        'lto_record_id' => $rec->id,
                        'item_description' => "Initial Registration: {$rec->model} ({$rec->cs_no})",
                        'amount' => $rec->total_fee,
                    ]);
                }
            }
        }
    }

    private function parseDate(string $raw): ?string
    {
        $raw = trim($raw);
        if (empty($raw)) {
            return null;
        }

        try {
            return Carbon::parse($raw)->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }
}
