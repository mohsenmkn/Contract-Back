<?php

namespace Modules\Contract\App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Alert\App\Http\Resources\AlertResource;
use Modules\Amendment\App\Http\Resources\AmendmentResource;
use Modules\Contract\App\Models\Contract;
use Modules\Guarantee\App\Http\Resources\GuaranteeResource;
use Modules\Invoice\App\Http\Resources\InvoiceResource;
use Modules\Party\App\Http\Resources\PartyResource;
use Modules\Party\App\Models\Party;
use Modules\Signature\App\Http\Resources\SignatureResource;

class ContractResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isContractor = $request->user() instanceof Party;
        $documentReleased = $this->resource->getAttribute('contract_document_released');
        $canViewContractDocument = !$isContractor || ($documentReleased === null
            ? $this->resource->hasRequiredExecutiveSignatures()
            : (bool) $documentReleased);

        return [
            'id' => $this->id,
            'contract_number' => $this->contract_number,
            'subject' => $this->subject,
            'type' => $this->type,
            'contract_category' => $this->contract_category ?? 'hourly',
            'type_label' => $this->type === 'upstream' ? 'کارفرما' : 'پیمانکار',
            'parent_contract_id' => $this->parent_contract_id,
            'is_within_employer_contract' => $this->type === 'downstream' && $this->parent_contract_id !== null,
            'status' => $this->status,
            'status_label' => $this->getStatusLabel(),
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'initial_amount' => (float) $this->initial_amount,
            'current_amount' => (float) $this->current_amount,
            'requires_device_count_addendum' => (bool) $this->requires_device_count_addendum,
            'device_count_warning' => $this->device_count_warning,
            'currency' => $this->currency,
            'description' => $this->description,
            'requires_guarantee' => (bool) $this->requires_guarantee,
            'guarantee_type' => $this->guarantee_type,
            'guarantee_instrument_type' => $this->guarantee_instrument_type,
            'requires_board_signature' => (bool) $this->requires_board_signature,
            'has_guarantee' => $this->resource->relationLoaded('guarantees')
                ? $this->guarantees->contains(fn ($guarantee) => $guarantee->status === 'active')
                : (bool) ($this->resource->getAttribute('has_guarantee') ?? false),

            'content' => $canViewContractDocument ? $this->content : null,
            'pages_count' => $canViewContractDocument ? ($this->pages_count ?? $this->calculatePagesCount()) : null,
            'content_version' => $this->content_version ?? '1.0',
            'has_content' => $canViewContractDocument && $this->resource->hasContent(),
            'content_summary' => $canViewContractDocument ? $this->resource->getContentSummary(200) : null,
            'contract_document_released' => $canViewContractDocument,


            'party' => new PartyResource($this->whenLoaded('party')),
            'creator' => new UserResource($this->whenLoaded('creator')),
            'approver' => new UserResource($this->whenLoaded('approver')),
            'approved_at' => $this->approved_at?->format('Y-m-d H:i:s'),
            'items' => ContractItemResource::collection($this->whenLoaded('items')),
            'amendments' => AmendmentResource::collection($this->whenLoaded('amendments')),
            'signatures' => SignatureResource::collection($this->whenLoaded('signatures')),
            'alerts' => AlertResource::collection($this->whenLoaded('alerts')),
            'invoices' => InvoiceResource::collection($this->whenLoaded('invoices')),
            'guarantees' => GuaranteeResource::collection($this->whenLoaded('guarantees')),
            'amendments_count' => $this->amendments_count ?? $this->amendments?->count() ?? 0,
            'is_expiring' => $this->isExpiring(),
            'days_remaining' => $this->end_date?->diffInDays(now(), false),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),


            'status_color' => $this->status_color,
            'status_icon' => $this->status_icon,
            'unit' => new \Modules\Organization\App\Http\Resources\UnitResource($this->whenLoaded('unit')),
            'requesting_user' => new UserResource($this->whenLoaded('requestingUser')),
            'parent_contract' => new self($this->whenLoaded('parentContract')),
            'approved_by' => new UserResource($this->whenLoaded('approver')),
            'notified_at' => $this->notified_at?->format('Y-m-d H:i:s'),
            'notification_letter' => $this->notification_letter_data,
            'notification_employer_name' => config('app.contract_employer_name', config('app.name')),
            'executive_signatures' => $this->whenLoaded('executiveSignatures'),
            'can_transition_to' => $this->getAvailableTransitions(),



        ];
    }

    private function getStatusLabel(): string
    {
        return match($this->status) {
            'pending_contract_review' => 'در انتظار بررسی واحد قراردادها',
            'draft' => 'پیش‌نویس',
            'pending_legal_review' => 'در انتظار بررسی حقوقی',
            'legal_draft' => 'پیش‌نویس حقوقی',
            'rejected_by_legal' => 'رد شده توسط حقوقی',
            'pending_contractor_sign' => 'در انتظار امضای پیمانکار',
            'pending_guarantee' => 'در انتظار دریافت ضمانت',
            'pending_unit_sign' => 'در انتظار امضای واحد متقاضی',
            'pending_legal_sign' => 'در انتظار امضای حقوقی',
            'pending_executive_sign' => 'در انتظار امضای مدیران مجاز',
            'pending_notification' => 'در انتظار ابلاغ',
            'active' => 'فعال',
            'expiring' => 'در حال اتمام',
            'completed' => 'خاتمه یافته',
            'terminated' => 'فسخ شده',
            default => $this->status,
        };
    }

    private function getAvailableTransitions(): array
    {
        $allowed = Contract::TRANSITIONS[$this->status] ?? [];
        return array_map(fn($s) => [
            'status' => $s,
            'label' => Contract::STATUSES[$s] ?? $s,
        ], $allowed);
    }
}
