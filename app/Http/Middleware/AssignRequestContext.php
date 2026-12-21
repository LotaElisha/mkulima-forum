<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request an id and a channel. Laravel's Context puts both on each
 * log line and carries them into the jobs the request queues.
 */
class AssignRequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        // Always ours. A caller's own id could be used to forge log lines.
        $id = (string) Str::uuid();

        Context::add('request_id', $id);
        Context::add('channel', $this->channel($request));

        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        return $response;
    }

    private function channel(Request $request): string
    {
        return match (true) {
            $request->is('api/sms/*') => 'sms',
            $request->is('api/ivr/*') => 'ivr',
            $request->is('admin', 'admin/*', 'api/admin/*') => 'admin',
            $request->is('api/*') && $request->header('X-Auth-Client') !== 'web' => 'app',
            default => 'web',
        };
    }
}
