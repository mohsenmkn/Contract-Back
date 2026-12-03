<?php

namespace Modules\Party\App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Modules\Party\App\Models\ContractorDocument;
use Modules\Party\App\Models\Party;

class ContractorDocumentController extends Controller
{
    private const DOCUMENTS = [
        'signature_certificate' => 'signature_certificate_path',
        'signature_image' => 'signature_image_path',
    ];

    public function status(Request $request): JsonResponse
    {
        $party = $request->user();
        abort_unless($party instanceof Party, 403);

        return response()->json(['success' => true, 'data' => $this->documentStatus($party)]);
    }

    public function upload(Request $request): JsonResponse
    {
        $party = $request->user();
        abort_unless($party instanceof Party, 403);
        $validated = $request->validate([
            'document' => ['required', 'in:signature_certificate,signature_image'],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ]);
        abort_if($validated['document'] === 'signature_image' && !$validated['file']->isValid(), 422);
        if ($validated['document'] === 'signature_image') {
            abort_unless(in_array($validated['file']->getMimeType(), ['image/jpeg', 'image/png'], true), 422, 'تصویر امضا باید PNG یا JPEG باشد.');
        }

        return $this->saveDocument($party, $validated['document'], $validated['file']);
    }

    public function contractors(Request $request): JsonResponse
    {
        $this->authorizeAdministrator($request);
        $parties = Party::query()->whereIn('role', ['contractor', 'both'])
            ->with('contractorDocument')->orderBy('name')->get();

        return response()->json(['success' => true, 'data' => $parties->map(fn (Party $party) => [
            'id' => $party->id,
            'name' => $party->name,
            'phone' => $party->phone,
            'documents' => $this->documentStatus($party),
        ])]);
    }

    public function uploadForContractor(Request $request, Party $party): JsonResponse
    {
        $this->authorizeAdministrator($request);
        abort_unless($party->isContractor(), 404);
        $validated = $request->validate([
            'document' => ['required', 'in:signature_certificate,signature_image'],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ]);
        if ($validated['document'] === 'signature_image') {
            abort_unless(in_array($validated['file']->getMimeType(), ['image/jpeg', 'image/png'], true), 422, 'تصویر امضا باید PNG یا JPEG باشد.');
        }

        return $this->saveDocument($party, $validated['document'], $validated['file']);
    }

    public function showForContractor(Request $request, Party $party, string $kind)
    {
        $this->authorizeAdministrator($request);
        abort_unless(isset(self::DOCUMENTS[$kind]), 404);
        $path = $party->contractorDocument?->{self::DOCUMENTS[$kind]};
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        $mime = Storage::disk('local')->mimeType($path) ?: 'application/octet-stream';

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function saveDocument(Party $party, string $kind, $file): JsonResponse
    {
        $field = self::DOCUMENTS[$kind];
        $record = ContractorDocument::firstOrNew(['party_id' => $party->id]);
        $oldPath = $record->$field;
        if ($kind === 'signature_image') {
            $info = @getimagesize($file->getRealPath());
            abort_if(!$info || $info[0] > 4000 || $info[1] > 4000, 422, 'ابعاد تصویر امضا معتبر نیست.');
            $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
            abort_if($image === false, 422, 'فایل تصویر امضا قابل پردازش نیست.');
            imagealphablending($image, false);
            imagesavealpha($image, true);
            ob_start(); imagepng($image); $binary = (string) ob_get_clean(); imagedestroy($image);
            $path = "contractor-documents/{$party->id}/signature-" . hash('sha256', $binary) . '.png';
            Storage::disk('local')->put($path, $binary);
        } else {
            $path = $file->store("contractor-documents/{$party->id}", 'local');
        }
        $record->$field = $path;
        $record->save();
        if ($oldPath) Storage::disk('local')->delete($oldPath);
        $party->unsetRelation('contractorDocument');

        return response()->json(['success' => true, 'data' => $this->documentStatus($party)]);
    }

    private function documentStatus(Party $party): array
    {
        $record = $party->contractorDocument;

        return [
            'signature_certificate' => (bool) ($record?->signature_certificate_path && Storage::disk('local')->exists($record->signature_certificate_path)),
            'signature_image' => (bool) ($record?->signature_image_path && Storage::disk('local')->exists($record->signature_image_path)),
            'complete' => (bool) ($record?->signature_certificate_path && $record?->signature_image_path
                && Storage::disk('local')->exists($record->signature_certificate_path)
                && Storage::disk('local')->exists($record->signature_image_path)),
        ];
    }

    private function authorizeAdministrator(Request $request): void
    {
        abort_unless($request->user()?->hasRole('super-admin'), 403);
    }
}
