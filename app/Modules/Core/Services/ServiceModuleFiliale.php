<?php

namespace Modules\Core\Services;

use Modules\Core\Models\Filiale;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;

/**
 * US-14, RGL1-02, CA-18 — assemble l'etat des DEUX modules d'une filiale
 * pour GET/PUT /filiales/{id}/modules (API-L1 schema ListeModuleFiliale).
 *
 * NOUVEAU en mission S4c (couche HTTP), pour la meme raison que
 * ServiceFiliale/ServiceEquipe : Modules\Core\Services\ActivationModule
 * (livre, non modifie) porte deja activer()/desactiver()/estActif(), mais
 * aucun service ne formattait la paire {module, actif, modifie_at} attendue
 * par le contrat — un controleur qui interrogerait core.module_filiale
 * directement violerait CLAUDE.md § 4 (« le controleur n'accede jamais
 * directement a la base »).
 */
class ServiceModuleFiliale
{
    /** @var list<string> */
    private const MODULES = ['suivi', 'pilotage'];

    public function __construct(private readonly ActivationModule $activationModule) {}

    /**
     * @return list<array{module: string, actif: bool, modifie_at: ?string}>
     */
    public function etat(Filiale $filiale): array
    {
        $lignes = ModuleFiliale::query()
            ->where('filiale_id', $filiale->getKey())
            ->get()
            ->keyBy('module');

        return array_map(function (string $module) use ($lignes): array {
            /** @var ModuleFiliale|null $ligne */
            $ligne = $lignes->get($module);

            return [
                'module' => $module,
                'actif' => $ligne !== null && $ligne->actif,
                'modifie_at' => $ligne?->updated_at?->toJSON(),
            ];
        }, self::MODULES);
    }

    /**
     * @param  list<array{module: string, actif: bool}>  $modules
     * @return list<array{module: string, actif: bool, modifie_at: ?string}>
     */
    public function definir(Filiale $filiale, array $modules, Utilisateur $auteur, ?string $ip): array
    {
        foreach ($modules as $entree) {
            if ($entree['actif']) {
                $this->activationModule->activer($filiale, $entree['module'], $auteur, $ip);
            } else {
                $this->activationModule->desactiver($filiale, $entree['module'], $auteur, $ip);
            }
        }

        return $this->etat($filiale);
    }
}
