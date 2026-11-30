<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Storefront API answers in the shopper's language: the SPA sends its current
 * i18n language as Accept-Language, so validation and coupon messages come back
 * in Arabic or English without a frontend lookup table.
 */
final class SetStorefrontLocale
{
    private const SUPPORTED = ['ar', 'en'];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/*')) {
            $locale = $this->preferredLocale((string) $request->header('Accept-Language', ''));

            if ($locale !== null) {
                app()->setLocale($locale);
            }
        }

        return $next($request);
    }

    private function preferredLocale(string $header): ?string
    {
        foreach (explode(',', $header) as $part) {
            $tag = mb_strtolower(mb_trim(explode(';', $part)[0]));
            $language = explode('-', $tag)[0];

            if (in_array($language, self::SUPPORTED, true)) {
                return $language;
            }
        }

        return null;
    }
}
