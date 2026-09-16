<?php

namespace Modules\Core\Services;

use Illuminate\Support\Collection;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * US-15, CA-13 — assemble GET /moi (API-L1 schema ProfilUtilisateur).
 *
 * NOUVEAU en mission S4c (couche HTTP) : Modules\Core\Services\ServiceUtilisateur::profil()
 * (livre, non modifie) rend une forme differente de celle du contrat gele
 * API-L1 (filiale_id entier plutot que FilialeResumee, modules_actifs a
 * plat plutot que modules_par_filiale par filiale du perimetre) — a
 * signaler au tech-lead. Ce service NE remplace PAS ServiceUtilisateur, il
 * assemble specifiquement la forme exigee par le contrat, en s'appuyant sur
 * Modules\Core\Services\ActivationModule (livre) pour l'etat des modules.
 */
class ServiceProfil
{
    public function __construct(private readonly ActivationModule $activationModule) {}

    /**
     * @return array{utilisateur: Utilisateur, perimetre: Collection<int, Filiale>, modules_par_filiale: list<array{filiale_id: int, code: string, modules: list<string>}>, filiale_contexte: Filiale|null}
     */
    public function pour(Utilisateur $utilisateur): array
    {
        $utilisateur->loadMissing(['filiale', 'equipe', 'roles']);

        $filialeIds = $utilisateur->filialesAutorisees();

        /** @var Collection<int, Filiale> $filiales */
        $filiales = Filiale::query()->whereIn('id', $filialeIds)->get()->keyBy('id');

        $modulesParFiliale = $filiales->map(fn (Filiale $filiale): array => [
            'filiale_id' => $filiale->getKey(),
            'code' => $filiale->code,
            'modules' => $this->modulesActifs($filiale),
        ])->values()->all();

        $filialeContexte = count($filialeIds) === 1
            ? $filiales->get($filialeIds[0])
            : null;

        return [
            'utilisateur' => $utilisateur,
            'perimetre' => $filiales->values(),
            'modules_par_filiale' => $modulesParFiliale,
            'filiale_contexte' => $filialeContexte,
        ];
    }

    /**
     * @return list<string>
     */
    private function modulesActifs(Filiale $filiale): array
    {
        return array_values(array_filter(
            ['suivi', 'pilotage'],
            fn (string $module): bool => $this->activationModule->estActif($filiale->getKey(), $module),
        ));
    }
}
