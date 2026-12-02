<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds conservative, privacy-safe SEO/OpenGraph metadata to HTML responses
 * that do not already declare it. No user data, tokens or query strings are
 * included in canonical URLs.
 */
class SeoMetadata
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! (bool) config('seo.enabled', true)
            || ! method_exists($response, 'getContent')
            || ! str_contains((string) $response->headers->get('Content-Type', ''), 'text/html')) {
            return $response;
        }

        $content = $response->getContent();
        if (! is_string($content) || ! str_contains($content, '</head>')) {
            return $response;
        }

        // Response::setContent() replaces the public `original` property, which
        // Laravel's TestResponse uses for view assertions. Preserve it so HTML
        // injection stays invisible to controllers and tests.
        $hasOriginal = isset($response->original);
        $original = $hasOriginal ? $response->original : null;

        if (str_contains($content, 'name="description"') && str_contains($content, 'property="og:title"')) {
            return $response;
        }

        $title = (string) config('seo.site_name', config('app.name', 'VentureX ERP & CRM'));
        $description = (string) config('seo.description', 'VentureX ERP & CRM — unified operations, CRM and finance.');
        $canonical = URL::to($request->path());

        $meta = '<meta name="description" content="'.e($description).'">'
            .'<meta property="og:type" content="website">'
            .'<meta property="og:title" content="'.e($title).'">'
            .'<meta property="og:description" content="'.e($description).'">'
            .'<meta property="og:url" content="'.e($canonical).'">'
            .'<link rel="canonical" href="'.e($canonical).'">';

        $response->setContent(str_replace('</head>', $meta.'</head>', $content));
        if ($hasOriginal) {
            $response->original = $original;
        }

        return $response;
    }
}
