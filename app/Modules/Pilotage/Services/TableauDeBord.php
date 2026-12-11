<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\HistoriqueStatutPiste;
use Modules\Core\Models\ParametreFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DeviseDeConsolidation;
use Modules\Core\Services\PerimetreDeConsolidation;
use Modules\Pilotage\Models\CascadeCalculee;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\RepartitionCommercial;
use Modules\Pilotage\Models\SuiviPeriode;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (pilotage), EF-P8.4.
 *
 * SEULE METHODE LIVREE PAR CETTE MISSION : groupe(), pour
 * GET /pilotage/previsions/groupe (ARCHI-L7-ADDENDUM, ADR-L7-11).
 * commercial(), responsable() et direction() sont HORS PERIMETRE.
 *
 * LIMITATION DOCUMENTEE (rapport de livraison) : pipeline_brut et
 * pipeline_pondere sont LUS DEPUIS LE SNAPSHOT pilotage_suivi_periode du
 * mois courant (meme source que Modules\Pilotage\Http\Resources\
 * SuiviPeriodeResource), PAS RECALCULES EN DIRECT via Modules\Pilotage\
 * Services\VuePipeline : recalculer en direct sur un perimetre de dix
 * filiales exigerait une resolution de probabilite/evaluation par piste qui
 * romprait l'egalite du nombre de requetes entre 1 et 10 filiales
 * (seuils_qualite « UN ECART DE UN REJETTE LE LOT »). Consequence assumee :
 * une filiale dont pilotage:calculer-suivi-periode n'a pas encore tourne ce
 * mois-ci affiche un pipeline a 0, pas une erreur.
 *
 * ca_signe, LUI, RESTE MESURE EN DIRECT (API-L7, LigneConsolidationPilotage :
 * « RESTE MESURE MEME SANS JEU ») — meme regle que Modules\Pilotage\
 * Services\CaSigne (RG-P15, docs/calculs.md § 7), mais en UNE requete
 * GROUPEE (GROUP BY filiale_id) au lieu d'un appel par filiale, pour la
 * MEME raison d'egalite du nombre de requetes.
 *
 * CHAQUE AGREGAT PORTE UN whereIn('filiale_id', $perimetreEffectif)
 * EXPLICITE EN PLUS du Global Scope (ADR-L7-11 decision (5)).
 */
final class TableauDeBord
{
    private const DUREE_COMPTABILISATION_MOIS_PAR_DEFAUT = 12;

    public function __construct(
        private readonly PerimetreDeConsolidation $perimetreDeConsolidation,
        private readonly DeviseDeConsolidation $deviseDeConsolidation,
        private readonly VuePipeline $vuePipeline,
        private readonly ScorePerime $scorePerime,
        private readonly CalculRythme $calculRythme,
        private readonly ResolveurParametreFiliale $parametres,
    ) {}

    /**
     * API-L7 operationId=tableauDeBordCommercialPilotage (EF-P8.1). SOURCES
     * FERMEES (ADR-L6-03) : pilotage_entree_pipeline, pilotage_evaluation
     * (via ScorePerime), pilotage_cascade_calculee, cote core uniquement
     * core_piste, core_devis. AUCUNE TABLE DE suivi.
     *
     * @param  array{jeu_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    public function commercial(Utilisateur $sujet, Filiale $filiale, JeuHypotheses $jeu, array $filtres): array
    {
        $jourDeReference = Carbon::now();

        $pistesAuPipeline = $this->pistesAuPipelineIds($filiale, $sujet->getKey(), $filtres['categorie_solution_id']);
        $vue = $this->vuePipeline->composer(Piste::query()->whereIn('id', $pistesAuPipeline)->get(['id']));
        $scoresPerimes = $this->scorePerime->compterDansPipeline($filiale->getKey(), $pistesAuPipeline);

        $parLigneOffre = $this->lignesPerformanceOffre($filiale, $jeu, $sujet->getKey(), $filtres['categorie_solution_id']);

        // part_objectif/objectif_ca/ca_signe/ecart_absolu : MEME CALCUL que
        // ligneParCommercial() (responsable()), EXPOSE ICI EN PLUS pour que
        // /pilotage/tableaux-de-bord/commercial reste consultable par le
        // commercial SUR LUI-MEME (TableauDeBordPolicy::voirCommercial()
        // l'autorise deja) sans dependre de /responsable, qui le lui refuse
        // explicitement. caSigneParPorteur() etait deja calcule en interne
        // par rythmeRequisPourCommercial() mais jamais rendu au client —
        // signale dans le rapport de livraison, ferme ici (aucune nouvelle
        // table, aucune nouvelle regle : meme lecture que RG-P15).
        $partLigne = RepartitionCommercial::query()->where('jeu_id', $jeu->getKey())->where('utilisateur_id', $sujet->getKey())->first();
        $partObjectif = $partLigne?->part;
        $objectifCa = $partObjectif === null ? null : CalculCascade::demiSup($jeu->objectif_ca * CalculCascade::enDixMilliemes($partObjectif), 10000);
        $caSigne = $this->caSigneParPorteur($filiale, [$sujet->getKey()])[$sujet->getKey()] ?? 0;

        $rythmeRequis = $this->rythmeRequisPourCommercial($sujet, $filiale, $jeu, $jourDeReference, $partLigne, $caSigne);

        // realise_mois_courant : reponse a l'ecart "mini-barres de Mon rythme"
        // (rapport de livraison precedent) — decision utilisateur du
        // 2026-09-30 : AUCUN acces suivi->pilotage n'a finalement ete
        // necessaire (et n'en a donc pas ete cree malgre l'autorisation
        // donnee, cf. ADR-L6-03 en tete de ce fichier, "SOURCES FERMEES...
        // AUCUNE TABLE DE suivi") — les quatre compteurs se lisent ENTIEREMENT
        // dans core : core_activite (RDV, via type_activite.compte_rdv,
        // RG-P12) et core_historique_statut_piste (entrees en pipeline et
        // gains, en ajout seul, RG-22).
        $realiseMoisCourant = $this->realiseMoisCourantPourCommercial($sujet->getKey(), $jourDeReference);

        return [
            'commercial' => ['id' => $sujet->getKey(), 'nom' => $sujet->nom, 'prenom' => $sujet->prenom],
            'filiale' => $this->filialeResume($filiale),
            'jeu' => $this->jeuResume($jeu),
            'jour_de_reference' => $jourDeReference->toDateString(),
            'part_objectif' => $partObjectif,
            'objectif_ca' => $objectifCa,
            'ca_signe' => $caSigne,
            'ecart_absolu' => $objectifCa === null ? null : $caSigne - $objectifCa,
            'pipeline' => [
                'pistes' => count($pistesAuPipeline),
                'brut' => $vue['totaux']['pipeline_brut'],
                'pondere' => $vue['totaux']['pipeline_pondere'],
            ],
            'scores_perimes' => $scoresPerimes,
            'rythme_requis' => $rythmeRequis,
            'realise_mois_courant' => $realiseMoisCourant,
            'par_ligne_offre' => $parLigneOffre,
        ];
    }

    /**
     * API-L7 operationId=tableauDeBordResponsablePilotage (EF-P8.2).
     * AGREGATION GROUPEE PAR COMMERCIAL EN UNE REQUETE (ScorePerime::
     * compterParPorteur, VuePipeline sur l'ensemble puis regroupement en
     * memoire) : jamais une requete par membre.
     *
     * @param  array{jeu_id: int|null, equipe_id: int|null, commercial_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    public function responsable(Utilisateur $utilisateur, Filiale $filiale, JeuHypotheses $jeu, array $filtres): array
    {
        $equipe = $this->resoudreEquipeCible($utilisateur, $filiale, $filtres['equipe_id']);
        $membres = $this->membresCibles($filiale, $equipe, $filtres);
        $membreIds = $membres->pluck('id')->all();

        $pistesAuPipeline = $this->pistesActivesAuPipeline($filiale, $membreIds, $filtres['categorie_solution_id']);
        $vue = $this->vuePipeline->composer($pistesAuPipeline);

        $pipelineParPorteur = $this->pipelineParPorteur($vue['lignes'], $pistesAuPipeline->pluck('porteur_id', 'id'));

        $caSigneParPorteur = $this->caSigneParPorteur($filiale, $membreIds);
        $scores = $this->scorePerime->compterParPorteur($filiale->getKey(), $pistesAuPipeline->pluck('id')->all());
        $repartition = RepartitionCommercial::query()->where('jeu_id', $jeu->getKey())->get()->keyBy('utilisateur_id');

        $parCommercial = $membres->map(fn (Utilisateur $membre): array => $this->ligneParCommercial(
            $membre,
            $pipelineParPorteur,
            $caSigneParPorteur,
            $scores,
            $repartition,
            $jeu,
        ))->values()->all();

        return [
            'equipe' => $equipe === null ? null : ['id' => $equipe->getKey(), 'libelle' => $equipe->libelle],
            'filiale' => $this->filialeResume($filiale),
            'jeu' => $this->jeuResume($jeu),
            'jour_de_reference' => Carbon::now()->toDateString(),
            'totaux' => $this->totauxPipelineParCommercial($parCommercial),
            'par_commercial' => $parCommercial,
        ];
    }

    /**
     * Membres cibles de responsable() — filtre d'equipe (RESOLUE par
     * resoudreEquipeCible(), jamais recalculee ici) PUIS de commercial
     * explicite (EF-P8.2).
     *
     * @param  array{equipe_id: int|null, commercial_id: int|null}  $filtres
     * @return Collection<int, Utilisateur>
     */
    private function membresCibles(Filiale $filiale, ?Equipe $equipe, array $filtres): Collection
    {
        return Utilisateur::query()
            ->where('core_utilisateur.filiale_id', $filiale->getKey())
            ->when($equipe !== null, fn ($requete) => $requete->where('equipe_id', $equipe->getKey()))
            ->when($equipe === null && $filtres['equipe_id'] !== null, fn ($requete) => $requete->whereRaw('1 = 0'))
            ->when($filtres['commercial_id'] !== null, fn ($requete) => $requete->where('id', $filtres['commercial_id']))
            ->orderBy('id')
            ->get(['id', 'nom', 'prenom', 'equipe_id']);
    }

    /**
     * Pistes AU PIPELINE (meme definition que pistesAuPipelineIds ci-dessus)
     * restreintes aux $membreIds de responsable() — aucun membre -> aucune
     * piste (whereRaw('1 = 0'), jamais un IN() vide qui retournerait tout).
     *
     * @param  list<int>  $membreIds
     * @return Collection<int, Piste>
     */
    private function pistesActivesAuPipeline(Filiale $filiale, array $membreIds, ?int $categorieSolutionId): Collection
    {
        return Piste::query()
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->whereNotIn('statut', ['gagnee', 'perdue', 'abandonnee', 'veille'])
            ->when($membreIds !== [], fn ($requete) => $requete->whereIn('porteur_id', $membreIds), fn ($requete) => $requete->whereRaw('1 = 0'))
            ->when($categorieSolutionId !== null, fn ($requete) => $requete->whereHas(
                'categoriesSolution',
                fn ($sous) => $sous->where('categorie_solution_id', $categorieSolutionId)
            ))
            ->whereExists(static function ($sous): void {
                $sous->selectRaw('1')->from('pilotage_entree_pipeline')->whereColumn('pilotage_entree_pipeline.piste_id', 'core_piste.id');
            })
            ->get(['id', 'porteur_id']);
    }

    /**
     * Regroupement EN MEMOIRE du pipeline (VuePipeline::composer(), deja
     * livre) par porteur — jamais une requete par membre (docblock de
     * responsable()).
     *
     * @param  list<array<string, mixed>>  $ligneParPiste
     * @param  Collection<int, int>  $porteurParPiste
     * @return array<int, array{pistes: int, brut: int, pondere: int}>
     */
    private function pipelineParPorteur(array $ligneParPiste, Collection $porteurParPiste): array
    {
        $pipelineParPorteur = [];

        foreach ($ligneParPiste as $ligne) {
            $porteurId = (int) $porteurParPiste->get($ligne['piste_id']);
            $pipelineParPorteur[$porteurId]['pistes'] = ($pipelineParPorteur[$porteurId]['pistes'] ?? 0) + 1;
            $pipelineParPorteur[$porteurId]['brut'] = ($pipelineParPorteur[$porteurId]['brut'] ?? 0) + $ligne['valeur_piste'];
            $pipelineParPorteur[$porteurId]['pondere'] = ($pipelineParPorteur[$porteurId]['pondere'] ?? 0) + $ligne['ca_pondere'];
        }

        return $pipelineParPorteur;
    }

    /**
     * Projection d'UN commercial dans responsable() — PURE ASSEMBLAGE des
     * agregats DEJA CALCULES (pipeline, ca_signe, scores, repartition),
     * aucune requete ici.
     *
     * @param  array<int, array{pistes: int, brut: int, pondere: int}>  $pipelineParPorteur
     * @param  array<int, int>  $caSigneParPorteur
     * @param  array{par_porteur: array<int, int>, seuil_jours: int}  $scores
     * @param  Collection<int, RepartitionCommercial>  $repartition
     * @return array<string, mixed>
     */
    private function ligneParCommercial(Utilisateur $membre, array $pipelineParPorteur, array $caSigneParPorteur, array $scores, Collection $repartition, JeuHypotheses $jeu): array
    {
        $pipeline = $pipelineParPorteur[$membre->getKey()] ?? ['pistes' => 0, 'brut' => 0, 'pondere' => 0];
        $ligneRepartition = $repartition->get($membre->getKey());
        $partObjectif = $ligneRepartition?->part;
        $objectifCa = $partObjectif === null ? null : CalculCascade::demiSup($jeu->objectif_ca * CalculCascade::enDixMilliemes($partObjectif), 10000);
        $caSigne = $caSigneParPorteur[$membre->getKey()] ?? 0;

        return [
            'commercial' => ['id' => $membre->getKey(), 'nom' => $membre->nom, 'prenom' => $membre->prenom],
            'part_objectif' => $partObjectif,
            'objectif_ca' => $objectifCa,
            'ca_signe' => $caSigne,
            'ecart_absolu' => $objectifCa === null ? null : $caSigne - $objectifCa,
            'pipeline' => [
                'pistes' => $pipeline['pistes'],
                'brut' => $pipeline['brut'],
                'pondere' => $pipeline['pondere'],
            ],
            'scores_perimes' => ['nombre' => $scores['par_porteur'][$membre->getKey()] ?? 0, 'seuil_jours' => $scores['seuil_jours']],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $parCommercial
     * @return array{pistes: int, brut: int, pondere: int}
     */
    private function totauxPipelineParCommercial(array $parCommercial): array
    {
        return [
            'pistes' => array_sum(array_map(fn (array $l): int => $l['pipeline']['pistes'], $parCommercial)),
            'brut' => array_sum(array_map(fn (array $l): int => $l['pipeline']['brut'], $parCommercial)),
            'pondere' => array_sum(array_map(fn (array $l): int => $l['pipeline']['pondere'], $parCommercial)),
        ];
    }

    /**
     * API-L7 operationId=tableauDeBordDirectionPilotage (EF-P8.3). LES
     * GRANDEURS FIGEES SONT LUES dans pilotage_suivi_periode et pilotage.
     * cascade_calculee, JAMAIS RECALCULEES (ca_signe cumule, statut). SEUL
     * par_ligne_offre MELE du LU (objectif_ligne, pipeline_requis) et du
     * DERIVE A LA LECTURE (pipeline_brut/pondere, ca_signe) — ADR-L7-03
     * classe ces grandeurs parmi les vingt-trois derivees, jamais stockees
     * pour elles-memes.
     *
     * @param  array{jeu_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    public function direction(Filiale $filiale, JeuHypotheses $jeu, array $filtres): array
    {
        $jourDeReference = Carbon::now();
        $moisCourant = $jourDeReference->copy()->startOfMonth()->toDateString();

        $caSigneCumule = (int) (SuiviPeriode::query()
            ->where('jeu_id', $jeu->getKey())
            ->where('mois', '<=', $moisCourant)
            ->sum('ca_signe'));

        $suiviMoisCourant = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->where('mois', $moisCourant)->first();

        $ecartAbsolu = $caSigneCumule - $jeu->objectif_ca;
        $caRestant = $jeu->objectif_ca - $caSigneCumule;

        // par_ligne_offre est DEJA calcule EN DIRECT (VuePipeline::composer(),
        // jamais depuis pilotage_suivi_periode — docblock lignesPerformanceOffre).
        // pipelinePondereCourant REUTILISE cette somme plutot que de lire le
        // snapshot du mois courant : BUG REEL corrige le 2026-10-01 — tant que
        // la commande planifiee pilotage:calculer-suivi-periode n'a pas encore
        // tourne ce mois-ci (ex. le 1er du mois), suiviMoisCourant est NULL et
        // la couverture affichait 0 %, EN CONTRADICTION avec le detail par
        // ligne d'offre affiche sur le MEME ecran (qui, lui, est toujours a
        // jour). Cette filiale UNIQUE (contrairement a Modules\Pilotage\
        // Services\TableauDeBord::groupe(), note "LIMITATION DOCUMENTEE" en
        // tete de fichier) n'a aucune contrainte d'egalite du nombre de
        // requetes entre plusieurs filiales : rien n'empechait de reutiliser
        // ce calcul deja fait pour par_ligne_offre.
        $parLigneOffre = $this->lignesPerformanceOffre($filiale, $jeu, null, $filtres['categorie_solution_id']);
        $pipelinePondereCourant = array_sum(array_column($parLigneOffre, 'pipeline_pondere'));

        return [
            'filiale' => $this->filialeResume($filiale),
            'jeu' => $this->jeuResume($jeu),
            'jour_de_reference' => $jourDeReference->toDateString(),
            'objectif_ca' => $jeu->objectif_ca,
            'ca_signe' => $caSigneCumule,
            'ecart_absolu' => $ecartAbsolu,
            'ecart_relatif' => $this->ecartRelatif($ecartAbsolu, $jeu->objectif_ca),
            'couverture_pipeline' => [
                'pipeline_pondere' => $pipelinePondereCourant,
                'ca_restant' => $caRestant,
                'ratio' => $this->ratioNonBorne($pipelinePondereCourant, $caRestant),
            ],
            'statut_courant' => $suiviMoisCourant->statut ?? null,
            'par_ligne_offre' => $parLigneOffre,
        ];
    }

    /**
     * API-L7 operationId=consulterEvolutionMensuelle (EF-P8.5). LIT
     * pilotage_suivi_periode et pilotage_repartition_mensuelle, N'ECRIT PAS,
     * NE RECALCULE PAS. OBJECTIF MENSUEL = jeu.objectif_ca REPARTI PAR LE
     * POIDS DU MOIS, ARRONDI DEMI-SUPERIEUR (RG-P18 ne s'applique qu'aux
     * VOLUMES, pas a un objectif reparti). LE null SE PROPAGE A TOUS LES
     * MOIS SUIVANTS DE LA SERIE CUMULEE (ARB-L7-08) des qu'un mois n'a pas
     * d'instantane.
     *
     * @return array<string, mixed>
     */
    public function evolutionMensuelle(Filiale $filiale, JeuHypotheses $jeu): array
    {
        $repartition = $jeu->repartitionMensuelle()->orderBy('mois')->get();
        $suiviParMois = SuiviPeriode::query()->where('jeu_id', $jeu->getKey())->get()->keyBy(
            fn (SuiviPeriode $ligne): string => $ligne->mois->toDateString()
        );

        $objectifCumule = 0;
        $caSigneCumule = 0;
        $cumulRompu = false;
        $mois = [];

        foreach ($repartition as $ligneRepartition) {
            $poidsE4 = CalculCascade::enDixMilliemes($ligneRepartition->poids);
            $objectifMensuel = CalculCascade::demiSup($jeu->objectif_ca * $poidsE4, 10000);
            $objectifCumule += $objectifMensuel;

            $suivi = $suiviParMois->get($ligneRepartition->mois->toDateString());

            if ($suivi === null) {
                $cumulRompu = true;
            }

            if (! $cumulRompu) {
                $caSigneCumule += $suivi->ca_signe;
            }

            $caSigneCumuleRendu = $cumulRompu ? null : $caSigneCumule;
            $ecartCumule = $caSigneCumuleRendu === null ? null : $caSigneCumuleRendu - $objectifCumule;

            $mois[] = [
                'mois' => $ligneRepartition->mois->toDateString(),
                'objectif_mensuel' => $objectifMensuel,
                'objectif_cumule' => $objectifCumule,
                'ca_signe_mensuel' => $suivi->ca_signe ?? null,
                'ca_signe_cumule' => $caSigneCumuleRendu,
                'ecart_cumule' => $ecartCumule,
                'ecart_relatif_cumule' => $this->ecartRelatif($ecartCumule, $objectifCumule),
                'pipeline_pondere' => $suivi->pipeline_pondere ?? null,
            ];
        }

        return [
            'filiale' => $this->filialeResume($filiale),
            'jeu' => $this->jeuResume($jeu),
            'jour_de_reference' => Carbon::now()->toDateString(),
            'mois' => $mois,
        ];
    }

    /**
     * @param  array{filiale_id: list<int>|null, categorie_solution_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    public function groupe(Utilisateur $utilisateur, array $filtres): array
    {
        $perimetre = $this->perimetreDeConsolidation->resoudre($utilisateur, 'pilotage');

        $perimetreEffectif = $filtres['filiale_id'] === null
            ? $perimetre
            : array_values(array_intersect($perimetre, $filtres['filiale_id']));

        $deviseConsolidation = Groupe::query()->value('devise_consolidation') ?? 'XOF';

        $filiales = Filiale::query()->whereIn('id', $perimetreEffectif)->orderBy('id')->get();

        $this->deviseDeConsolidation->exigerPerimetreHomogene($filiales, $deviseConsolidation);

        $brut = $this->donneesBrutesParFiliale($perimetreEffectif);

        $lignes = $filiales->map(fn (Filiale $filiale): array => $this->ligne($filiale, $brut[$filiale->getKey()] ?? $this->ligneVide()))->all();

        return [
            'devise_consolidation' => $deviseConsolidation,
            'jour_de_reference' => Carbon::now()->toDateString(),
            'filiales_retenues' => count($perimetreEffectif),
            'totaux' => $this->totaux($brut, $perimetreEffectif),
            'par_filiale' => $lignes,
        ];
    }

    /**
     * @param  array{jeu: JeuHypotheses|null, ca_signe: int, pipeline_pistes: int, pipeline_brut: int, pipeline_pondere: int, statut_courant: string|null}  $ligneBrute
     * @return array<string, mixed>
     */
    private function ligne(Filiale $filiale, array $ligneBrute): array
    {
        $jeu = $ligneBrute['jeu'];
        $objectifCa = $jeu?->objectif_ca;
        $ecartAbsolu = $objectifCa !== null ? $ligneBrute['ca_signe'] - $objectifCa : null;

        return [
            'filiale' => [
                'id' => $filiale->getKey(),
                'code' => $filiale->code,
                'raison_sociale' => $filiale->raison_sociale,
                'devise' => $filiale->devise,
            ],
            'jeu' => $jeu === null ? null : [
                'id' => $jeu->getKey(),
                'libelle' => $jeu->libelle,
                'date_debut' => $jeu->date_debut->toDateString(),
                'date_fin' => $jeu->date_fin->toDateString(),
                'objectif_ca' => $jeu->objectif_ca,
                'scenario' => $jeu->scenario,
                'statut' => $jeu->statut,
            ],
            'objectif_ca' => $objectifCa,
            'ca_signe' => $ligneBrute['ca_signe'],
            'ecart_absolu' => $ecartAbsolu,
            'ecart_relatif' => $this->ecartRelatif($ecartAbsolu, $objectifCa),
            'pipeline' => [
                'pistes' => $ligneBrute['pipeline_pistes'],
                'brut' => $ligneBrute['pipeline_brut'],
                'pondere' => $ligneBrute['pipeline_pondere'],
            ],
            'statut_courant' => $ligneBrute['statut_courant'],
        ];
    }

    /**
     * @param  array<int, array{jeu: JeuHypotheses|null, ca_signe: int, pipeline_pistes: int, pipeline_brut: int, pipeline_pondere: int, statut_courant: string|null}>  $brut
     * @param  list<int>  $perimetreEffectif
     * @return array<string, mixed>
     */
    private function totaux(array $brut, array $perimetreEffectif): array
    {
        // CE SONT DES SOMMES DE LIGNES (API-L7, TotauxConsolidationPilotage).
        // Les filiales SANS jeu contribuent a ca_signe et au pipeline, mais
        // PAS a l'objectif (c'est ecrit dans le contrat, pas invente ici).
        $objectifCa = 0;
        $caSigne = 0;
        $pipelinePistes = 0;
        $pipelineBrut = 0;
        $pipelinePondere = 0;
        $filialesSansJeu = 0;

        foreach ($perimetreEffectif as $filialeId) {
            $ligne = $brut[$filialeId] ?? $this->ligneVide();

            if ($ligne['jeu'] === null) {
                $filialesSansJeu++;
            } else {
                $objectifCa += $ligne['jeu']->objectif_ca;
            }

            $caSigne += $ligne['ca_signe'];
            $pipelinePistes += $ligne['pipeline_pistes'];
            $pipelineBrut += $ligne['pipeline_brut'];
            $pipelinePondere += $ligne['pipeline_pondere'];
        }

        $ecartAbsolu = $caSigne - $objectifCa;

        return [
            'objectif_ca' => $objectifCa,
            'ca_signe' => $caSigne,
            'ecart_absolu' => $ecartAbsolu,
            'ecart_relatif' => $this->ecartRelatif($ecartAbsolu, $objectifCa),
            'pipeline' => [
                'pistes' => $pipelinePistes,
                'brut' => $pipelineBrut,
                'pondere' => $pipelinePondere,
            ],
            'filiales_sans_jeu' => $filialesSansJeu,
        ];
    }

    /**
     * API-L7, schema EcartRelatif — meme motif qu'API-L6 (recopie, pas
     * reinvente) : Modules\Pilotage\Services\CalculCascade::demiSup(), deja
     * livre et teste (Modules\Pilotage\Http\Resources\SuiviPeriodeResource).
     * null quand le denominateur (objectif cumule) vaut zero OU est absent
     * (aucun jeu).
     */
    private function ecartRelatif(?int $ecartAbsolu, ?int $objectifCa): ?string
    {
        if ($ecartAbsolu === null || $objectifCa === null || $objectifCa === 0) {
            return null;
        }

        $magnitudeE4 = CalculCascade::demiSup(abs($ecartAbsolu) * 10000, $objectifCa);
        $signe = $ecartAbsolu < 0 ? '-' : '';

        return $signe.sprintf('%d.%04d', intdiv($magnitudeE4, 10000), $magnitudeE4 % 10000);
    }

    /**
     * @return array{jeu: JeuHypotheses|null, ca_signe: int, pipeline_pistes: int, pipeline_brut: int, pipeline_pondere: int, statut_courant: string|null}
     */
    private function ligneVide(): array
    {
        return [
            'jeu' => null,
            'ca_signe' => 0,
            'pipeline_pistes' => 0,
            'pipeline_brut' => 0,
            'pipeline_pondere' => 0,
            'statut_courant' => null,
        ];
    }

    /**
     * CINQ requetes GROUPEES, constantes quel que soit le nombre de
     * filiales du perimetre (jamais une requete par filiale) :
     * jeux actifs, ca_signe, duree de comptabilisation, pipeline (nombre de
     * pistes) et suivi_periode du mois courant.
     *
     * @param  list<int>  $perimetreEffectif
     * @return array<int, array{jeu: JeuHypotheses|null, ca_signe: int, pipeline_pistes: int, pipeline_brut: int, pipeline_pondere: int, statut_courant: string|null}>
     */
    private function donneesBrutesParFiliale(array $perimetreEffectif): array
    {
        if ($perimetreEffectif === []) {
            return [];
        }

        $aujourdHui = Carbon::now()->toDateString();
        $moisCourant = Carbon::now()->startOfMonth()->toDateString();

        $jeuxActifs = $this->jeuxActifsCouvrant($perimetreEffectif, $aujourdHui);
        $duree = $this->dureesComptabilisation($perimetreEffectif);
        // BUG REEL corrige le 2026-10-01 : caSigneParFiliale() ne sommait QUE
        // les devis acceptes DANS LE MOIS COURANT (whereBetween ce mois-ci),
        // alors que ca_signe doit couvrir TOUTE LA PERIODE DU JEU pour que
        // ecart_absolu (= ca_signe - objectif_ca, un objectif ANNUEL) ait un
        // sens — meme principe cumulatif que TableauDeBord::direction()
        // (caSigneCumule). Un dirigeant groupe connecte un 1er du mois voyait
        // ca_signe=0 alors que ~127M FCFA etaient deja signes depuis janvier.
        $caSigne = $this->caSigneParFiliale($perimetreEffectif, $aujourdHui, $duree);
        // pipeline_brut/pondere EN DIRECT (VuePipeline::composer(), UNE SEULE
        // requete groupee pour tout le perimetre) — BUG REEL corrige le
        // 2026-10-01, MEME CAUSE que TableauDeBord::direction() : lire
        // pilotage_suivi_periode pour ce champ rend 0 tant que la commande
        // planifiee pilotage:calculer-suivi-periode n'a pas tourne ce mois-ci.
        // Cout IDENTIQUE a l'ancienne lecture du snapshot (une requete
        // groupee, pas une par filiale) : l'egalite du nombre de requetes
        // entre 1 et 10 filiales (seuils_qualite) reste respectee.
        $pipeline = $this->pipelineParFiliale($perimetreEffectif);
        // statut_courant, LUI, reste LU UNIQUEMENT depuis le snapshot
        // (RG-P17 : "LU ET JAMAIS RECALCULE" — API-L7, meme regle que
        // TableauDeBord::direction()). null si la commande n'a pas tourne ce
        // mois-ci : "je ne sais pas", jamais une valeur devinee.
        $suiviPeriode = $this->suiviPeriodeCourant($perimetreEffectif, $moisCourant);

        $brut = [];

        foreach ($perimetreEffectif as $filialeId) {
            $lignePipeline = $pipeline[$filialeId] ?? ['pistes' => 0, 'brut' => 0, 'pondere' => 0];

            $brut[$filialeId] = [
                'jeu' => $jeuxActifs->get($filialeId),
                'ca_signe' => $caSigne[$filialeId] ?? 0,
                'pipeline_pistes' => $lignePipeline['pistes'],
                'pipeline_brut' => $lignePipeline['brut'],
                'pipeline_pondere' => $lignePipeline['pondere'],
                'statut_courant' => $suiviPeriode->get($filialeId)->statut ?? null,
            ];
        }

        return $brut;
    }

    /**
     * pipeline_pistes/brut/pondere EN DIRECT, UNE SEULE requete groupee
     * (Modules\Pilotage\Services\VuePipeline::composer(), deja livre, jamais
     * reecrit) sur TOUTES les pistes du perimetre a la fois, puis regroupees
     * EN MEMOIRE par filiale — jamais un appel VuePipeline par filiale
     * (romprait l'egalite du nombre de requetes entre 1 et 10 filiales).
     *
     * @param  list<int>  $perimetreEffectif
     * @return array<int, array{pistes: int, brut: int, pondere: int}>
     */
    private function pipelineParFiliale(array $perimetreEffectif): array
    {
        $pistes = Piste::query()
            ->whereIn('core_piste.filiale_id', $perimetreEffectif)
            ->whereNotIn('statut', ['gagnee', 'perdue', 'abandonnee', 'veille'])
            ->whereExists(static function ($sous): void {
                $sous->selectRaw('1')
                    ->from('pilotage_entree_pipeline')
                    ->whereColumn('pilotage_entree_pipeline.piste_id', 'core_piste.id');
            })
            ->get(['id', 'filiale_id']);

        if ($pistes->isEmpty()) {
            return [];
        }

        $filialeParPiste = $pistes->pluck('filiale_id', 'id');
        $vue = $this->vuePipeline->composer($pistes);

        $parFiliale = [];
        foreach ($vue['lignes'] as $ligne) {
            $filialeId = $filialeParPiste->get($ligne['piste_id']);
            $parFiliale[$filialeId]['pistes'] = ($parFiliale[$filialeId]['pistes'] ?? 0) + 1;
            $parFiliale[$filialeId]['brut'] = ($parFiliale[$filialeId]['brut'] ?? 0) + $ligne['valeur_piste'];
            $parFiliale[$filialeId]['pondere'] = ($parFiliale[$filialeId]['pondere'] ?? 0) + $ligne['ca_pondere'];
        }

        return $parFiliale;
    }

    /**
     * MEME REGLE DETERMINISTE que Modules\Pilotage\Services\
     * CycleVieJeuHypotheses::jeuActifCouvrant() (ARB-L6-10 : jeu 'actif'
     * couvrant la date du jour, bornes incluses), appliquee EN UNE SEULE
     * requete a TOUT le perimetre au lieu d'un appel par filiale — la
     * contrainte d'exclusion ex_jeu_hypotheses_periode_active (ADR-L6-02)
     * garantit au plus une ligne par filiale pour une date donnee.
     *
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, JeuHypotheses>
     */
    private function jeuxActifsCouvrant(array $perimetreEffectif, string $aujourdHui): Collection
    {
        return JeuHypotheses::query()
            ->whereIn('pilotage_jeu_hypotheses.filiale_id', $perimetreEffectif)
            ->where('statut', 'actif')
            ->where('date_debut', '<=', $aujourdHui)
            ->where('date_fin', '>=', $aujourdHui)
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @return array<int, int> duree de comptabilisation en mois, par filiale_id
     */
    private function dureesComptabilisation(array $perimetreEffectif): array
    {
        // GROUPEE (whereIn) au lieu de Modules\Core\Contracts\
        // ResolveurParametreFiliale::dureeComptabilisationMois() appelee par
        // filiale : cette derniere emet UNE requete par filiale, ce qui
        // romprait l'egalite du nombre de requetes entre 1 et 10 filiales.
        // MEME REGLE (ligne absente -> defaut), MEME CLE, MEME TABLE.
        $valeurs = ParametreFiliale::query()
            ->whereIn('core_parametre_filiale.filiale_id', $perimetreEffectif)
            ->where('cle', 'duree_comptabilisation_mois')
            ->pluck('valeur', 'filiale_id');

        $durees = [];

        foreach ($perimetreEffectif as $filialeId) {
            $valeur = $valeurs->get($filialeId);
            $durees[$filialeId] = $valeur !== null && preg_match('/^[0-9]+$/', (string) $valeur) === 1
                ? (int) $valeur
                : self::DUREE_COMPTABILISATION_MOIS_PAR_DEFAUT;
        }

        return $durees;
    }

    /**
     * RG-P15, CUMULE DEPUIS TOUJOURS jusqu'a $aujourdHui inclus — PAS le mois
     * courant seul. BUG REEL corrige le 2026-10-01 : cette methode sommait
     * auparavant UNIQUEMENT les devis acceptes DANS LE MOIS EN COURS (meme
     * fenetre que Modules\Pilotage\Services\CaSigne::parMois(), a tort
     * reprise telle quelle ici), alors que ce ca_signe se compare a
     * objectif_ca — un objectif ANNUEL du jeu (ligne() : ecart_absolu =
     * ca_signe - objectif_ca). Un 1er du mois, avant qu'aucun devis n'ait
     * encore ete accepte CE mois-ci, l'ecran affichait ca_signe=0 et un
     * ecart egal a moins l'objectif entier, alors que des dizaines de
     * millions avaient deja ete signes depuis janvier. MEME PRINCIPE
     * CUMULATIF que TableauDeBord::direction() (caSigneCumule) et
     * TableauDeBord::commercial() (caSigneParPorteur, sans aucune borne de
     * date). UNE REQUETE GROUPEE (GROUP BY filiale_id), jamais un appel par
     * filiale.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array<int, int>  $dureeParFiliale
     * @return array<int, int>
     */
    private function caSigneParFiliale(array $perimetreEffectif, string $aujourdHui, array $dureeParFiliale): array
    {
        $lignes = Devis::query()
            ->whereIn('core_devis.filiale_id', $perimetreEffectif)
            ->where('statut', 'accepte')
            ->whereDate('date_acceptation', '<=', $aujourdHui)
            ->selectRaw('filiale_id, coalesce(sum(total_ht), 0) as total_ht, coalesce(sum(total_recurrent_mensuel_ht), 0) as total_recurrent')
            ->groupBy('filiale_id')
            ->toBase()
            ->get()
            ->keyBy('filiale_id');

        $caSigne = [];

        foreach ($perimetreEffectif as $filialeId) {
            $ligne = $lignes->get($filialeId);
            $caSigne[$filialeId] = $ligne === null
                ? 0
                : (int) $ligne->total_ht + ((int) $ligne->total_recurrent * $dureeParFiliale[$filialeId]);
        }

        return $caSigne;
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, SuiviPeriode>
     */
    private function suiviPeriodeCourant(array $perimetreEffectif, string $moisCourant): Collection
    {
        return SuiviPeriode::query()
            ->whereIn('pilotage_suivi_periode.filiale_id', $perimetreEffectif)
            ->where('mois', $moisCourant)
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * @return array{id: int, code: string, raison_sociale: string, devise: string}
     */
    private function filialeResume(Filiale $filiale): array
    {
        return ['id' => $filiale->getKey(), 'code' => $filiale->code, 'raison_sociale' => $filiale->raison_sociale, 'devise' => $filiale->devise];
    }

    /**
     * API-L7 schema JeuResume — SOUS-ENSEMBLE STRICT de JeuHypothesesResource
     * (API-L6), memes noms, memes types.
     *
     * @return array{id: int, libelle: string, date_debut: string, date_fin: string, objectif_ca: int, scenario: string, statut: string}
     */
    private function jeuResume(JeuHypotheses $jeu): array
    {
        return [
            'id' => $jeu->getKey(),
            'libelle' => $jeu->libelle,
            'date_debut' => $jeu->date_debut->toDateString(),
            'date_fin' => $jeu->date_fin->toDateString(),
            'objectif_ca' => $jeu->objectif_ca,
            'scenario' => $jeu->scenario,
            'statut' => $jeu->statut,
        ];
    }

    /**
     * API-L7 schema Ratio — NON BORNE A 1, contrairement a IndicateurTaux.
     * null quand le denominateur est nul OU NEGATIF (objectif deja atteint
     * ou depasse : une couverture d'un reste a faire nul n'a pas de sens,
     * API-L7 CouverturePipeline.ca_restant).
     */
    private function ratioNonBorne(int $numerateur, int $denominateur): ?string
    {
        if ($denominateur <= 0) {
            return null;
        }

        $dixMillemes = CalculCascade::demiSup($numerateur * 10000, $denominateur);

        return sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000);
    }

    /**
     * MEME REGLE QUE Modules\Suivi\Services\TableauDeBord::
     * resoudreEquipeCible() (recopiee, isolation des modules oblige : ce
     * service NE PEUT PAS reference Modules\Suivi).
     */
    private function resoudreEquipeCible(Utilisateur $utilisateur, Filiale $filiale, ?int $equipeIdFiltre): ?Equipe
    {
        if ($equipeIdFiltre !== null) {
            return Equipe::query()->where('core_equipe.filiale_id', $filiale->getKey())->find($equipeIdFiltre);
        }

        if ($utilisateur->hasRole('responsable_commercial') && $utilisateur->equipe_id !== null) {
            return Equipe::query()->find($utilisateur->equipe_id);
        }

        return null;
    }

    /**
     * RG-P10, EF-P5.8 — pistes AU PIPELINE (entree_pipeline PLUS statut hors
     * {gagnee, perdue, abandonnee, veille}), optionnellement restreintes a
     * UN porteur et/ou UNE categorie de solution.
     *
     * @return list<int>
     */
    private function pistesAuPipelineIds(Filiale $filiale, ?int $porteurId, ?int $categorieSolutionId): array
    {
        return Piste::query()
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->whereNotIn('statut', ['gagnee', 'perdue', 'abandonnee', 'veille'])
            ->when($porteurId !== null, fn ($requete) => $requete->where('porteur_id', $porteurId))
            ->when($categorieSolutionId !== null, fn ($requete) => $requete->whereHas(
                'categoriesSolution',
                fn ($sous) => $sous->where('categorie_solution_id', $categorieSolutionId)
            ))
            ->whereExists(static function ($sous): void {
                $sous->selectRaw('1')->from('pilotage_entree_pipeline')->whereColumn('pilotage_entree_pipeline.piste_id', 'core_piste.id');
            })
            ->pluck('id')
            ->all();
    }

    /**
     * API-L7 schema LignePerformanceOffre — BORNE PAR CONSTRUCTION : autant
     * de lignes que la filiale a de lignes d'offre. objectif_ligne et
     * pipeline_requis SONT LUS de pilotage_cascade_calculee (FIGES, jamais
     * recalcules) ; pipeline_brut, pipeline_pondere et ca_signe SONT
     * DERIVES A LA LECTURE (ADR-L7-03), optionnellement restreints a UN
     * porteur (tableau de bord commercial) — filiale entiere si $porteurId
     * est null (tableau de bord de direction). 'couverture' = pipeline_
     * pondere / (objectif_ligne - ca_signe), MEME DEFINITION que
     * CouverturePipeline au niveau filiale, appliquee ICI a l'echelle de la
     * ligne — DECISION ECRITE ICI POUR NE PAS ETRE DEVINEE (le contrat ne
     * nomme pas le denominateur ; a confirmer, voir rapport de livraison).
     *
     * @return list<array<string, mixed>>
     */
    private function lignesPerformanceOffre(Filiale $filiale, JeuHypotheses $jeu, ?int $porteurId, ?int $categorieSolutionId): array
    {
        $lignesOffre = LigneOffre::query()->where('pilotage_ligne_offre.filiale_id', $filiale->getKey())->orderBy('ordre')->get();

        if ($lignesOffre->isEmpty()) {
            return [];
        }

        $cascade = CascadeCalculee::query()
            ->where('jeu_id', $jeu->getKey())
            ->whereNotNull('ligne_offre_id')
            ->get()
            ->keyBy('ligne_offre_id');

        $entrees = $this->entreesPipelinePourPerformanceOffre($filiale, $porteurId, $categorieSolutionId);

        $ligneOffreParPiste = $entrees->pluck('ligne_offre_id', 'piste_id');
        $pipelineParLigne = $this->pipelineParLigneOffre($entrees->pluck('piste_id')->all(), $ligneOffreParPiste);

        $caSigneParLigne = $this->caSigneParLigneOffre($filiale, $porteurId, $categorieSolutionId);

        return $lignesOffre->map(fn (LigneOffre $ligneOffre): array => $this->ligneDePerformanceOffre(
            $ligneOffre,
            $cascade->get($ligneOffre->getKey()),
            $pipelineParLigne[$ligneOffre->getKey()] ?? ['brut' => 0, 'pondere' => 0],
            $caSigneParLigne->get($ligneOffre->getKey()),
        ))->values()->all();
    }

    /**
     * Filtre commun (porteur, categorie de solution) applique aux DEUX
     * requetes de lignesPerformanceOffre() (pipeline et ca_signe) : extrait
     * pour ne pas dupliquer les deux memes branches conditionnelles.
     *
     * @param  Builder<Piste>  $requete
     */
    private function filtrerParPorteurEtCategorie(Builder $requete, ?int $porteurId, ?int $categorieSolutionId): void
    {
        if ($porteurId !== null) {
            $requete->where('porteur_id', $porteurId);
        }

        if ($categorieSolutionId !== null) {
            $requete->whereHas('categoriesSolution', fn ($sous) => $sous->where('categorie_solution_id', $categorieSolutionId));
        }
    }

    /**
     * @return Collection<int, EntreePipeline>
     */
    private function entreesPipelinePourPerformanceOffre(Filiale $filiale, ?int $porteurId, ?int $categorieSolutionId): Collection
    {
        return EntreePipeline::query()
            ->whereHas('piste', function ($requete) use ($filiale, $porteurId, $categorieSolutionId): void {
                $requete->where('core_piste.filiale_id', $filiale->getKey())
                    ->whereNotIn('statut', ['gagnee', 'perdue', 'abandonnee', 'veille']);

                $this->filtrerParPorteurEtCategorie($requete, $porteurId, $categorieSolutionId);
            })
            ->get(['piste_id', 'ligne_offre_id']);
    }

    /**
     * @param  list<int>  $pisteIdsAuPipeline
     * @param  Collection<int, int>  $ligneOffreParPiste
     * @return array<int, array{brut: int, pondere: int}>
     */
    private function pipelineParLigneOffre(array $pisteIdsAuPipeline, Collection $ligneOffreParPiste): array
    {
        $pipelineParLigne = [];

        if ($pisteIdsAuPipeline === []) {
            return $pipelineParLigne;
        }

        $vue = $this->vuePipeline->composer(Piste::query()->whereIn('id', $pisteIdsAuPipeline)->get(['id']));

        foreach ($vue['lignes'] as $ligne) {
            $ligneOffreId = $ligneOffreParPiste->get($ligne['piste_id']);

            if ($ligneOffreId === null) {
                continue;
            }

            $pipelineParLigne[$ligneOffreId]['brut'] = ($pipelineParLigne[$ligneOffreId]['brut'] ?? 0) + $ligne['valeur_piste'];
            $pipelineParLigne[$ligneOffreId]['pondere'] = ($pipelineParLigne[$ligneOffreId]['pondere'] ?? 0) + $ligne['ca_pondere'];
        }

        return $pipelineParLigne;
    }

    /**
     * @return Collection<int|string, \stdClass>
     */
    private function caSigneParLigneOffre(Filiale $filiale, ?int $porteurId, ?int $categorieSolutionId): Collection
    {
        return Devis::query()
            ->where('core_devis.filiale_id', $filiale->getKey())
            ->where('statut', 'accepte')
            ->whereHas('piste', function ($requete) use ($porteurId, $categorieSolutionId): void {
                $this->filtrerParPorteurEtCategorie($requete, $porteurId, $categorieSolutionId);
            })
            ->join('pilotage_entree_pipeline', 'pilotage_entree_pipeline.piste_id', '=', 'core_devis.piste_id')
            ->selectRaw('pilotage_entree_pipeline.ligne_offre_id as ligne_offre_id, coalesce(sum(core_devis.total_ht), 0) as ca_signe')
            ->groupBy('pilotage_entree_pipeline.ligne_offre_id')
            ->toBase()
            ->get()
            ->keyBy('ligne_offre_id');
    }

    /**
     * @param  array{brut: int, pondere: int}  $pipeline
     * @return array<string, mixed>
     */
    private function ligneDePerformanceOffre(LigneOffre $ligneOffre, ?CascadeCalculee $cascadeLigne, array $pipeline, ?\stdClass $ligneCaSigne): array
    {
        $caSigne = (int) ($ligneCaSigne->ca_signe ?? 0);
        $objectifLigne = $cascadeLigne?->objectif_ligne;
        $caRestant = $objectifLigne === null ? null : $objectifLigne - $caSigne;

        return [
            'ligne_offre' => ['id' => $ligneOffre->getKey(), 'libelle' => $ligneOffre->libelle, 'actif' => $ligneOffre->actif],
            'objectif_ligne' => $objectifLigne,
            'pipeline_requis' => $cascadeLigne?->pipeline_requis,
            'pipeline_brut' => $pipeline['brut'],
            'pipeline_pondere' => $pipeline['pondere'],
            'ca_signe' => $caSigne,
            'couverture' => $caRestant === null ? null : $this->ratioNonBorne($pipeline['pondere'], $caRestant),
        ];
    }

    /**
     * RG-P16, docs/calculs.md § 5 — Modules\Pilotage\Services\CalculRythme,
     * deja livre, jamais reecrit. requisTotal DE ca_signe EST la part du
     * commercial sur jeu.objectif_ca (pilotage_repartition_commercial.part,
     * NULL -> 0, EF-P6.4 n'etant qu'un Should) ; requisTotal DES QUATRE
     * VOLUMES vient de la part du commercial appliquee AUX TOTAUX de
     * cascade_calculee, MEME REGLE DE REPARTITION que le montant.
     *
     * @param  RepartitionCommercial|null  $partLigne  DEJA RESOLUE par l'appelant (commercial()) — jamais recalculee ici.
     * @param  int  $realiseCaSigneCommercial  DEJA RESOLU par l'appelant (caSigneParPorteur(), un seul appel groupe par requete HTTP) — jamais recalcule ici.
     * @return array{mois_restants: int, ca_signe: int, affaires: int, offres_emises: int, rdv_effectues: int, pistes_qualifiees: int}
     */
    private function rythmeRequisPourCommercial(Utilisateur $sujet, Filiale $filiale, JeuHypotheses $jeu, Carbon $jourDeReference, ?RepartitionCommercial $partLigne, int $realiseCaSigneCommercial): array
    {
        $partE4 = $partLigne === null ? 0 : CalculCascade::enDixMilliemes($partLigne->part);

        $totalCascade = CascadeCalculee::query()->where('jeu_id', $jeu->getKey())->whereNull('ligne_offre_id')->first();

        $requisCaSigne = CalculCascade::demiSup($jeu->objectif_ca * $partE4, 10000);
        $requisAffaires = $totalCascade === null ? 0 : CalculCascade::ceilDiv($totalCascade->affaires * $partE4, 10000);
        $requisOffres = $totalCascade === null ? 0 : CalculCascade::ceilDiv($totalCascade->offres * $partE4, 10000);
        $requisRdv = $totalCascade === null ? 0 : CalculCascade::ceilDiv($totalCascade->rdv_requis * $partE4, 10000);
        $requisPistes = $totalCascade === null ? 0 : CalculCascade::ceilDiv($totalCascade->pistes_requises * $partE4, 10000);

        // REALISE DES QUATRE VOLUMES (affaires/offres/rdv/pistes) DU
        // COMMERCIAL LUI-MEME, DEPUIS LE DEBUT DU JEU — CORRIGE (etait a 0 en
        // dur : decision precedente ecrite "les quatre volumes n'ont pas de
        // decomposition par commercial en base, pilotage_suivi_periode etant
        // filiale-seule"). C'etait vrai du SNAPSHOT suivi_periode, mais pas
        // des tables sources : core_activite (RDV, via type_activite.
        // compte_rdv, RG-P12) et core_historique_statut_piste (entrees en
        // pipeline et gains, en ajout seul, RG-22) portent deja porteur_id ET
        // une date — aucune table de suivi, aucune nouvelle table. Decision
        // utilisateur du 2026-09-30 : combler ce gap, sans franchir la
        // frontiere suivi->pilotage (ADR-L6-03 en tete de fichier), qui s'est
        // averee non necessaire a l'examen.
        $realiseDepuisDebutJeu = $this->realisesCoreParCommercial($sujet->getKey(), $jeu->date_debut, $jourDeReference);

        $moisRestants = max(1, (int) Carbon::now()->startOfDay()->diffInMonths($jeu->date_fin->copy()->startOfDay(), false));

        return [
            'mois_restants' => $moisRestants,
            'ca_signe' => $this->calculRythme->rythme($requisCaSigne, $realiseCaSigneCommercial, $jeu->date_fin),
            'affaires' => $this->calculRythme->rythme($requisAffaires, $realiseDepuisDebutJeu['affaires'], $jeu->date_fin),
            'offres_emises' => $this->calculRythme->rythme($requisOffres, $realiseDepuisDebutJeu['offres'], $jeu->date_fin),
            'rdv_effectues' => $this->calculRythme->rythme($requisRdv, $realiseDepuisDebutJeu['rdv'], $jeu->date_fin),
            'pistes_qualifiees' => $this->calculRythme->rythme($requisPistes, $realiseDepuisDebutJeu['pistes'], $jeu->date_fin),
        ];
    }

    /**
     * realise_mois_courant (TableauBordCommercialPilotage) — les MEMES quatre
     * compteurs que ci-dessus, mais bornes au mois calendaire en cours
     * (mini-barres "Mon rythme" du tableau de bord, "5 / 7 tenus ce mois").
     * Volontairement une methode SEPAREE de rythmeRequisPourCommercial() :
     * meme source, fenetre de dates differente (mois courant vs depuis le
     * debut du jeu), deux besoins d'affichage distincts.
     *
     * @return array{rdv: int, offres: int, pistes: int, affaires: int}
     */
    private function realiseMoisCourantPourCommercial(int $porteurId, Carbon $jourDeReference): array
    {
        return $this->realisesCoreParCommercial($porteurId, $jourDeReference->copy()->startOfMonth(), $jourDeReference);
    }

    /**
     * Quatre compteurs REELS, SOURCES core UNIQUEMENT (ADR-L6-03) :
     *  - rdv     : core_activite dont le type_activite.compte_rdv est vrai
     *              (RG-P12), auteur = ce commercial.
     *  - offres  : core_devis EMIS (date_emission non nulle) dont la piste
     *              appartient a ce commercial — un devis compte une fois par
     *              date d'emission, versions comprises (chaque nouvelle
     *              version est une nouvelle emission commerciale).
     *  - pistes  : entrees dans core_historique_statut_piste vers
     *              nouveau_statut='en_cours' (qualification -> pipeline).
     *  - affaires: entrees dans core_historique_statut_piste vers
     *              nouveau_statut='gagnee'.
     * historique_statut_piste est un journal EN AJOUT SEUL (RG-22) : compter
     * ses lignes ne recalcule aucune regle metier, ce sont des faits deja
     * ecrits par Core\Services (jamais reconstruits ici).
     *
     * @return array{rdv: int, offres: int, pistes: int, affaires: int}
     */
    private function realisesCoreParCommercial(int $porteurId, Carbon $debut, Carbon $fin): array
    {
        $rdv = Activite::query()
            ->where('auteur_id', $porteurId)
            ->whereHas('typeActivite', fn ($q) => $q->where('compte_rdv', true))
            ->whereBetween('date_heure', [$debut, $fin])
            ->count();

        $offres = Devis::query()
            ->whereNotNull('date_emission')
            ->whereBetween('date_emission', [$debut, $fin])
            ->whereHas('piste', fn ($q) => $q->where('porteur_id', $porteurId))
            ->count();

        $pistes = HistoriqueStatutPiste::query()
            ->where('nouveau_statut', 'en_cours')
            ->whereBetween('date', [$debut, $fin])
            ->whereHas('piste', fn ($q) => $q->where('porteur_id', $porteurId))
            ->count();

        $affaires = HistoriqueStatutPiste::query()
            ->where('nouveau_statut', 'gagnee')
            ->whereBetween('date', [$debut, $fin])
            ->whereHas('piste', fn ($q) => $q->where('porteur_id', $porteurId))
            ->count();

        return ['rdv' => $rdv, 'offres' => $offres, 'pistes' => $pistes, 'affaires' => $affaires];
    }

    /**
     * RG-P15 — ca_signe (total_ht + recurrent x duree_comptabilisation) des
     * devis ACCEPTES, GROUPE PAR porteur_id DE LA PISTE EN UNE SEULE
     * REQUETE, jamais un appel par commercial.
     *
     * @param  list<int>  $porteurIds
     * @return array<int, int>
     */
    private function caSigneParPorteur(Filiale $filiale, array $porteurIds): array
    {
        if ($porteurIds === []) {
            return [];
        }

        $duree = $this->parametres->dureeComptabilisationMois($filiale->getKey());

        $lignes = Devis::query()
            ->where('core_devis.filiale_id', $filiale->getKey())
            ->where('core_devis.statut', 'accepte')
            ->whereHas('piste', fn ($requete) => $requete->whereIn('porteur_id', $porteurIds))
            ->join('core_piste', 'core_piste.id', '=', 'core_devis.piste_id')
            ->selectRaw('core_piste.porteur_id as porteur_id, coalesce(sum(core_devis.total_ht), 0) as total_ht, coalesce(sum(core_devis.total_recurrent_mensuel_ht), 0) as total_recurrent')
            ->groupBy('core_piste.porteur_id')
            ->toBase()
            ->get();

        $resultat = [];

        foreach ($lignes as $ligne) {
            $resultat[(int) $ligne->porteur_id] = (int) $ligne->total_ht + ((int) $ligne->total_recurrent * $duree);
        }

        return $resultat;
    }
}
