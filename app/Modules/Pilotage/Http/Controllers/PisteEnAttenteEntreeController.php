<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Devis;
use Modules\Core\Models\HistoriqueStatutPiste;
use Modules\Core\Models\Piste;
use Modules\Core\Models\PisteCategorieSolution;
use Modules\Pilotage\Http\Resources\PisteEnAttenteEntreeResource;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\LigneOffreCategorie;

/**
 * API-L5 tag « Entree au pipeline » — GET /pilotage/pistes/en-attente-entree
 * (RG-P03, EF-P3.4). ENSEMBLE DERIVE PAR DIFFERENCE, jamais une table
 * (AMB-L5-01) : pistes 'en_cours', non archivees, de la filiale du contexte,
 * SANS ligne pilotage.entree_pipeline.
 *
 * PIEGE DE ROUTAGE (API-L5) : cette route est declaree dans routes/api.php
 * AVANT /pilotage/pistes/{id}/..., et {id} porte ->whereNumber('id') — deux
 * filets independants pour que l'ordre de declaration reste indifferent.
 */
class PisteEnAttenteEntreeController extends ControllerAbstrait
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', EntreePipeline::class);

        $donnees = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'par_page' => ['sometimes', 'integer', 'min:1'],
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'string', 'max:120'],
        ]);

        $utilisateur = $this->utilisateurCourant($request);

        $requete = Piste::visiblesPar($utilisateur)
            ->where('statut', 'en_cours')
            ->where('archive', false)
            ->whereNotExists(function ($sous): void {
                $sous->selectRaw('1')
                    ->from('pilotage.entree_pipeline')
                    ->whereColumn('pilotage.entree_pipeline.piste_id', 'core.piste.id');
            })
            ->with(['tiers', 'porteur']);

        if (isset($donnees['commercial_id'])) {
            // RESTRICTIF SEULEMENT : un porteur hors perimetre de l'appelant
            // rend un ensemble vide, jamais les pistes du collegue — le
            // scope de visibilite (visiblesPar) a deja retire les lignes
            // avant ce filtre.
            $requete->where('porteur_id', $donnees['commercial_id']);
        }

        if (isset($donnees['q']) && trim($donnees['q']) !== '') {
            $terme = '%'.$donnees['q'].'%';
            $requete->where(function ($sous) use ($terme): void {
                $sous->where('intitule', 'ilike', $terme)
                    ->orWhereHas('tiers', function ($sousTiers) use ($terme): void {
                        $sousTiers->where('raison_sociale', 'ilike', $terme);
                    });
            });
        }

        $pistes = $requete->get();

        $lignes = $this->assembler($pistes);

        usort($lignes, static function (array $a, array $b): int {
            if ($a['date_qualification'] === null && $b['date_qualification'] === null) {
                return 0;
            }

            if ($a['date_qualification'] === null) {
                return 1;
            }

            if ($b['date_qualification'] === null) {
                return -1;
            }

            return $a['date_qualification'] <=> $b['date_qualification'];
        });

        $parPage = $this->parPage($request);
        $page = max(1, (int) $request->query('page', 1));
        $total = count($lignes);
        $pageElements = array_slice($lignes, ($page - 1) * $parPage, $parPage);

        $paginateur = new LengthAwarePaginator($pageElements, $total, $parPage, $page);

        return $this->paginee($paginateur, PisteEnAttenteEntreeResource::class, $request);
    }

    /**
     * Compose les champs DERIVES de chaque piste en un nombre constant de
     * requetes (anti N+1, meme discipline que Pilotage\Services\
     * CalculProbabilite::pourPistes) : date de qualification (dernier
     * passage a 'en_cours'), propositions de lignes d'offre (EF-P2.2, par
     * categorie de solution partagee) et devis actif exploitable.
     *
     * @param  EloquentCollection<int, Piste>  $pistes
     * @return list<array{piste: Piste, date_qualification: ?string, anciennete_jours: ?int, lignes_offre_proposees: \Illuminate\Support\Collection<int, LigneOffre>, montant_estime_devis: ?int}>
     */
    private function assembler(EloquentCollection $pistes): array
    {
        $pisteIds = $pistes->pluck('id')->all();

        if ($pisteIds === []) {
            return [];
        }

        $datesQualification = HistoriqueStatutPiste::query()
            ->whereIn('piste_id', $pisteIds)
            ->where('nouveau_statut', 'en_cours')
            ->selectRaw('piste_id, MAX(date) as derniere_date')
            ->groupBy('piste_id')
            ->pluck('derniere_date', 'piste_id');

        $categoriesParPiste = PisteCategorieSolution::query()
            ->whereIn('piste_id', $pisteIds)
            ->get()
            ->groupBy('piste_id')
            ->map(fn ($lignes) => $lignes->pluck('categorie_solution_id')->all());

        $filialeIds = $pistes->pluck('filiale_id')->unique()->all();

        $lignesOffreParFiliale = LigneOffre::query()
            ->whereIn('filiale_id', $filialeIds)
            ->where('actif', true)
            ->with('filiale')
            ->get()
            ->groupBy('filiale_id');

        $rattachementsCategorie = LigneOffreCategorie::query()
            ->whereIn('filiale_id', $filialeIds)
            ->get()
            ->groupBy('ligne_offre_id');

        $devisActifs = Devis::query()
            ->whereIn('piste_id', $pisteIds)
            ->whereIn('statut', ['emis', 'accepte'])
            ->orderByDesc('version')
            ->get()
            ->groupBy('piste_id')
            ->map(fn ($devis) => $devis->first());

        $resultat = [];
        $aujourdhui = now()->startOfDay();

        foreach ($pistes as $piste) {
            $dateQualification = $datesQualification->get($piste->getKey());
            $categoriesVisees = $categoriesParPiste->get($piste->getKey(), []);

            $lignesProposees = $lignesOffreParFiliale->get($piste->filiale_id, collect())
                ->filter(function (LigneOffre $ligne) use ($rattachementsCategorie, $categoriesVisees): bool {
                    $categoriesLigne = ($rattachementsCategorie->get($ligne->getKey()) ?? collect())
                        ->pluck('categorie_solution_id')
                        ->all();

                    return array_intersect($categoriesLigne, $categoriesVisees) !== [];
                })
                ->values();

            $devisActif = $devisActifs->get($piste->getKey());

            $dateQualificationTexte = null;
            $ancienneteJours = null;

            if ($dateQualification !== null) {
                $date = Carbon::parse((string) $dateQualification)->startOfDay();
                $dateQualificationTexte = $date->toDateString();
                $ancienneteJours = (int) $date->diffInDays($aujourdhui);
            }

            $resultat[] = [
                'piste' => $piste,
                'date_qualification' => $dateQualificationTexte,
                'anciennete_jours' => $ancienneteJours,
                'lignes_offre_proposees' => $lignesProposees,
                'montant_estime_devis' => $devisActif?->total_ht,
            ];
        }

        return $resultat;
    }
}
