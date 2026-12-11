<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * Decision LLM Council D4 (16/11/2026) — Onboarding atomique d'une filiale.
 *
 * Orchestre en une seule transaction DB :
 * 1. la creation de la filiale (via ServiceFiliale::creer),
 * 2. l'initialisation de sa ligne core_parametre_filiale par defaut,
 * 3. l'activation des modules demandes (via ServiceModuleFiliale::definir),
 * 4. la creation du premier dirigeant de filiale (dg_filiale, via
 *    ServiceCompteUtilisateur::creer).
 */
class OnboardingFiliale
{
    public function __construct(
        private readonly ServiceFiliale $serviceFiliale,
        private readonly ServiceModuleFiliale $serviceModuleFiliale,
        private readonly ServiceCompteUtilisateur $serviceCompteUtilisateur,
    ) {}

    /**
     * @param  array<string, mixed>  $donneesFiliale
     * @param  list<array{module: string, actif: bool}>  $modules
     * @param  array<string, mixed>  $donneesDirigeant
     * @return array{filiale: Filiale, modules: list<array{module: string, actif: bool, modifie_at: ?string}>, dirigeant: Utilisateur}
     */
    public function onboarder(
        array $donneesFiliale,
        array $modules,
        array $donneesDirigeant,
        Utilisateur $auteur,
        ?string $ip,
    ): array {
        return DB::transaction(function () use ($donneesFiliale, $modules, $donneesDirigeant, $auteur, $ip): array {
            $filiale = $this->serviceFiliale->creer($donneesFiliale, $auteur);

            $etatModules = $this->serviceModuleFiliale->definir($filiale, $modules, $auteur, $ip);

            $dirigeant = $this->serviceCompteUtilisateur->creer(
                [
                    ...$donneesDirigeant,
                    'filiale_id' => $filiale->getKey(),
                ],
                ['dg_filiale'],
                $auteur,
            );

            return [
                'filiale' => $filiale,
                'modules' => $etatModules,
                'dirigeant' => $dirigeant,
            ];
        });
    }
}
