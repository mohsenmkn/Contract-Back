<?php

namespace Modules\Signature\App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Modules\Signature\App\Http\Requests\SignDocumentRequest;
use Modules\Signature\App\Http\Resources\SignatureResource;
use Modules\Signature\App\Services\SignDocumentService;
use Modules\Signature\App\Services\SigningService;
use Modules\Signature\App\Services\OtpService;
use Modules\Signature\App\Services\SmsService;
use Modules\Signature\App\Services\SignatureImageService;
use Modules\Signature\App\Models\Signature;
use Modules\Signature\App\Models\OtpCode;
use Modules\Contract\App\Models\Contract;
use Modules\Amendment\App\Models\Amendment;
use Modules\Party\App\Models\Party;
use Modules\Contract\App\Events\ContractStatusChanged;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Exception;

class SignatureController extends Controller
{
    public function __construct(
        private SignDocumentService $signService,
        private SigningService $signingService,
        private OtpService $otpService,
        public SmsService $smsService,
    ) {}

    /**
     * لیست امضاهای در انتظار من
     */
    public function myPendingSignatures(): JsonResponse
    {
        $user = auth()->user();
        if ($user instanceof Party) {
            $signatures = Signature::query()
                ->where('signer_party_id', $user->id)
                ->where('signer_type', 'contractor')
                ->where('status', 'pending')
                ->where('signable_type', Contract::class)
                ->whereHasMorph('signable', [Contract::class], fn ($query) => $query->where('status', 'pending_contractor_sign'))
                ->with(['signable', 'partySigner'])
                ->latest()
                ->get();

            return response()->json(['success' => true, 'data' => SignatureResource::collection($signatures)]);
        }

        $signatures = Signature::awaitingUser($user)
            ->with(['signable', 'signer'])
            ->orderBy('created_at', 'desc')
            ->get()
            // Keep the pending list consistent with the detail/OTP authorization checks.
            // Role-only matches can otherwise expose stale, wrong-phase, or already-signed slots.
            ->filter(fn (Signature $signature) => $this->canAccessSignature($signature, $user))
            ->values();

        return response()->json([
            'success' => true,
            'data' => SignatureResource::collection($signatures),
        ]);
    }

    /**
     * ✅ دریافت جزئیات سند برای امضا (شامل متن قرارداد)
     */
    public function show(Signature $signature): JsonResponse
    {
        $user = auth()->user();
        // بررسی مالکیت
        if (!$this->canAccessSignature($signature, $user)) {
            return response()->json([
                'success' => false,
                'message' => 'شما دسترسی به این سند را ندارید.',
            ], 403);
        }

        $signable = $signature->signable;
        $signable->load(['party', 'creator', 'items']);
        $canViewContractDocument = !($user instanceof Party)
            || ($signable instanceof Contract && $signable->hasRequiredExecutiveSignatures());

        $data = [
            'signature' => new SignatureResource($signature),
            'document' => [
                'type' => $signable instanceof Contract ? 'contract' : 'amendment',
                'number' => $signable->contract_number ?? $signable->amendment_number,
                'subject' => $signable->subject ?? $signable->description,
                'content' => $canViewContractDocument ? ($signable->content ?? null) : null,
                'pages_count' => $canViewContractDocument ? ($signable->pages_count ?? null) : null,
                'contract_document_released' => $canViewContractDocument,
                'amount' => $signable->current_amount ?? $signable->new_amount,
                'party' => $signable->party?->name,
                'start_date' => $signable->start_date?->format('Y-m-d'),
                'end_date' => $signable->end_date ?? $signable->new_end_date,
            ],
            'has_pending_otp' => $this->otpService->getLatestPending($signable, auth()->user()) !== null,
        ];

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * ✅ درخواست ارسال کد OTP
     */
    public function requestOtp(Request $request, Signature $signature): JsonResponse
    {
        $user = auth()->user();
        if ($user instanceof Party) {
            if (!$this->canAccessSignature($signature, $user)
                || ($signature->group !== null && $signature->group !== 'contractor')
                || $signature->status !== 'pending'
                || !($signature->signable instanceof Contract)
                || $signature->signable->status !== 'pending_contractor_sign'
            ) {
                return response()->json(['success' => false, 'message' => 'این قرارداد در کارتابل امضای شما نیست.'], 403);
            }

            $rateKey = 'contractor-signature-otp:' . $user->id . ':' . $request->ip();
            if (RateLimiter::tooManyAttempts($rateKey, 3)) {
                return response()->json(['success' => false, 'message' => 'تعداد درخواست کد زیاد است. کمی بعد دوباره تلاش کنید.'], 429);
            }
            RateLimiter::hit($rateKey, 60);

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $user->forceFill(['otp_code' => Hash::make($code), 'otp_expires_at' => now()->addMinutes(5)])->save();
            $sent = $this->smsService->sendOtpCode($user->phone, $user->name, $code);
            if (!$sent['success']) {
                $user->forceFill(['otp_code' => null, 'otp_expires_at' => null])->save();
                return response()->json(['success' => false, 'message' => $sent['message'] ?? 'ارسال کد تایید انجام نشد.'], 503);
            }

            $otpId = (string) Str::uuid();
            $signature->appendOtpAudit([
                'otp_id' => $otpId,
                'code_encrypted' => Crypt::encryptString($code),
                'sent_at' => now()->toIso8601String(),
                'verified_at' => null,
                'delivery_reference' => $sent['reference_id'] ?? null,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'کد تایید به شماره موبایل پیمانکار ارسال شد.',
                'data' => ['otp_id' => $otpId, 'expires_in_seconds' => 300, 'mobile' => $this->maskMobile($user->phone)],
            ]);
        }

        if (!$this->canAccessSignature($signature)
            || ($signature->group === null && (int) $signature->signer_id !== (int) auth()->id())
        ) {
            return response()->json([
                'success' => false,
                'message' => 'دسترسی غیرمجاز.',
            ], 403);
        }

        if ($signature->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'این سند قبلاً تعیین تکلیف شده است.',
            ], 400);
        }

        try {
            try {
                app(SignatureImageService::class)->activeFor(auth()->user());
            } catch (\DomainException) {
                return response()->json([
                    'success' => false,
                    'message' => 'برای تعریف امضای الکترونیکی به واحد حقوقی و قراردادها مراجعه نمایید.',
                ], 422);
            }

            $signable = $signature->signable;
            $otp = $this->otpService->generateAndSend($signable, auth()->user(), $signature);

            return response()->json([
                'success' => true,
                'message' => 'کد تایید به شماره موبایل شما ارسال شد.',
                'data' => [
                    'otp_id' => $otp->id,
                    'expires_at' => $otp->expires_at->format('Y-m-d H:i:s'),
                    'expires_in_seconds' => now()->diffInSeconds($otp->expires_at),
                    'mobile' => $this->maskMobile(auth()->user()->mobile),
                ],
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * ✅ تایید کد OTP و امضای سند
     */
    public function verifyAndSign(Request $request, Signature $signature): JsonResponse
    {
        $user = auth()->user();
        if ($user instanceof Party) {
            $request->validate(['otp_id' => 'required|uuid', 'code' => 'required|string|size:6', 'comments' => 'nullable|string|max:1000']);

            if (!$this->canAccessSignature($signature, $user)
                || ($signature->group !== null && $signature->group !== 'contractor')
                || $signature->status !== 'pending'
                || !($signature->signable instanceof Contract)
                || $signature->signable->status !== 'pending_contractor_sign'
            ) {
                return response()->json(['success' => false, 'message' => 'این قرارداد در کارتابل امضای شما نیست.'], 403);
            }

            $verifyRateKey = 'contractor-signature-verify:' . $user->id . ':' . $request->ip();
            if (RateLimiter::tooManyAttempts($verifyRateKey, 5)) {
                return response()->json(['success' => false, 'message' => 'تعداد تلاش برای تایید کد بیش از حد مجاز است.'], 429);
            }
            RateLimiter::hit($verifyRateKey, 300);

            if (!$user->otp_code || !$user->otp_expires_at || $user->otp_expires_at->isPast() || !Hash::check($request->code, $user->otp_code)) {
                return response()->json(['success' => false, 'message' => 'کد تایید نامعتبر یا منقضی شده است.'], 422);
            }

            try {
                $signed = DB::transaction(function () use ($signature, $user, $request) {
                    $lockedSignature = Signature::query()->lockForUpdate()->findOrFail($signature->id);
                    $contract = Contract::query()->lockForUpdate()->findOrFail($lockedSignature->signable_id);
                    $party = Party::query()->lockForUpdate()->findOrFail($user->id);

                    if ($lockedSignature->status !== 'pending'
                        || !in_array($lockedSignature->group, ['contractor', null], true)
                        || (int) $contract->party_id !== (int) $party->id
                        || $contract->status !== 'pending_contractor_sign'
                        || !$party->otp_code || !$party->otp_expires_at || $party->otp_expires_at->isPast()
                        || !Hash::check($request->code, $party->otp_code)
                    ) {
                        throw new \DomainException('کد تایید نامعتبر است یا قرارداد دیگر در انتظار امضای شما نیست.');
                    }

                    $otpAudit = $lockedSignature->otp_audit ?? [];
                    $auditIndex = collect($otpAudit)->search(fn ($entry) => (string) ($entry['otp_id'] ?? '') === (string) $request->otp_id);
                    if ($auditIndex === false || !empty($otpAudit[$auditIndex]['verified_at'])) {
                        throw new \DomainException('سابقه کد تایید معتبر نیست یا قبلا استفاده شده است.');
                    }
                    try {
                        $auditedCode = Crypt::decryptString($otpAudit[$auditIndex]['code_encrypted'] ?? '');
                    } catch (\Throwable) {
                        throw new \DomainException('سابقه کد تایید قابل بررسی نیست.');
                    }
                    if (!hash_equals($auditedCode, (string) $request->code)) {
                        throw new \DomainException('کد تایید با کد ثبت‌شده برای این قرارداد مطابقت ندارد.');
                    }
                    $otpAudit[$auditIndex]['verified_at'] = now()->toIso8601String();

                    $signedAt = now();
                    $document = $party->contractorDocument;
                    $signatureImagePath = $document?->signature_image_path;
                    if (!$signatureImagePath || !\Illuminate\Support\Facades\Storage::disk('local')->exists($signatureImagePath)) {
                        throw new \DomainException('تصویر امضای پیمانکار ثبت نشده است.');
                    }
                    $signatureImage = \Illuminate\Support\Facades\Storage::disk('local')->get($signatureImagePath);
                    $snapshotPath = "signatures/snapshots/{$contract->id}/{$lockedSignature->id}.png";
                    \Illuminate\Support\Facades\Storage::disk('local')->put($snapshotPath, $signatureImage);
                    $lockedSignature->forceFill([
                        'status' => 'signed',
                        'signer_id' => null,
                        'signer_type' => 'contractor',
                        'signer_party_id' => $party->id,
                        'comments' => $request->comments,
                        'signature_hash' => hash('sha256', $contract->id . '|' . $contract->content_version . '|' . hash('sha256', (string) $contract->content) . '|' . $party->id . '|' . $signedAt->toIso8601String()),
                        'image_path' => $snapshotPath,
                        'image_hash' => hash('sha256', $signatureImage),
                        'ip_address' => $request->ip(),
                        'user_agent' => $request->userAgent(),
                        'signed_at' => $signedAt,
                        'otp_audit' => $otpAudit,
                    ])->save();
                    $party->forceFill(['otp_code' => null, 'otp_expires_at' => null])->save();

                    $contract->changeStatus('pending_unit_sign', null, 'امضای پیمانکار با کد یکبارمصرف ثبت شد.');
                    $updatedContract = $contract->fresh();
                    event(new ContractStatusChanged($updatedContract, 'pending_unit_sign', null));

                    return $lockedSignature->fresh();
                });
                RateLimiter::clear('contractor-signature-otp:' . $user->id . ':' . $request->ip());
                RateLimiter::clear($verifyRateKey);
            } catch (\Throwable $error) {
                return response()->json(['success' => false, 'message' => $error instanceof \DomainException ? $error->getMessage() : 'ثبت امضای قرارداد انجام نشد.'], 422);
            }

            return response()->json(['success' => true, 'message' => 'قرارداد با موفقیت امضا شد.', 'data' => new SignatureResource($signed)]);
        }

        $request->validate([
            'otp_id' => 'required|exists:otp_codes,id',
            'code' => 'required|string|size:6',
            'comments' => 'nullable|string|max:1000',
        ]);

        if (!$this->canAccessSignature($signature)) {
            return response()->json([
                'success' => false,
                'message' => 'دسترسی غیرمجاز.',
            ], 403);
        }

        if ($signature->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'این سند قبلاً تعیین تکلیف شده است.',
            ], 400);
        }

        $otp = OtpCode::findOrFail($request->otp_id);

        // بررسی تعلق OTP به همین سند و کاربر
        if ($otp->otpable_type !== get_class($signature->signable) ||
            $otp->otpable_id !== $signature->signable_id ||
            $otp->user_id !== auth()->id()) {
            return response()->json([
                'success' => false,
                'message' => 'کد تایید نامعتبر است.',
            ], 400);
        }

        // اعتبارسنجی کد
        if (!$this->otpService->verify($otp, $request->code, $signature)) {
            $remainingAttempts = $otp->max_attempts - $otp->attempts;

            if ($otp->isAttemptsExhausted()) {
                return response()->json([
                    'success' => false,
                    'message' => 'تعداد تلاش‌های ناموفق به پایان رسید. لطفاً کد جدیدی درخواست کنید.',
                    'data' => ['attempts_exhausted' => true],
                ], 400);
            }

            return response()->json([
                'success' => false,
                'message' => "کد وارد شده صحیح نیست. {$remainingAttempts} تلاش دیگر باقی مانده است.",
                'data' => ['remaining_attempts' => $remainingAttempts],
            ], 400);
        }

        // امضای سند
        if ($signature->group !== null && $signature->signable instanceof Contract) {
            $this->signingService->complete($signature, auth()->user(), $request->comments);
            $signature->refresh();
        } else {
            // Legacy final-approval slots did not have a signing group. Claim an
            // unassigned eligible slot only after its OTP has been verified.
            if ($this->isLegacyExecutiveSlotFor($signature, auth()->user())) {
                $signature->signer_id = auth()->id();
                $signature->role = collect(auth()->user()->getRoleNames())
                    ->first(fn (string $role) => in_array($role, $signature->allowed_roles ?? [], true))
                    ?? collect(auth()->user()->getRoleNames())->first(fn (string $role) => in_array($role, ['deputy_ceo', 'ceo', 'board_member'], true));
                $signature->save();
            }

            $signature = $this->signService->execute(
                $signature,
                'sign',
                $request->comments ?? "امضا با کد تایید OTP"
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'قرارداد با موفقیت امضا شد.',
            'data' => new SignatureResource($signature),
        ]);
    }

    /**
     * پوشاندن بخشی از شماره موبایل
     */
    private function maskMobile(string $mobile): string
    {
        if (strlen($mobile) < 7) return $mobile;
        return substr($mobile, 0, 4) . '***' . substr($mobile, -3);
    }

    private function canAccessSignature(Signature $signature, $user = null): bool
    {
        $user ??= auth()->user();
        if ($user instanceof Party) {
            return $user->canLogin()
                && $signature->signable_type === Contract::class
                && (int) $signature->signable?->party_id === (int) $user->id
                && ($signature->group === 'contractor'
                    || ($signature->group === null && $signature->signable?->status === 'pending_contractor_sign')
                    || ($signature->signer_type === 'contractor' && (int) $signature->signer_party_id === (int) $user->id));
        }
        if ($signature->group !== null) {
            if ($signature->group === 'executive') {
                return $this->canAccessExecutiveSlot($signature, $user);
            }
            return $this->signingService->canSignSlot($signature, $user);
        }

        return (int) $signature->signer_id === (int) $user->id
            || $this->isLegacyExecutiveSlotFor($signature, $user);
    }

    private function canAccessExecutiveSlot(Signature $signature, $user): bool
    {
        if ($signature->status !== 'pending' || $signature->signable_type !== Contract::class) {
            return false;
        }

        $contract = $signature->signable;
        return $contract instanceof Contract
            && $contract->status === 'pending_executive_sign'
            && (int) $signature->content_version === (int) $contract->content_version
            && $user->canSignThisContract($contract);
    }

    private function isLegacyExecutiveSlotFor(Signature $signature, $user): bool
    {
        if ($signature->group !== null
            || $signature->status !== 'pending'
            || $signature->signer_id !== null
            || $signature->signable_type !== Contract::class
        ) {
            return false;
        }

        $contract = $signature->signable;
        if (!$contract instanceof Contract || $contract->status !== 'pending_executive_sign'
            || !$user->canSignThisContract($contract)
        ) {
            return false;
        }

        $allowedRoles = $signature->allowed_roles ?? [];
        return empty($allowedRoles)
            || $user->hasAnyRole($allowedRoles);
    }

/**
* رد سند (بدون نیاز به OTP)
*/
    public function rejectDocument(Request $request, Signature $signature): JsonResponse
    {
        $request->validate([
            'comments' => 'required|string|min:3|max:1000',
        ]);

        if (!$this->canAccessSignature($signature)
            || ($signature->group === null && (int) $signature->signer_id !== (int) auth()->id())
        ) {
            return response()->json([
                'success' => false,
                'message' => 'دسترسی غیرمجاز.',
            ], 403);
        }

        if ($signature->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'این سند قبلاً تعیین تکلیف شده است.',
            ], 400);
        }

        try {
            if ($signature->group !== null && $signature->signable instanceof Contract) {
                $this->signingService->reject($signature, auth()->user(), $request->comments);
                $signature->refresh();
            } else {
                $signature = $this->signService->execute(
                    $signature,
                    'reject',
                    $request->comments
                );
            }

            return response()->json([
                'success' => true,
                'message' => 'سند با موفقیت رد شد.',
                'data' => new SignatureResource($signature),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }
}
