<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\GoldFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoldFeaturesController extends Controller
{
    public function show(GoldFeatures $gold): JsonResponse
    {
        return response()->json(['data' => $gold->all()]);
    }

    public function update(Request $request, GoldFeatures $gold, AuditLogger $audit): JsonResponse
    {
        $rules = [];
        foreach ($gold->keys() as $k) {
            $rules[$k] = ['sometimes', 'boolean'];
        }
        $data = $request->validate($rules);
        abort_if($data === [], 422, 'Nothing to change.');
        $diff = $gold->update($data, $request->user());
        $audit->record('gold.features_changed', $request->user(), null, $diff['before'], $diff['after']);

        return response()->json(['data' => $diff['after']]);
    }
}
