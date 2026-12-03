<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class PublicPaymentBoundary
{
    public function handle(Request $request, Closure $next)
    {
        config(['app.debug'=>false]);
        abort_unless($request->getHost() === config('public_payments.host'), 404);
        if ($request->isMethod('POST')) {
            abort_unless($request->header('Origin') === config('public_payments.origin'), 403);
        }
        $nonce = base64_encode(random_bytes(18));
        view()->share('publicNonce', $nonce);
        try {
            $response = $next($request);
        } catch (\Throwable $exception) {
            $response = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request, $exception);
        }
        $sdk = \App\Models\AppSetting::valueFor('square_environment', 'sandbox') === 'live'
            ? 'https://web.squarecdn.com' : 'https://sandbox.web.squarecdn.com';
        $pci = \App\Models\AppSetting::valueFor('square_environment', 'sandbox') === 'live'
            ? 'https://pci-connect.squareup.com' : 'https://pci-connect.squareupsandbox.com';
        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'", "script-src 'self' 'nonce-$nonce' $sdk",
            "style-src 'self' 'unsafe-inline' $sdk",
            "connect-src 'self' $sdk $pci https://o160250.ingest.sentry.io",
            "frame-src $sdk", "frame-ancestors ".config('public_payments.origin'),
            "font-src 'self' data: https://square-fonts-production-f.squarecdn.com https://d1g145x70srn7h.cloudfront.net",
            "img-src 'self' data: https:", "form-action 'self'", "base-uri 'none'", "object-src 'none'",
        ]));
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}
