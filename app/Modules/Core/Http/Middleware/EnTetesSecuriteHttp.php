<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Audit du 2026-12-06 (P2-01/P3-01) — aucun en-tete de securite HTTP n'etait
 * emis par la pile (ni ici, ni par docker/nginx/default.conf), mesure par
 * `curl -D -` : 0/5 contre 5/5 pour HubSpot/Stripe/Pipedrive. Applique a
 * TOUTE reponse (web ET api, voir bootstrap/app.php) : le front crm-b2b-
 * frontend est servi par le MEME navigateur que l'API consomme, les deux
 * surfaces doivent etre protegees.
 *
 * CSP calibree sur les domaines externes REELLEMENT references par
 * crm-b2b-frontend (grep exhaustif du 2026-12-06, pas une liste inventee) :
 * fonts.googleapis.com/fonts.gstatic.com (polices), ui-avatars.com
 * (avatars generes), api.languagetool.org (SpellCheckService). 'unsafe-
 * inline' sur style-src est necessaire : Angular (ViewEncapsulation.
 * Emulated) injecte le CSS des composants via des balises <style> au
 * runtime, sans nonce cablé dans ce projet.
 */
class EnTetesSecuriteHttp
{
    public function handle(Request $request, Closure $next): Response
    {
        $reponse = $next($request);

        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->headers->set('X-Frame-Options', 'DENY');
        $reponse->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $reponse->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        $reponse->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            "script-src 'self'",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
            "font-src 'self' https://fonts.gstatic.com",
            "img-src 'self' data: https://ui-avatars.com",
            "connect-src 'self' https://api.languagetool.org",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]));

        // RFC 6797 — HSTS n'a de sens que sur une reponse deja servie en
        // HTTPS : l'emettre sur HTTP ne protege rien et peut induire en
        // erreur un diagnostic reseau (pas de cas ou l'emettre sans l'etre).
        if ($request->isSecure()) {
            $reponse->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $reponse;
    }
}
