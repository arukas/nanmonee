<?php

namespace App\Http\Controllers;

use App\Services\MihomoRuleSetSync;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MihomoRuleSetController extends Controller
{
    public function __invoke(Request $request, string $name, MihomoRuleSetSync $sync): Response
    {
        abort_unless($request->isSecure(), 400);

        $path = $sync->path($name);
        abort_unless($path !== null && is_file($path) && is_readable($path), 404);

        $hash = hash_file('sha256', $path);
        abort_unless(is_string($hash), 404);

        $etag = '"'.$hash.'"';
        $lastModified = CarbonImmutable::createFromTimestampUTC((int) filemtime($path));
        $headers = [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'public, max-age=3600',
            'ETag' => $etag,
            'Last-Modified' => $lastModified->toRfc7231String(),
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $ifNoneMatch = trim((string) $request->headers->get('If-None-Match', ''));
        if ($ifNoneMatch === $etag || $ifNoneMatch === 'W/'.$etag || $ifNoneMatch === '*') {
            return response('', 304, $headers);
        }

        return response()->file($path, $headers);
    }
}
