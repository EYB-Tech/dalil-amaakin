<?php

namespace App\Http\Controllers\Web;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Services\LegalTextService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LegalPageController extends Controller
{
    /**
     * A draft is readable by an admin only; guests get a 404 until the document is
     * published and every open decision in it has a value.
     */
    public function show(Request $request, string $key, LegalTextService $legal): View
    {
        $document = $legal->document($key);
        abort_if($document === null, 404);

        $user = $request->user();
        $isAdmin = $user !== null && $user->role === UserRole::Admin;
        abort_if(! $document['is_public'] && ! $isAdmin, 404);

        return view('pages.legal', [
            'document' => $document,
            'otherDocuments' => $legal->publicDocuments(),
        ]);
    }
}
