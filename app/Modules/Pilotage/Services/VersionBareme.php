<?php

namespace Modules\Pilotage\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EtapeBareme;

/**
 * EF-P3.3, ADR-L5-03 — creation d'une nouvelle VERSION de bareme d'entree,
 * TOUJOURS EN BROUILLON (l'activation est un acte distinct,
 * Pilotage\Services\ActivationBareme). version = successeur du maximum de
 * la filiale (jamais fourni par le client, ARCHI-L5
 * standards.forme_imposee... EcritureBaremeEntree).
 */
final class VersionBareme
{
    /**
     * @param  list<array{rang: int, libelle: string, proba_avec_concurrence: string, proba_sans_concurrence: string}>  $etapes
     */
    public function creerBrouillon(int $filialeId, Utilisateur $auteur, array $etapes): BaremeEntree
    {
        return DB::transaction(function () use ($filialeId, $auteur, $etapes): BaremeEntree {
            $version = ((int) (BaremeEntree::query()->where('filiale_id', $filialeId)->max('version') ?? 0)) + 1;

            $bareme = BaremeEntree::query()->create([
                'filiale_id' => $filialeId,
                'auteur_id' => $auteur->getKey(),
                'version' => $version,
                'statut' => 'brouillon',
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);

            foreach ($etapes as $etape) {
                EtapeBareme::query()->create([
                    'filiale_id' => $filialeId,
                    'bareme_id' => $bareme->getKey(),
                    'rang' => $etape['rang'],
                    'libelle' => $etape['libelle'],
                    'proba_avec_concurrence' => $etape['proba_avec_concurrence'],
                    'proba_sans_concurrence' => $etape['proba_sans_concurrence'],
                    'created_by' => $auteur->getKey(),
                    'updated_by' => $auteur->getKey(),
                ]);
            }

            return $bareme->load('etapes');
        });
    }

    /**
     * ADR-L5-03 point (5) — « creer une version n+1 COPIE le contenu de la
     * version active dans un nouveau brouillon : c'est l'operation offerte
     * au parametreur, il ne repart pas d'une page blanche. » AUCUNE ligne
     * partagee avec la version source (duplication assumee, ADR-L5-03).
     */
    public function copierDepuisActif(int $filialeId, Utilisateur $auteur): BaremeEntree
    {
        $actif = BaremeEntree::query()
            ->where('filiale_id', $filialeId)
            ->where('statut', 'actif')
            ->with('etapes')
            ->first();

        if ($actif === null) {
            throw new ConflitDonnees(
                'aucun_bareme_actif',
                'Aucun bareme actif a copier pour cette filiale (RG-P04).'
            );
        }

        $etapes = $actif->etapes
            ->map(static fn (EtapeBareme $etape): array => [
                'rang' => $etape->rang,
                'libelle' => $etape->libelle,
                'proba_avec_concurrence' => $etape->proba_avec_concurrence,
                'proba_sans_concurrence' => $etape->proba_sans_concurrence,
            ])
            ->all();

        return $this->creerBrouillon($filialeId, $auteur, $etapes);
    }
}
