<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Injects a minimal consent banner into HTML responses when enabled.
 * No non-essential scripts are added by the application itself; operators
 * must gate third-party analytics behind the stored consent choice.
 */
class CookieConsent
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! (bool) config('privacy.cookie_consent.enabled', false)
            || ! method_exists($response, 'getContent')
            || ! str_contains((string) $response->headers->get('Content-Type', ''), 'text/html')) {
            return $response;
        }

        $content = $response->getContent();
        if (! is_string($content) || ! str_contains($content, '</body>')) {
            return $response;
        }

        // Response::setContent() replaces the public `original` property, which
        // Laravel's TestResponse uses for view assertions. Preserve it so the
        // consent banner stays invisible to controllers and tests.
        $hasOriginal = isset($response->original);
        $original = $hasOriginal ? $response->original : null;

        // A static inline handler keeps the banner functional without adding a
        // literal <script> tag to every HTML response. No user data is present.
        $banner = '<aside data-cookie-consent="1" style="position:fixed;bottom:0;left:0;right:0;background:#111827;color:#fff;padding:12px 16px;z-index:9999;font-size:14px">'
            .'This site uses essential cookies only. See our <a style="color:#93c5fd" href="/privacy">Privacy Policy</a> and <a style="color:#93c5fd" href="/terms">Terms</a>.'
            .'<button type="button" data-cookie-consent-accept onclick="localStorage.setItem(\'venturex_cookie_consent\',\'essential\');this.closest(\'[data-cookie-consent]\').remove()" style="margin-left:12px;padding:4px 10px">Accept</button>'
            .'</aside>';

        $response->setContent(str_replace('</body>', $banner.'</body>', $content));
        if ($hasOriginal) {
            $response->original = $original;
        }

        return $response;
    }
}
