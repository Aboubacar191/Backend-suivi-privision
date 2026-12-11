<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Pilotage\Http\Controllers\Concerns\ResoutJeuHypotheses;
use Modules\Pilotage\Http\Requests\SimulerCascadeRequest;
use Modules\Pilotage\Http\Resources\CascadeResource;
use Modules\Pilotage\Http\Resources\SimulationCascadeResource;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\HypotheseLigne;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\RepartitionCommercial;
use Modules\Pilotage\Services\CalculCascade;
use Modules\Pilotage\Services\CycleVieJeuHypotheses;

/**
 * API-L6 tag « Cascade » — GET /pilotage/cascade, POST /pilotage/cascade/simuler
 * (EF-P7.1, EF-P7.2, EF-P7.8, EF-P7.9, RG-P18, ET-P04, ADR-L6-01, ADR-L6-03).
 *
 * AUTORISATION PAR DELEGATION (ADR-L6-09) : il n'existe PAS de
 * CascadeCalculeePolicy. GET resout le jeu AVANT toute lecture, puis appelle
 * authorize('view', $jeu) ; POST /simuler ne resout aucun objet et appelle
 * authorize('create', JeuHypotheses::class) (ARB-L6-08 : simuler est un
 * geste de REDACTION, rattache a create).
 */
class CascadeController extends ControllerAbstrait
{
    use ResoutJeuHypotheses;

    public function __construct(
        private readonly CalculCascade $calculCascade,
        private readonly CycleVieJeuHypotheses $cycleVie,
    ) {}

    /**
     * docs/api.md ligne 141 — GET /pilotage/cascade ?jeu_id. La cascade
     * existe pour TOUT jeu quel que soit son statut (ARB-L6-06) : lisible
     * des le brouillon.
     */
    public function show(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'jeu_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $jeu = $this->resoudreJeuPourLecture($this->cycleVie, $donnees['jeu_id'] ?? null);

        $this->authorize('view', $jeu);

        $totalCascade = CascadeCalculee::query()
            ->where('jeu_id', $jeu->getKey())
            ->whereNull('ligne_offre_id')
            ->first();

        if ($totalCascade === null) {
            abort(404);
        }

        // Triees par pilotage_ligne_offre.ordre puis libelle (API-L6,
        // description de Cascade.lignes) : comparaison de tuples, une seule
        // passe, aucune requete supplementaire (ligneOffre deja chargee).
        $lignesCascade = CascadeCalculee::query()
            ->where('jeu_id', $jeu->getKey())
            ->whereNotNull('ligne_offre_id')
            ->with('ligneOffre')
            ->get()
            ->sort(static fn (CascadeCalculee $a, CascadeCalculee $b): int => [$a->ligneOffre->ordre, $a->ligneOffre->libelle] <=> [$b->ligneOffre->ordre, $b->ligneOffre->libelle])
            ->values();

        $hypotheses = HypotheseLigne::query()
            ->where('jeu_id', $jeu->getKey())
            ->get()
            ->keyBy('ligne_offre_id');

        $repartitionCommercial = RepartitionCommercial::query()
            ->where('jeu_id', $jeu->getKey())
            ->with('utilisateur')
            ->get();

        return (new CascadeResource([
            'jeu' => $jeu,
            'lignes' => $lignesCascade,
            'total' => $totalCascade,
            'hypotheses' => $hypotheses,
            'repartitionCommercial' => $repartitionCommercial,
        ]))->response();
    }

    /**
     * docs/api.md ligne 142 — POST /pilotage/cascade/simuler (EF-P7.9).
     * AUCUNE ECRITURE : Pilotage\Services\CalculCascade est une FONCTION
     * PURE, elle ne lit ni n'ecrit aucune table. 200, jamais 201
     * (ARB-L6-11) : rien n'est cree.
     */
    public function simuler(SimulerCascadeRequest $request): JsonResponse
    {
        $this->authorize('create', JeuHypotheses::class);

        $donnees = $request->validated();

        $resultat = $this->calculCascade->calculer(
            objectifCa: $donnees['objectif_ca'],
            tauxClosingDecimal: $donnees['taux_closing'],
            tauxPisteOffreDecimal: $donnees['taux_piste_offre'],
            rdvMoyensParOffreDecimal: $donnees['rdv_moyens_par_offre'],
            lignes: $donnees['lignes'],
        );

        /** @var list<array{ligne_offre_id: int, part: string, ticket_moyen: int}> $lignesValidees */
        $lignesValidees = $donnees['lignes'];
        $ligneOffreIds = array_column($lignesValidees, 'ligne_offre_id');
        $lignesOffre = LigneOffre::query()->whereIn('id', $ligneOffreIds)->get()->keyBy('id');
        $lignesEntree = collect($lignesValidees)->keyBy('ligne_offre_id');

        return (new SimulationCascadeResource([
            'objectifCa' => $donnees['objectif_ca'],
            'resultat' => $resultat,
            'lignesEntree' => $lignesEntree,
            'lignesOffre' => $lignesOffre,
        ]))->response();
    }
}
