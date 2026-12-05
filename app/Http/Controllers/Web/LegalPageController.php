<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\LegalTextService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LegalPageController extends Controller
{
    /**
     * A published document with no open decision is public. A draft is readable only
     * through the signed preview link the admin page hands out; a plain URL is a 404.
     */
    public function show(Request $request, string $key, LegalTextService $legal): View
    {
        $document = $legal->document($key);
        abort_if($document === null, 404);
        abort_if(! $document['is_public'] && ! $request->hasValidSignature(), 404);

        return view('pages.legal', [
            'document' => $document,
            'otherDocuments' => $legal->publicDocuments(),
        ]);
    }
}
