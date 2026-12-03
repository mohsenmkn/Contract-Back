<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Party\App\Models\Party;
use Symfony\Component\HttpFoundation\Response;

class RestrictPartyToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $actor = Auth::guard('sanctum')->user();
        if (!$actor instanceof Party) return $next($request);

        $path = preg_replace('#^api/#', '', trim($request->path(), '/'));
        $onboarding = ($request->isMethod('GET') && $path === 'v1/contractor-documents/me')
            || ($request->isMethod('POST') && $path === 'v1/contractor-documents/me');
        $bootstrap = ($request->isMethod('GET') && $path === 'v1/auth/me')
            || ($request->isMethod('POST') && $path === 'v1/auth/logout');
        if (!$onboarding && !$bootstrap) {
            $documents = $actor->contractorDocument;
            $disk = \Illuminate\Support\Facades\Storage::disk('local');
            $documentsComplete = $documents
                && $documents->signature_certificate_path
                && $documents->signature_image_path
                && $disk->exists($documents->signature_certificate_path)
                && $disk->exists($documents->signature_image_path);
            if (!$documentsComplete) {
                return response()->json(['message' => 'ابتدا تصویر گواهی امضا و تصویر امضای خود را بارگذاری کنید.'], 403);
            }
        }
        $allowed = ($request->isMethod('GET') && $path === 'v1/contracts')
            // ContractController::show verifies that a Party owns the requested contract.
            || ($request->isMethod('GET') && preg_match('#^v1/contracts/\d+$#', $path) === 1)
            || ($request->isMethod('GET') && $path === 'v1/auth/me')
            || ($request->isMethod('POST') && $path === 'v1/auth/logout')
            || ($request->isMethod('GET') && $path === 'v1/contractor-documents/me')
            || ($request->isMethod('POST') && $path === 'v1/contractor-documents/me')
            || ($request->isMethod('POST') && preg_match('#^v1/signatures/\d+/(request-otp|verify-and-sign)$#', $path) === 1);

        if (!$allowed) return response()->json(['message' => 'پیمانکار فقط به فهرست قراردادهای خود دسترسی دارد.'], 403);
        return $next($request);
    }
}
