# Public payment embedding

## Current setup

config/public_payments.php defines the single allowed origin:

    'origin' => 'https://mohavedeals.com',

app/Http/Middleware/PublicPaymentBoundary.php uses it for the CSP frame-ancestors header. Other subdomains are separate origins and cannot currently embed the form.

## Proposed configuration list

Keep host and origin unchanged; other public-payment code uses them. Add a separate list in config/public_payments.php:

    'frame_ancestors' => [
        'https://mohavedeals.com',
        'https://other.mohavedeals.com',
    ],

Replace the middleware's frame-ancestors expression with:

    "frame-ancestors ".implode(' ', config('public_payments.frame_ancestors')),

To allow every HTTPS subdomain instead:

    'frame_ancestors' => [
        'https://mohavedeals.com',
        'https://*.mohavedeals.com',
    ],

The wildcard does not include the main domain, so retain its separate entry. It permits current and future subdomains; explicit entries provide tighter control.

Refresh Laravel's configuration cache after deploying configuration changes. These examples are instructions only; they have not been implemented.

## Proposal: settings textarea

Add **Allowed embedding sites** to Public Payment Settings:

- One HTTPS origin per line, such as https://mohavedeals.com.
- Allow explicit wildcard origins such as https://*.mohavedeals.com.
- Explain that origins contain no paths, and the main domain needs its own entry.
- Default to https://mohavedeals.com; require at least one valid entry.
- Validate on the server, trim whitespace, and remove duplicates. Reject bare wildcards, malformed origins, and header-injection characters.
- Save through the existing settings system; have the middleware build frame-ancestors from the saved list.
- Use the existing main-domain restriction until a valid saved list exists.
- Keep this setting separate from the public host/origin and other security rules.

Verify that listed origins can embed, unlisted origins are blocked, and wildcard entries do not implicitly allow the main domain.

Status: proposal only. No application or configuration changes made.
