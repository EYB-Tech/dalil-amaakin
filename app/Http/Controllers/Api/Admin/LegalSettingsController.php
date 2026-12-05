<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\LegalTextService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * The eight open legal decisions and the publish switch of each document. A
 * document can be published only after every decision it uses has a value.
 */
class LegalSettingsController extends Controller
{
    public function show(LegalTextService $legal): JsonResponse
    {
        return response()->json(['data' => $this->payload($legal)]);
    }

    public function update(Request $request, LegalTextService $legal, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'decisions' => ['sometimes', 'array'],
            'decisions.*' => ['nullable', 'string', 'max:300'],
            'published' => ['sometimes', 'array'],
            'published.*' => ['boolean'],
        ]);

        $decisions = $data['decisions'] ?? [];
        $published = $data['published'] ?? [];
        abort_if($decisions === [] && $published === [], 422, 'Nothing to change.');

        $known = array_keys($legal->decisions());
        $decisions = array_intersect_key($decisions, array_flip($known));
        $published = array_intersect_key($published, array_flip(array_keys((array) config('legal.documents'))));

        $diff = ['before' => [], 'after' => []];
        if ($decisions !== []) {
            $result = $legal->saveDecisions($decisions, $request->user());
            $diff['before']['decisions'] = $result['before'];
            $diff['after']['decisions'] = $result['after'];
        }

        foreach ($published as $key => $on) {
            $open = $legal->unresolvedFor($key);
            if ($on && $open !== []) {
                throw ValidationException::withMessages([
                    'published' => 'لا يمكن نشر «'.config("legal.documents.$key.title").'» قبل تحديد: '.implode('، ', $open),
                ]);
            }
            $result = $legal->publish($key, $on, $request->user());
            $diff['before']['published'][$key] = $result['before']['published'];
            $diff['after']['published'][$key] = $result['after']['published'];
        }

        $audit->record('legal.settings_changed', $request->user(), null, $diff['before'], $diff['after']);

        return response()->json(['data' => $this->payload($legal)]);
    }

    /** @return array<string, mixed> */
    private function payload(LegalTextService $legal): array
    {
        return [
            'decisions' => $legal->decisions(),
            'documents' => collect((array) config('legal.documents'))
                ->map(fn (array $meta, string $key): array => [
                    'key' => $key,
                    'title' => $meta['title'],
                    'route' => $meta['route'],
                    'published' => $legal->isPublished($key),
                    'is_public' => $legal->isPublic($key),
                    'unresolved' => array_keys($legal->unresolvedFor($key)),
                    'preview_url' => URL::temporarySignedRoute('legal.'.$key, now()->addHours(2)),
                ])->values()->all(),
        ];
    }
}
