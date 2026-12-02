<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = base64_encode(random_bytes(18));
        $request->attributes->set('cspNonce', $nonce);
        View::share('cspNonce', $nonce);

        $response = $next($request);
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            $inlineHandlerHashes = $this->inlineHandlerHashes();
            $connectSources = ["'self'"];
            $apiBaseUrl = config('services.ecl.api_base_url');
            if (is_string($apiBaseUrl) && $apiBaseUrl !== '') {
                $apiParts = parse_url($apiBaseUrl);
                if (isset($apiParts['scheme'], $apiParts['host'])) {
                    $apiOrigin = $apiParts['scheme'].'://'.$apiParts['host'];
                    if (isset($apiParts['port'])) {
                        $apiOrigin .= ':'.$apiParts['port'];
                    }
                    $connectSources[] = $apiOrigin;
                }
            }

            $response->headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "base-uri 'self'",
                "object-src 'none'",
                "frame-ancestors 'none'",
                "form-action 'self'",
                "script-src 'self' 'nonce-{$nonce}' https://cdn.jsdelivr.net",
                "script-src-attr ".($inlineHandlerHashes
                    ? "'unsafe-hashes' ".implode(' ', $inlineHandlerHashes)
                    : "'none'"),
                "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net",
                "font-src 'self' data: https://cdn.jsdelivr.net",
                "img-src 'self' data: https:",
                'connect-src '.implode(' ', array_unique($connectSources)),
                "media-src 'self'",
            ]));
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    private function inlineHandlerHashes(): array
    {
        static $hashes;
        if (isset($hashes)) {
            return $hashes;
        }

        $hashes = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            $markup = File::get($file->getPathname());
            $markup = preg_replace('~<script\b[^>]*>.*?</script>~is', '', $markup) ?? $markup;
            $markup = preg_replace('~<style\b[^>]*>.*?</style>~is', '', $markup) ?? $markup;
            preg_match_all('~\son[a-z][a-z0-9_-]*\s*=\s*(["\'])(.*?)\1~is', $markup, $matches);

            foreach ($matches[2] as $handler) {
                if (str_contains($handler, '{{') || str_contains($handler, '${')) {
                    continue;
                }

                $handler = trim(html_entity_decode($handler, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($handler !== '') {
                    $hashes[] = "'sha256-".base64_encode(hash('sha256', $handler, true))."'";
                }
            }
        }

        // Hash only handlers in trusted view templates; never bless rendered user input.
        return $hashes = array_values(array_unique($hashes));
    }
}
