<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Log;
use Modules\Core\Models\JournalAudit as JournalAuditModele;
use Throwable;

/**
 * ARCHI-L1 § filtres_cumules.filtre_2_perimetre.journalisation_du_refus.
 *
 * Point d'ecriture UNIQUE de core.journal_audit. Les Policies ne l'appellent
 * pas a la main : elles passent par
 * Modules\Core\Policies\Concerns\VerifiePerimetre::dansLePerimetre(), qui
 * appelle refusPerimetre() puis rend false. Le middleware
 * Modules\Core\Http\Middleware\ContexteFiliale fait de meme pour un
 * X-Filiale-Id force.
 *
 * ECRITURE SYNCHRONE, hors transaction metier (ET-06) : un refus doit etre
 * journalise meme si l'operation qui l'a declenche ne va pas plus loin.
 * NON BLOQUANT : un echec d'ecriture du journal ne doit jamais faire
 * echouer la reponse HTTP — il est avale et logue applicativement.
 */
class JournalAudit
{
    /**
     * RGL1-03, CA-14, CA-17 — refus d'acces par perimetre.
     *
     * Signature FIXEE par ARCHI-L1 (contrat gele) : (?int, ?int, string,
     * ?int, string). Le detail route/methode exige par le contenu documente
     * de la table est ajoute ICI, en lisant le contexte HTTP courant quand
     * il existe (jamais en contexte console) — ce service reste le SEUL
     * endroit de tout core a le faire, pour tenir « un seul endroit a ne pas
     * oublier ».
     */
    public function refusPerimetre(
        ?int $utilisateurId,
        ?int $filialeVisee,
        string $objetType,
        ?int $objetId,
        string $ip,
    ): void {
        $this->enregistrer(
            utilisateurId: $utilisateurId,
            action: 'refus_perimetre',
            objetType: $objetType,
            objetId: $objetId,
            avant: null,
            apres: [
                'filiale_visee' => $filialeVisee,
                'route' => $this->routeCourante(),
                'methode' => $this->methodeCourante(),
            ],
            ip: $ip,
        );
    }

    /**
     * Ecriture generale, utilisee par les autres services (connexion,
     * echec_connexion, deconnexion, desactivation_utilisateur,
     * modification_perimetre, activation_module — ARCHI-L1 § modele_donnees
     * « core.journal_audit »).
     *
     * @param  array<string, mixed>|null  $avant
     * @param  array<string, mixed>|null  $apres
     */
    public function enregistrer(
        ?int $utilisateurId,
        string $action,
        ?string $objetType,
        ?int $objetId,
        ?array $avant,
        ?array $apres,
        ?string $ip,
    ): void {
        try {
            JournalAuditModele::query()->create([
                'utilisateur_id' => $utilisateurId,
                'action' => $action,
                'objet_type' => $objetType,
                'objet_id' => $objetId,
                'avant' => $avant,
                'apres' => $apres,
                // ip inet PostgreSQL : une chaine vide n'est pas une adresse
                // valide, elle doit devenir NULL (contexte console).
                'ip' => $ip === null || $ip === '' ? null : $ip,
            ]);
        } catch (Throwable $exception) {
            // Non bloquant (ARCHI-L1) : le 403/reponse part quand meme, un
            // journal casse ne doit jamais devenir un deni de service.
            Log::error('journal_audit : echec d\'ecriture', [
                'action' => $action,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    private function routeCourante(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        return request()->route()?->getName() ?? request()->path();
    }

    private function methodeCourante(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        return request()->method();
    }
}
