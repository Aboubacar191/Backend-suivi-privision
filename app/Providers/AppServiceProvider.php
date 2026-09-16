<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ARCHI-L1 § standards.enveloppe_liste — UNE seule enveloppe pour
        // toute l'API, celle des LISTES ({ data, meta }), construite
        // explicitement par Modules\Core\Http\Controllers\Concerns\ReponsePaginee.
        // Les Resources UNITAIRES (Filiale, Utilisateur, ProfilUtilisateur,
        // ...) rendent le schema OpenAPI a plat, sans enveloppe "data"
        // supplementaire : le wrap par defaut de JsonResource doit donc
        // etre desactive globalement (mission S4c, couche HTTP).
        JsonResource::withoutWrapping();

        // EF-1.5, US-12 — ce depot est une API pure (routes/web.php ne sert
        // pas d'interface de reinitialisation) : AUCUNE route nommee
        // 'password.reset' n'existe. Le comportement par defaut de
        // Illuminate\Auth\Notifications\ResetPassword::resetUrl() appelle
        // route('password.reset', ...) et leve RouteNotFoundException des
        // qu'un lien de reinitialisation est envoye (POST /utilisateurs,
        // POST /auth/mot-de-passe/oubli). Le lien pointe donc vers le
        // FRONT-END (hors de ce depot, CLAUDE.md), a l'URL
        // FRONTEND_URL/mot-de-passe/reinitialiser?token=...&email=... : le
        // token brut n'est jamais expose sans passer par cette fermeture.
        ResetPassword::createUrlUsing(function (CanResetPassword $notifiable, string $token): string {
            $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');

            return sprintf(
                '%s/mot-de-passe/reinitialiser?token=%s&email=%s',
                $base,
                $token,
                urlencode($notifiable->getEmailForPasswordReset()),
            );
        });
    }
}
