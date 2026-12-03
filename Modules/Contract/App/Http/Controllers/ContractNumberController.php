<?php

namespace Modules\Contract\App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Contract\App\Services\ContractNumberGenerator;

class ContractNumberController extends Controller
{
    public function suggestion(Request $request, ContractNumberGenerator $generator): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->hasAnyRole(['super-admin', 'contract_manager', 'legal_expert']) && $user->can('contracts.create'), 403);
        abort_unless($request->query('type') === 'downstream', 422);

        return response()->json(['success' => true, 'data' => ['contract_number' => $generator->suggestDownstream()]]);
    }
}
