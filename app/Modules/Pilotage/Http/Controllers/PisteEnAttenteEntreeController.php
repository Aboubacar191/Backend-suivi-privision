<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Devis;
use Modules\Core\Models\HistoriqueStatutPiste;
use Modules\Core\Models\Piste;
use Modules\Core\Models\PisteCategorieSolution;
use Modules\Core\Models\Utilisateur;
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

        $pistes = $this->pistesEnAttente($this->utilisateurCourant($request), $donnees);
        $lignes = $this->assembler($pistes);

        $this->trierParAnciennete($lignes);

        return $this->reponse($request, $lignes);
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @return EloquentCollection<int, Piste>
     */
    private function pistesEnAttente(Utilisateur $utilisateur, array $donnees): EloquentCollection
    {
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

        if (isset($donnees['q']) && trim((string) $donnees['q']) !== '') {
            $this->restreindreParRecherche($requete, (string) $donnees['q']);
        }

        return $requete->get();
    }

    /**
     * @param  Builder<Piste>  $requete
     */
    private function restreindreParRecherche(Builder $requete, string $q): void
    {
        $terme = '%'.$q.'%';

        $requete->where(function ($sous) use ($terme): void {
            $sous->where('intitule', 'ilike', $terme)
                ->orWhereHas('tiers', function ($sousTiers) use ($terme): void {
                    $sousTiers->where('raison_sociale', 'ilike', $terme);
                });
        });
    }

    /**
     * @param  list<array<string, mixed>>  $lignes
     */
    private function trierParAnciennete(array &$lignes): void
    {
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
    }

    /**
     * @param  list<array<string, mixed>>  $lignes
     */
    private function reponse(Request $request, array $lignes): JsonResponse
    {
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
     * @return list<array{piste: Piste, date_qualification: ?string, anciennete_jours: ?int, lignes_offre_proposees: EloquentCollection<int, LigneOffre>, montant_estime_devis: ?int}>
     */
    private function assembler(EloquentCollection $pistes): array
    {
        $pisteIds = $pistes->pluck('id')->all();

        if ($pisteIds === []) {
            return [];
        }

        [$datesQualification, $categoriesParPiste, $devisActifs] = $this->donneesDeBase($pisteIds);
        [$lignesOffreParFiliale, $rattachementsCategorie] = $this->referentielLignesOffre($pistes->pluck('filiale_id')->unique()->all());

        $resultat = [];
        $aujourdhui = now()->startOfDay();

        foreach ($pistes as $piste) {
            $resultat[] = $this->ligne($piste, $aujourdhui, $datesQualification, $categoriesParPiste, $lignesOffreParFiliale, $rattachementsCategorie, $devisActifs);
        }

        return $resultat;
    }

    /**
     * @param  list<int>  $pisteIds
     * @return array{0: Collection<int, mixed>, 1: Collection<int, list<int>>, 2: Collection<int, Devis>}
     */
    private function donneesDeBase(array $pisteIds): array
    {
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

        $devisActifs = Devis::query()
            ->whereIn('piste_id', $pisteIds)
            ->whereIn('statut', ['emis', 'accepte'])
            ->orderByDesc('version')
            ->get()
            ->groupBy('piste_id')
            ->map(fn ($devis) => $devis->first());

        return [$datesQualification, $categoriesParPiste, $devisActifs];
    }

    /**
     * @param  list<int>  $filialeIds
     * @return array{0: Collection<int|string, EloquentCollection<int, LigneOffre>>, 1: Collection<int|string, EloquentCollection<int, LigneOffreCategorie>>}
     */
    private function referentielLignesOffre(array $filialeIds): array
    {
        $lignesOffreParFiliale = LigneOffre::query()
            ->whereIn('filiale_id', $filialeIds)
            ->where('actif', true)
            ->get()
            ->groupBy('filiale_id');

        $rattachementsCategorie = LigneOffreCategorie::query()
            ->whereIn('filiale_id', $filialeIds)
            ->get()
            ->groupBy('ligne_offre_id');

        return [$lignesOffreParFiliale, $rattachementsCategorie];
    }

    /**
     * @param  Collection<int, mixed>  $datesQualification
     * @param  Collection<int, list<int>>  $categoriesParPiste
     * @param  Collection<int|string, EloquentCollection<int, LigneOffre>>  $lignesOffreParFiliale
     * @param  Collection<int|string, EloquentCollection<int, LigneOffreCategorie>>  $rattachementsCategorie
     * @param  Collection<int, Devis>  $devisActifs
     * @return array{piste: Piste, date_qualification: ?string, anciennete_jours: ?int, lignes_offre_proposees: EloquentCollection<int, LigneOffre>, montant_estime_devis: ?int}
     */
    private function ligne(Piste $piste, Carbon $aujourdhui, Collection $datesQualification, Collection $categoriesParPiste, Collection $lignesOffreParFiliale, Collection $rattachementsCategorie, Collection $devisActifs): array
    {
        $categoriesVisees = $categoriesParPiste->get($piste->getKey(), []);

        $lignesProposees = $lignesOffreParFiliale->get($piste->filiale_id, new EloquentCollection)
            ->filter(function (LigneOffre $ligne) use ($rattachementsCategorie, $categoriesVisees): bool {
                $categoriesLigne = ($rattachementsCategorie->get($ligne->getKey()) ?? new EloquentCollection)
                    ->pluck('categorie_solution_id')
                    ->all();

                return array_intersect($categoriesLigne, $categoriesVisees) !== [];
            })
            ->values();

        $devisActif = $devisActifs->get($piste->getKey());

        $dateQualification = $datesQualification->get($piste->getKey());
        $dateQualificationTexte = null;
        $ancienneteJours = null;

        if ($dateQualification !== null) {
            $date = Carbon::parse((string) $dateQualification)->startOfDay();
            $dateQualificationTexte = $date->toDateString();
            $ancienneteJours = (int) $date->diffInDays($aujourdhui);
        }

        return [
            'piste' => $piste,
            'date_qualification' => $dateQualificationTexte,
            'anciennete_jours' => $ancienneteJours,
            'lignes_offre_proposees' => $lignesProposees,
            'montant_estime_devis' => $devisActif?->total_ht,
        ];
    }
}
