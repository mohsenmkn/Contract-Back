<?php

namespace Modules\Contract\App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Contract\App\Models\Contract;
use Modules\Party\App\Models\Party;

class AutomationContractImportController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->hasAnyRole(['super-admin', 'contract_manager', 'legal_expert']) && $user->can('contracts.create'), 403);

        $data = $request->validate(['entity_number' => ['required', 'string', 'max:100']]);
        $entityNumber = $this->latinDigits($data['entity_number']);

        $source = DB::connection('sqlsrv_automation')
            ->table('dbo.Entity_Starting_Contractors')
            ->where('EntityNumber', $entityNumber)
            ->first();

        if (!$source) {
            return response()->json(['message' => 'اطلاعاتی برای این شماره نامه در اتوماسیون پیدا نشد.'], 404);
        }

        $partyQuery = Party::query();
        $nationalId = $this->latinDigits((string) ($source->NationalId ?? ''));
        $mobile = $this->latinDigits((string) ($source->Mobile ?? ''));
        $party = $nationalId !== '' ? (clone $partyQuery)->where('national_id', $nationalId)->first() : null;
        if (!$party && $mobile !== '') $party = $partyQuery->where('phone', $mobile)->first();

        $projectName = trim((string) ($source->Project ?? ''));
        $parentContract = $projectName === '' ? null : Contract::query()
            ->where('type', 'upstream')
            ->whereIn('status', ['active', 'expiring'])
            ->where(function ($query) use ($projectName) {
                $query->where('contract_number', $projectName)->orWhere('subject', $projectName);
            })
            ->with('items')
            ->first();

        $period = max(1, (int) ($source->ContractPeriod ?? 1));
        $items = [];
        for ($index = 1; $index <= 6; $index++) {
            $model = $source->{'DeviceType' . $index} ?? null;
            if (empty($model) && $index === 1) $model = $source->DeviceType ?? null;
            $plate = $source->{'Plate' . $index} ?? null;
            $deviceCode = $source->{'DeviceCode' . $index} ?? null;
            $dailyHours = $source->{'DailyOperation' . $index} ?? null;
            $monthlyHours = $source->{'MonthlyOperation' . $index} ?? null;
            $hourlyRate = $source->{'AmountPerHour' . $index} ?? null;
            $monthlyAmount = $source->{'MonthlyAmount' . $index} ?? null;

            if (collect([$model, $plate, $deviceCode, $dailyHours, $monthlyHours, $hourlyRate, $monthlyAmount])->every(fn ($value) => $value === null || $value === '')) continue;

            $unitPrice = (float) ($hourlyRate ?: 0);
            $monthlyHoursValue = (float) ($monthlyHours ?: ((float) $dailyHours * 30));
            if ($monthlyHoursValue <= 0 && $unitPrice > 0 && (float) $monthlyAmount > 0) {
                $monthlyHoursValue = (float) $monthlyAmount / $unitPrice;
            }
            $quantity = $monthlyHoursValue > 0 ? $monthlyHoursValue : $period;
            $unit = 'ساعت';

            $employerItem = null;
            if ($parentContract) {
                $employerItem = $parentContract->items->first(fn ($item) => $deviceCode && trim((string) $item->item_code) === trim((string) $deviceCode));
                if (!$employerItem && $model) {
                    $employerItem = $parentContract->items->first(fn ($item) => mb_stripos((string) $item->description, (string) $model) !== false);
                }
            }

            $items[] = [
                'item_code' => mb_substr((string) ($deviceCode ?: 'AUTO-' . str_pad((string) $index, 2, '0', STR_PAD_LEFT)), 0, 50),
                'description' => trim((string) ($model ?: ($source->DeviceType ?? 'مدل نامشخص'))),
                'unit' => $unit,
                'quantity' => round($quantity, 3),
                'unit_price' => round($unitPrice, 2),
                'total_price' => round((float) ($monthlyAmount ?: ($quantity * $unitPrice)) * $period, 2),
                'device_count' => 1,
                'employer_contract_item_id' => $employerItem?->id,
            ];
        }

        $deviceCount = max(0, (int) ($source->NumberOfDevices ?? count($items)));
        if ($items) {
            foreach ($items as $index => &$item) {
                $item['device_count'] = $deviceCount >= count($items) ? 1 : ($index < $deviceCount ? 1 : 0);
            }
            unset($item);
            if ($deviceCount > count($items)) $items[0]['device_count'] += $deviceCount - count($items);
        }

        $startDate = $source->ContractStartDate ? date('Y-m-d', strtotime((string) $source->ContractStartDate)) : null;
        $endDate = $source->ContractEndDate ? date('Y-m-d', strtotime((string) $source->ContractEndDate)) : null;

        return response()->json([
            'success' => true,
            'data' => [
                'entity_number' => (string) $source->EntityNumber,
                'letter_date' => $source->Date,
                'arrival_date' => $source->ArrivalDate,
                'subject' => $source->Subject,
                'contractor' => [
                    'name' => $source->NameAndFamily,
                    'national_id' => $source->NationalId,
                    'phone' => $source->Mobile,
                    'address' => $source->Address,
                    'account_number' => $source->AccountNumber,
                    'account_holder_name' => $source->AccountHolderName,
                    'existing_party' => $party ? [
                        'id' => $party->id,
                        'name' => $party->name,
                        'national_id' => $party->national_id,
                        'phone' => $party->phone,
                        'address' => $party->address,
                        'bank_account' => $party->bank_account,
                        'bank_account_holder' => $party->bank_account_holder,
                        'bank_name' => $party->bank_name,
                        'role' => $party->role,
                        'type' => $party->type,
                    ] : null,
                ],
                'project' => $projectName,
                'parent_contract' => $parentContract ? ['id' => $parentContract->id, 'contract_number' => $parentContract->contract_number, 'subject' => $parentContract->subject] : null,
                'number_of_devices' => (int) ($source->NumberOfDevices ?? count($items)),
                'start_date' => $startDate,
                'end_date' => $endDate,
                'period_months' => $period,
                'descriptions' => $source->Descriptions,
                'items' => $items,
            ],
        ]);
    }

    private function latinDigits(string $value): string
    {
        return strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }
}
