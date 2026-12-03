<?php

namespace Modules\Party\App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\Routing\Controller;
use Modules\Auth\App\Services\AuthService;
use Modules\Party\App\Models\Party;

class ContractorAuthController extends Controller
{
    public function sendOtp(Request $request, AuthService $sms): JsonResponse
    {
        $data = $request->validate(['mobile' => ['required', 'regex:/^09\d{9}$/']]);
        $key = 'contractor-login:' . $data['mobile'] . ':' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 3)) return response()->json(['message' => 'تعداد درخواست کد زیاد است. کمی بعد دوباره تلاش کنید.'], 429);
        RateLimiter::hit($key, 60);

        $party = Party::query()->where('phone', $data['mobile'])->whereIn('role', ['contractor', 'both'])->where('is_active', true)->first();
        if (!$party) return response()->json(['message' => 'پیمانکار فعالی با این شماره موبایل ثبت نشده است.'], 404);

        $code = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);
        $party->forceFill(['otp_code' => Hash::make($code), 'otp_expires_at' => now()->addMinutes(5)])->save();
        if (!$sms->sendSmsViaMsgway($party->phone, $code)) {
            $party->forceFill(['otp_code' => null, 'otp_expires_at' => null])->save();
            return response()->json(['message' => 'ارسال کد تایید انجام نشد.'], 503);
        }

        return response()->json(['message' => 'کد ورود ارسال شد.', 'expires_in' => 300]);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $data = $request->validate(['mobile' => ['required', 'regex:/^09\d{9}$/'], 'otp' => 'required|string|size:5']);
        $key = 'contractor-login-verify:' . $data['mobile'] . ':' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) return response()->json(['message' => 'تعداد تلاش بیش از حد مجاز است.'], 429);
        RateLimiter::hit($key, 300);

        $party = Party::query()->where('phone', $data['mobile'])->whereIn('role', ['contractor', 'both'])->where('is_active', true)->first();
        if (!$party || !$party->otp_code || !$party->otp_expires_at || $party->otp_expires_at->isPast() || !Hash::check($data['otp'], $party->otp_code)) {
            throw ValidationException::withMessages(['otp' => ['کد ورود نامعتبر یا منقضی شده است.']]);
        }

        $party->forceFill(['otp_code' => null, 'otp_expires_at' => null])->save();
        RateLimiter::clear($key);
        RateLimiter::clear('contractor-login:' . $data['mobile'] . ':' . $request->ip());

        return response()->json([
            'message' => 'ورود موفق بود.',
            'token' => $party->createToken('contractor-portal')->plainTextToken,
            'user' => ['id' => $party->id, 'name' => $party->name, 'mobile' => $party->phone, 'party_id' => $party->id, 'is_contractor' => true, 'roles' => ['contractor'], 'permissions' => ['contracts.read']],
        ]);
    }
}
