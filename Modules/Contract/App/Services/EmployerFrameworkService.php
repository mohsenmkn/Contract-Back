<?php

namespace Modules\Contract\App\Services;

use Illuminate\Validation\ValidationException;
use Modules\Contract\App\Models\Contract;
use Modules\Contract\App\Models\ContractItem;

class EmployerFrameworkService
{
    /** Reserve downstream device counts against an active employer contract. */
    public function validateAllocation(
        ?int $employerContractId,
        string $contractType,
        array $items,
        ?int $currentContractId = null,
    ): array {
        $mappedItemIds = array_filter(array_column($items, 'employer_contract_item_id'));

        if ($contractType === 'upstream') {
            if ($mappedItemIds) {
                throw ValidationException::withMessages([
                    'items' => 'ردیف‌های قرارداد کارفرمایی نمی‌توانند به ردیف قرارداد دیگری متصل شوند.',
                ]);
            }
            return [];
        }

        if ($contractType !== 'downstream' || !$employerContractId) {
            throw ValidationException::withMessages([
                'parent_contract_id' => 'برای ثبت قرارداد پیمانکاری، قرارداد کارفرمایی را انتخاب کنید.',
            ]);
        }

        if (!$items) {
            throw ValidationException::withMessages([
                'items' => 'برای قرارداد پیمانکاری در چهارچوب، دست‌کم یک ردیف الزامی است.',
            ]);
        }

        $employer = Contract::query()->lockForUpdate()->find($employerContractId);
        if (!$employer || $employer->type !== 'upstream' || !in_array($employer->status, ['active', 'expiring'], true)) {
            throw ValidationException::withMessages([
                'parent_contract_id' => 'قرارداد کارفرمایی انتخاب‌شده معتبر یا فعال نیست.',
            ]);
        }

        if (count($mappedItemIds) !== count($items)) {
            throw ValidationException::withMessages([
                'items' => 'تمام ردیف‌های قرارداد پیمانکاری باید به یک ردیف از قرارداد کارفرمایی متصل شوند.',
            ]);
        }

        $employerItems = $employer->items()
            ->whereIn('id', array_unique($mappedItemIds))
            ->where('is_active', true)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($employerItems->count() !== count(array_unique($mappedItemIds))) {
            throw ValidationException::withMessages([
                'items' => 'یکی از ردیف‌های انتخاب‌شده متعلق به قرارداد کارفرمایی انتخابی نیست یا فعال نیست.',
            ]);
        }

        $requestedDevicesByItem = [];

        foreach ($items as $item) {
            $sourceId = (int) $item['employer_contract_item_id'];
            $requestedDevicesByItem[$sourceId] = ($requestedDevicesByItem[$sourceId] ?? 0) + (int) ($item['device_count'] ?? 0);
        }

        $allocatedDevices = ContractItem::query()
            ->whereIn('employer_contract_item_id', array_keys($requestedDevicesByItem))
            ->whereHas('contract', function ($query) use ($employer, $currentContractId) {
                $query->where('parent_contract_id', $employer->id)
                    ->where('type', 'downstream')
                    ->where('status', '!=', 'terminated')
                    ->when($currentContractId, fn ($q) => $q->where('id', '!=', $currentContractId));
            })
            ->selectRaw('employer_contract_item_id, SUM(device_count) as allocated_devices')
            ->groupBy('employer_contract_item_id')
            ->pluck('allocated_devices', 'employer_contract_item_id');

        $deviceWarnings = [];
        foreach ($requestedDevicesByItem as $sourceId => $count) {
            $sourceItem = $employerItems->get($sourceId);
            $limit = $sourceItem->device_count;
            if ($limit === null && mb_stripos((string) $sourceItem->unit, 'دستگاه') !== false) {
                $limit = (int) $sourceItem->quantity;
            }
            if ($limit === null) {
                if ($count > 0) {
                    $deviceWarnings[] = "سقف تعداد دستگاه برای ردیف «{$sourceItem->description}» در قرارداد کارفرمایی ثبت نشده است؛ تعداد باید در الحاقیه بررسی شود.";
                }
                continue;
            }

            $available = max(0, (int) $limit - (int) ($allocatedDevices[$sourceId] ?? 0));
            if ($count > $available) {
                $deviceWarnings[] = "تعداد دستگاه در ردیف «{$sourceItem->description}» ({$count}) از سقف ثبت‌شده قرارداد کارفرمایی ({$available} دستگاه باقیمانده) بیشتر است؛ افزایش تعداد باید در الحاقیه ثبت شود.";
            }
        }

        return $deviceWarnings;
    }

    /** @return array<int, int|null> remaining device count keyed by employer contract item ID */
    public function remainingQuantities(Contract $employer, ?int $excludeContractId = null): array
    {
        $itemIds = $employer->items()->pluck('id');
        if ($itemIds->isEmpty()) {
            return [];
        }

        $allocated = ContractItem::query()
            ->whereIn('employer_contract_item_id', $itemIds)
            ->whereHas('contract', function ($query) use ($employer, $excludeContractId) {
                $query->where('parent_contract_id', $employer->id)
                    ->where('type', 'downstream')
                    ->where('status', '!=', 'terminated')
                    ->when($excludeContractId, fn ($q) => $q->where('id', '!=', $excludeContractId));
            })
            ->selectRaw('employer_contract_item_id, SUM(COALESCE(device_count, 0)) as allocated_devices')
            ->groupBy('employer_contract_item_id')
            ->pluck('allocated_devices', 'employer_contract_item_id');

        $remaining = [];
        foreach ($employer->items as $item) {
            $limit = $item->device_count;
            if ($limit === null && mb_stripos((string) $item->unit, 'دستگاه') !== false) {
                $limit = (int) $item->quantity;
            }
            $remaining[$item->id] = $limit === null
                ? null
                : max(0, (int) $limit - (int) ($allocated[$item->id] ?? 0));
        }

        return $remaining;
    }

}
