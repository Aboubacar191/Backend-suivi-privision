<?php

namespace Modules\Pilotage\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ParametreFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DeviseDeConsolidation;
use Modules\Core\Services\PerimetreDeConsolidation;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Models\SuiviPeriode;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (pilotage), EF-P8.4.
 *
 * SEULE METHODE LIVREE PAR CETTE MISSION : groupe(), pour
 * GET /pilotage/previsions/groupe (ARCHI-L7-ADDENDUM, ADR-L7-11).
 * commercial(), responsable() et direction() sont HORS PERIMETRE.
 *
 * LIMITATION DOCUMENTEE (rapport de livraison) : pipeline_brut et
 * pipeline_pondere sont LUS DEPUIS LE SNAPSHOT pilotage.suivi_periode du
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
    ) {}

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
        $caSigne = $this->caSigneParFiliale($perimetreEffectif, $moisCourant, $duree);
        $pipelinePistes = $this->pipelinePistesParFiliale($perimetreEffectif);
        $suiviPeriode = $this->suiviPeriodeCourant($perimetreEffectif, $moisCourant);

        $brut = [];

        foreach ($perimetreEffectif as $filialeId) {
            $ligneSuivi = $suiviPeriode->get($filialeId);

            $brut[$filialeId] = [
                'jeu' => $jeuxActifs->get($filialeId),
                'ca_signe' => $caSigne[$filialeId] ?? 0,
                'pipeline_pistes' => (int) ($pipelinePistes->get($filialeId)->total ?? 0),
                'pipeline_brut' => (int) ($ligneSuivi->pipeline_brut ?? 0),
                'pipeline_pondere' => (int) ($ligneSuivi->pipeline_pondere ?? 0),
                'statut_courant' => $ligneSuivi->statut ?? null,
            ];
        }

        return $brut;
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
            ->whereIn('filiale_id', $perimetreEffectif)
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
            ->whereIn('filiale_id', $perimetreEffectif)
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
     * RG-P15 — meme regle que Modules\Pilotage\Services\CaSigne::parMois(),
     * en UNE requete GROUPEE (GROUP BY filiale_id) au lieu d'un appel par
     * filiale.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array<int, int>  $dureeParFiliale
     * @return array<int, int>
     */
    private function caSigneParFiliale(array $perimetreEffectif, string $moisCourant, array $dureeParFiliale): array
    {
        $moisDebut = Carbon::parse($moisCourant)->startOfMonth();
        $moisFin = Carbon::parse($moisCourant)->endOfMonth();

        $lignes = Devis::query()
            ->whereIn('filiale_id', $perimetreEffectif)
            ->where('statut', 'accepte')
            ->whereBetween('date_acceptation', [$moisDebut, $moisFin])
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
     * RG-P10, EF-P5.8 — meme definition d'appartenance au pipeline que
     * Modules\Pilotage\Services\SuiviDePeriode::pipelineCourant() : entree_
     * pipeline PLUS statut hors {gagnee, perdue, abandonnee, veille}.
     *
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function pipelinePistesParFiliale(array $perimetreEffectif): Collection
    {
        return Piste::query()
            ->whereIn('filiale_id', $perimetreEffectif)
            ->whereNotIn('statut', ['gagnee', 'perdue', 'abandonnee', 'veille'])
            ->whereExists(static function ($sous): void {
                $sous->selectRaw('1')
                    ->from('pilotage.entree_pipeline')
                    ->whereColumn('pilotage.entree_pipeline.piste_id', 'core.piste.id');
            })
            ->selectRaw('filiale_id, count(*) as total')
            ->groupBy('filiale_id')
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, SuiviPeriode>
     */
    private function suiviPeriodeCourant(array $perimetreEffectif, string $moisCourant): Collection
    {
        return SuiviPeriode::query()
            ->whereIn('filiale_id', $perimetreEffectif)
            ->where('mois', $moisCourant)
            ->get()
            ->keyBy('filiale_id');
    }
}
