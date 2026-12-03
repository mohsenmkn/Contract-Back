<?php

namespace Modules\Contract\App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Modules\Contract\App\Models\Contract;

class ContractMinuteController extends Controller
{
    private function authorized(): bool
    {
        return auth()->user()?->hasAnyRole(['contract_manager', 'legal_expert', 'super-admin']) ?? false;
    }

    public function index(Request $request): JsonResponse
    {
        if (!$this->authorized()) return response()->json(['message' => 'دسترسی مجاز نیست.'], 403);
        $query = \DB::table('contract_minutes')->orderBy('title');
        if ($request->filled('contract_category')) $query->where('contract_category', $request->string('contract_category'));
        return response()->json(['success' => true, 'data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        if (!$this->authorized()) return response()->json(['message' => 'دسترسی مجاز نیست.'], 403);
        $data = Validator::make($request->all(), ['title'=>'required|string|max:255','contract_category'=>'required|in:hourly,tonnage','content'=>'required|string'])->validate();
        $data['created_by'] = auth()->id(); $data['created_at'] = now(); $data['updated_at'] = now();
        $id = \DB::table('contract_minutes')->insertGetId($data);
        return response()->json(['success'=>true,'data'=>\DB::table('contract_minutes')->find($id)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if (!$this->authorized()) return response()->json(['message' => 'دسترسی مجاز نیست.'], 403);
        $data = Validator::make($request->all(), ['title'=>'required|string|max:255','contract_category'=>'required|in:hourly,tonnage','content'=>'required|string'])->validate();
        $updated = \DB::table('contract_minutes')->where('id',$id)->update($data + ['updated_at'=>now()]);
        return $updated ? response()->json(['success'=>true]) : response()->json(['message'=>'مینوت پیدا نشد.'],404);
    }

    public function destroy(int $id): JsonResponse
    {
        if (!$this->authorized()) return response()->json(['message' => 'دسترسی مجاز نیست.'], 403);
        return \DB::table('contract_minutes')->where('id',$id)->delete() ? response()->json(['success'=>true]) : response()->json(['message'=>'مینوت پیدا نشد.'],404);
    }
}
