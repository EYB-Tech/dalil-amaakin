<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Identity captures come from the camera as JSON. A multipart upload (a file picker) is refused outright, whatever
 * the route would have done with it. Part of "no file upload path" (PRD section 19, phase 2).
 */
class JsonOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && ! $request->isJson()) {
            abort(415, 'Send application/json. Captures come from the camera, not from file uploads.');
        }
        if ($request->allFiles() !== []) {
            abort(415, 'File uploads are not accepted.');
        }

        return $next($request);
    }
}
