<?php

namespace Modules\Pilotage\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\CritereScoring;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\OptionCritere;

/**
 * EF-P4.3, ADR-L5-03 — creation d'une nouvelle VERSION de grille de
 * scoring, TOUJOURS EN BROUILLON. score_min N'EST JAMAIS ECRIT ICI : valeur
 * CALCULEE par Pilotage\Services\ActivationGrille a l'activation (ADR-L5-04).
 */
final class VersionGrille
{
    /**
     * @param  list<array{libelle: string, description: ?string, ordre: int, source_preremplissage: ?string, options: list<array{libelle: string, points: int, ordre: int}>}>  $criteres
     */
    public function creerBrouillon(int $filialeId, Utilisateur $auteur, array $criteres): GrilleScoring
    {
        return DB::transaction(function () use ($filialeId, $auteur, $criteres): GrilleScoring {
            $version = ((int) (GrilleScoring::query()->where('filiale_id', $filialeId)->max('version') ?? 0)) + 1;

            $grille = GrilleScoring::query()->create([
                'filiale_id' => $filialeId,
                'auteur_id' => $auteur->getKey(),
                'version' => $version,
                'score_min' => 0,
                'statut' => 'brouillon',
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);

            foreach ($criteres as $critereDonnees) {
                $critere = CritereScoring::query()->create([
                    'filiale_id' => $filialeId,
                    'grille_id' => $grille->getKey(),
                    'libelle' => $critereDonnees['libelle'],
                    // M-06 (audit Pilotage du 2026-12-10) : EcritureGrilleScoringRequest
                    // valide ces deux champs en 'nullable', jamais 'required' — un
                    // client qui les omet (plutot que d'envoyer explicitement null,
                    // comme le fait le front actuel) n'a plus cette cle du tout dans
                    // validated(). Lecture defensive, sans changer le contrat.
                    'description' => $critereDonnees['description'] ?? null,
                    'ordre' => $critereDonnees['ordre'],
                    'source_preremplissage' => $critereDonnees['source_preremplissage'] ?? null,
                    'created_by' => $auteur->getKey(),
                    'updated_by' => $auteur->getKey(),
                ]);

                foreach ($critereDonnees['options'] as $optionDonnees) {
                    OptionCritere::query()->create([
                        'filiale_id' => $filialeId,
                        'critere_id' => $critere->getKey(),
                        'libelle' => $optionDonnees['libelle'],
                        'points' => $optionDonnees['points'],
                        'ordre' => $optionDonnees['ordre'],
                        'created_by' => $auteur->getKey(),
                        'updated_by' => $auteur->getKey(),
                    ]);
                }
            }

            return $grille->load('criteres.options');
        });
    }

    /**
     * ADR-L5-03 point (5) — copie la grille ACTIVE dans un nouveau
     * brouillon. score_min N'EST PAS COPIE : il sera RECALCULE a
     * l'activation du brouillon (ADR-L5-04).
     */
    public function copierDepuisActive(int $filialeId, Utilisateur $auteur): GrilleScoring
    {
        $active = GrilleScoring::query()
            ->where('filiale_id', $filialeId)
            ->where('statut', 'actif')
            ->with('criteres.options')
            ->first();

        if ($active === null) {
            throw new ConflitDonnees(
                'aucune_grille_active',
                'Aucune grille active a copier pour cette filiale.'
            );
        }

        $criteres = $active->criteres
            ->map(static fn (CritereScoring $critere): array => [
                'libelle' => $critere->libelle,
                'description' => $critere->description,
                'ordre' => $critere->ordre,
                'source_preremplissage' => $critere->source_preremplissage,
                'options' => $critere->options
                    ->map(static fn (OptionCritere $option): array => [
                        'libelle' => $option->libelle,
                        'points' => $option->points,
                        'ordre' => $option->ordre,
                    ])
                    ->all(),
            ])
            ->all();

        return $this->creerBrouillon($filialeId, $auteur, $criteres);
    }
}
