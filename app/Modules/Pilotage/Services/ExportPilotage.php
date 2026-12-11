<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\EcritureExportXlsx;
use Modules\Core\Services\JournalisationExport;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\Evaluation;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\SuiviPeriode;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (pilotage), x-exports « pilotage :
 * pipeline, cascade, suivi mensuel » (EF-P8.6, ET-06, ET-08, ET-09, ET-02,
 * ADR-L7-04). TROIS EXPORTS EXPLICITES.
 *
 * MEME DISCIPLINE QUE Modules\Suivi\Services\ExportListe : perimetre +
 * filtres, denombrement, plafond avant tout octet, journalisation avant tout
 * octet, ecriture par Modules\Core\Services\EcritureExportXlsx. AUCUNE
 * SOURCE DE suivi (ADR-L7-05) : les trois exports n'ouvrent que des tables
 * de pilotage et de core.
 *
 * PORTEE : LA FILIALE DE CONTEXTE SEULE, jamais une consolidation groupe —
 * meme decision et meme motif que Modules\Suivi\Services\ExportListe (le nom
 * de fichier reconstruit porte <code_filiale_ou_groupe>, et aucun des huit
 * exports n'est une route de consolidation).
 */
final class ExportPilotage
{
    public function __construct(
        private readonly JournalisationExport $export,
        private readonly EcritureExportXlsx $ecriture,
        private readonly VuePipeline $vuePipeline,
        private readonly ScorePerime $scorePerime,
    ) {}

    /**
     * x-exports « pilotage : pipeline » (EF-P8.6). MEMES COLONNES ET MEMES
     * FILTRES que GET /pilotage/pipeline (Modules\Pilotage\Http\Controllers\
     * PipelineController::index) : Piste::visiblesPar() APPLIQUE LA MEME
     * RESTRICTION DE VISIBILITE QUE L'ECRAN. probabilite/ca_pondere viennent
     * de Modules\Pilotage\Services\VuePipeline::composer() EN FORME GROUPEE
     * (deja livre, jamais reecrit) : AUCUNE boucle n'appelle
     * CalculProbabilite ou ValeurPiste piste par piste.
     *
     * @param  array{statut: string|null, commercial_id: int|null, ligne_offre_id: int|null}  $filtres
     */
    public function pipeline(Utilisateur $utilisateur, Filiale $filiale, array $filtres, ?string $ip): StreamedResponse
    {
        $requete = $this->requetePipelineExport($utilisateur, $filiale, $filtres);

        $total = (clone $requete)->count();

        $this->export->verifierPlafond('pipeline', $total);
        $this->export->journaliser($utilisateur->getKey(), 'pipeline', $filiale->getKey(), $filtres, $total, $ip);

        $lignes = $this->lignesExportPipeline($requete->get(), $filiale);

        return $this->ecriture->flux(
            $this->export->nomFichier('pipeline', $filiale->code, Carbon::now()),
            ['piste', 'ligne_offre', 'commercial', 'date_entree', 'etape', 'concurrence_a_entree', 'probabilite_base', 'probabilite', 'score', 'score_perime', 'valeur_piste', 'ca_pondere'],
            $lignes,
        );
    }

    /**
     * MEME REQUETE, MEMES FILTRES que GET /pilotage/pipeline (docblock de
     * pipeline() ci-dessus) — isolee pour que pipeline() compte le total
     * (clone) puis recupere les lignes SANS reconstruire les filtres.
     *
     * @param  array{statut: string|null, commercial_id: int|null, ligne_offre_id: int|null}  $filtres
     * @return Builder<Piste>
     */
    private function requetePipelineExport(Utilisateur $utilisateur, Filiale $filiale, array $filtres): Builder
    {
        return Piste::visiblesPar($utilisateur)
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->whereExists(function ($sous): void {
                $sous->selectRaw('1')
                    ->from('pilotage_entree_pipeline')
                    ->whereColumn('pilotage_entree_pipeline.piste_id', 'core_piste.id');
            })
            ->when($filtres['statut'] !== null, fn ($r) => $r->where('statut', $filtres['statut']))
            ->when($filtres['commercial_id'] !== null, fn ($r) => $r->where('porteur_id', $filtres['commercial_id']))
            ->when($filtres['ligne_offre_id'] !== null, fn ($r) => $r->whereExists(function ($sous) use ($filtres): void {
                $sous->selectRaw('1')
                    ->from('pilotage_entree_pipeline')
                    ->whereColumn('pilotage_entree_pipeline.piste_id', 'core_piste.id')
                    ->where('pilotage_entree_pipeline.ligne_offre_id', $filtres['ligne_offre_id']);
            }))
            ->with(['tiers', 'porteur']);
    }

    /**
     * Chargement par LOT (entrees, dernieres evaluations, VuePipeline::
     * composer() deja livre EN FORME GROUPEE) PUIS assemblage ligne par
     * ligne — aucune boucle n'appelle CalculProbabilite ou ValeurPiste piste
     * par piste (docblock de pipeline() ci-dessus). Une piste SANS entree
     * (jointure rompue entre-temps) est simplement omise de l'export.
     *
     * @param  Collection<int, Piste>  $pistes
     * @return list<list<mixed>>
     */
    private function lignesExportPipeline(Collection $pistes, Filiale $filiale): array
    {
        $pisteIds = $pistes->pluck('id')->all();

        $entrees = EntreePipeline::query()->whereIn('piste_id', $pisteIds)->with(['ligneOffre', 'etapeBareme'])->get()->keyBy('piste_id');
        $dernieresEvaluations = Evaluation::query()
            ->whereIn('piste_id', $pisteIds)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get()
            ->groupBy('piste_id')
            ->map(fn ($evaluations) => $evaluations->first());
        $vueParPiste = collect($this->vuePipeline->composer($pistes)['lignes'])->keyBy('piste_id');

        $lignes = [];

        foreach ($pistes as $piste) {
            $entree = $entrees->get($piste->getKey());

            if ($entree === null) {
                continue;
            }

            $lignes[] = $this->ligneExportPipeline(
                $piste,
                $entree,
                $dernieresEvaluations->get($piste->getKey()),
                $vueParPiste->get($piste->getKey()),
                $filiale,
            );
        }

        return $lignes;
    }

    /**
     * Projection d'UNE piste vers sa ligne d'export (EF-P8.6, meme ordre de
     * colonnes que l'en-tete de pipeline()) — PURE ASSEMBLAGE de valeurs
     * DEJA CHARGEES par lignesExportPipeline(), aucune requete ici.
     *
     * @param  array<string, mixed>|null  $vue
     * @return list<mixed>
     */
    private function ligneExportPipeline(Piste $piste, EntreePipeline $entree, ?Evaluation $evaluation, ?array $vue, Filiale $filiale): array
    {
        return [
            EcritureExportXlsx::texte($piste->intitule),
            EcritureExportXlsx::texte($entree->ligneOffre?->libelle),
            EcritureExportXlsx::texte($piste->porteur === null ? null : trim($piste->porteur->prenom.' '.$piste->porteur->nom)),
            EcritureExportXlsx::date($entree->date_entree),
            EcritureExportXlsx::texte($entree->etapeBareme?->libelle),
            EcritureExportXlsx::texte($entree->concurrence_a_entree),
            EcritureExportXlsx::texte($entree->probabilite_base),
            EcritureExportXlsx::texte($vue['probabilite'] ?? null),
            EcritureExportXlsx::entier($evaluation?->score),
            EcritureExportXlsx::booleen($this->scorePerime->estPerime($filiale->getKey(), $evaluation?->date)),
            EcritureExportXlsx::entier($vue['valeur_piste'] ?? 0),
            EcritureExportXlsx::entier($vue['ca_pondere'] ?? 0),
        ];
    }

    /**
     * x-exports « pilotage : cascade » (EF-P8.6). MEMES LIGNES que GET
     * /pilotage/cascade (Modules\Pilotage\Http\Controllers\
     * CascadeController::show) pour le jeu resolu par l'appelant (meme
     * regle que CascadeController — ?jeu_id ou jeu 'actif' couvrant
     * aujourd'hui, ARB-L7-06) : pilotage_cascade_calculee, BORNEE PAR
     * CONSTRUCTION (autant de lignes que la filiale a de lignes d'offre,
     * PLUS la ligne de total dont ligne_offre_id est NULL).
     */
    public function cascade(Utilisateur $utilisateur, Filiale $filiale, JeuHypotheses $jeu, ?string $ip): StreamedResponse
    {
        $requete = CascadeCalculee::query()->where('jeu_id', $jeu->getKey())->with('ligneOffre');

        $total = (clone $requete)->count();

        $this->export->verifierPlafond('cascade', $total);
        $this->export->journaliser($utilisateur->getKey(), 'cascade', $filiale->getKey(), ['jeu_id' => $jeu->getKey()], $total, $ip);

        // LA LIGNE DE TOTAL (ligne_offre_id NULL) SORT EN DERNIER : elle
        // recoit donc 1, les lignes d'offre (triees par ordre/libelle) 0 —
        // 0 < 1 place les lignes nommees AVANT le total.
        $lignes = $requete->get()
            ->sort(static fn (CascadeCalculee $a, CascadeCalculee $b): int => [$a->ligne_offre_id === null ? 1 : 0, $a->ligneOffre?->ordre, $a->ligneOffre?->libelle] <=> [$b->ligne_offre_id === null ? 1 : 0, $b->ligneOffre?->ordre, $b->ligneOffre?->libelle])
            ->values();

        return $this->ecriture->flux(
            $this->export->nomFichier('cascade', $filiale->code, Carbon::now()),
            ['ligne_offre', 'objectif_ligne', 'affaires', 'offres', 'pipeline_requis', 'rdv_requis', 'pistes_requises', 'calcule_at'],
            $lignes->map(fn (CascadeCalculee $c): array => [
                EcritureExportXlsx::texte($c->ligne_offre_id === null ? 'Total filiale' : $c->ligneOffre?->libelle),
                EcritureExportXlsx::entier($c->objectif_ligne),
                EcritureExportXlsx::entier($c->affaires),
                EcritureExportXlsx::entier($c->offres),
                EcritureExportXlsx::entier($c->pipeline_requis),
                EcritureExportXlsx::entier($c->rdv_requis),
                EcritureExportXlsx::entier($c->pistes_requises),
                EcritureExportXlsx::date($c->calcule_at),
            ]),
        );
    }

    /**
     * x-exports « pilotage : suivi mensuel » (EF-P8.6). MEMES LIGNES que GET
     * /pilotage/suivi-periode pour le jeu resolu (meme regle qu'ARB-L7-06) :
     * pilotage_suivi_periode, BORNEE PAR CONSTRUCTION (autant de lignes que
     * la duree du jeu compte de mois).
     */
    public function suiviMensuel(Utilisateur $utilisateur, Filiale $filiale, JeuHypotheses $jeu, ?string $ip): StreamedResponse
    {
        $requete = SuiviPeriode::query()->where('jeu_id', $jeu->getKey());

        $total = (clone $requete)->count();

        $this->export->verifierPlafond('suivi-mensuel', $total);
        $this->export->journaliser($utilisateur->getKey(), 'suivi-mensuel', $filiale->getKey(), ['jeu_id' => $jeu->getKey()], $total, $ip);

        $lignes = $requete->orderBy('mois')->get();

        return $this->ecriture->flux(
            $this->export->nomFichier('suivi-mensuel', $filiale->code, Carbon::now()),
            ['mois', 'ca_signe', 'affaires', 'offres_emises', 'rdv_effectues', 'pistes_qualifiees', 'pipeline_brut', 'pipeline_pondere', 'statut', 'calcule_at'],
            $lignes->map(fn (SuiviPeriode $s): array => [
                EcritureExportXlsx::date($s->mois),
                EcritureExportXlsx::entier($s->ca_signe),
                EcritureExportXlsx::entier($s->affaires),
                EcritureExportXlsx::entier($s->offres_emises),
                EcritureExportXlsx::entier($s->rdv_effectues),
                EcritureExportXlsx::entier($s->pistes_qualifiees),
                EcritureExportXlsx::entier($s->pipeline_brut),
                EcritureExportXlsx::entier($s->pipeline_pondere),
                EcritureExportXlsx::texte($s->statut),
                EcritureExportXlsx::date($s->calcule_at),
            ]),
        );
    }
}
