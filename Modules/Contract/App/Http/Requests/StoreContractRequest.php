<?php

namespace Modules\Contract\App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreContractRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = auth()->user();
        return $user?->hasAnyRole(['super-admin', 'contract_manager', 'legal_expert'])
            && $user?->can('contracts.create')
            && ($this->input('type') !== 'upstream' || $user->can('contracts.review'));
    }

    public function rules(): array
    {
        return [
            'subject' => 'required|string|max:255',
            'party_id' => 'required|exists:parties,id',
            'unit_id' => 'required|exists:organizational_units,id',
            'contract_number' => [
                'required', 'string', 'max:100', 'unique:contracts,contract_number',
                $this->input('type') === 'downstream' ? 'regex:/^\d{4}\/\d+$/' : 'string',
            ],
            'parent_contract_id' => $this->input('type') === 'downstream'
                ? 'required|integer|exists:contracts,id'
                : 'nullable|integer|exists:contracts,id',
            'type' => 'required|in:upstream,downstream',
            'contract_category' => 'required|in:hourly,tonnage',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
            'amount' => 'required|numeric|min:0',
            'currency' => 'nullable|string|max:10',
            'description' => 'nullable|string',
            'content' => 'nullable|string',  // ✅ جدید - متن قرارداد
            'items' => 'required|array|min:1',
            'items.*.item_code' => 'required_with:items|string|max:50',
            'items.*.description' => 'required_with:items|string',
            'items.*.unit' => 'required_with:items|string|max:50',
            'items.*.quantity' => $this->input('type') === 'upstream'
                ? 'nullable|numeric|min:0'
                : 'required_with:items|numeric|min:0',
            'items.*.unit_price' => $this->input('type') === 'upstream'
                ? 'nullable|numeric|min:0'
                : 'required_with:items|numeric|min:0',
            'items.*.total_price' => 'nullable|numeric|min:0',
            'items.*.device_count' => 'required|integer|min:1',
            'items.*.employer_contract_item_id' => 'nullable|integer|exists:contract_items,id',
        ];
    }

    public function messages(): array
    {
        return [
            'subject.required' => 'موضوع قرارداد الزامی است.',
            'party_id.required' => 'طرف قرارداد الزامی است.',
            'party_id.exists' => 'طرف قرارداد نامعتبر است.',
            'parent_contract_id.required' => 'برای ثبت قرارداد پیمانکاری، قرارداد کارفرمایی را انتخاب کنید.',
            'type.in' => 'نوع قرارداد باید کارفرمایی یا پیمانکاری باشد.',
            'end_date.after' => 'تاریخ پایان باید بعد از تاریخ شروع باشد.',
            'amount.min' => 'مبلغ قرارداد نمی‌تواند منفی باشد.',
            'items.*.item_code' => 'کد ایتم الزامیست',
            'items.required' => 'حداقل یک آیتم دارای تعداد دستگاه ثبت کنید.',
            'items.*.device_count.required' => 'تعداد دستگاه برای هر آیتم الزامی است.',
            'items.*.device_count.integer' => 'تعداد دستگاه باید عدد صحیح باشد.',
            'items.*.device_count.min' => 'تعداد دستگاه باید حداقل ۱ باشد.',
        ];
    }
}
