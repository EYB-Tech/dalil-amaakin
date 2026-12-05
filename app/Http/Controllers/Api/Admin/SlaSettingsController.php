<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\SlaSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SlaSettingsController extends Controller
{
    public function show(SlaSettings $sla): JsonResponse
    {
        return response()->json(['data' => $sla->all()]);
    }

    public function update(Request $request, SlaSettings $sla, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(collect(SlaSettings::RULES)->map(fn ($r) => ['sometimes', ...$r])->all());
        abort_if($data === [], 422, 'Nothing to change.');

        $diff = $sla->update($data, $request->user());
        $audit->record('sla.settings_changed', $request->user(), null, $diff['before'], $diff['after']);

        return response()->json(['data' => $diff['after']]);
    }

    /** Public: what customers are told. Same numbers the settings hold. */
    public function publicShow(SlaSettings $sla): JsonResponse
    {
        return response()->json($sla->all());
    }
}
