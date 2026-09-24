<?php

namespace Modules\Suivi\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DeviseDeConsolidation;
use Modules\Core\Services\IndicateursCommerciaux;
use Modules\Core\Services\PerimetreDeConsolidation;
use Modules\Suivi\Models\ActionSuivi;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (suivi), EF-12.3.
 *
 * SEULE METHODE LIVREE PAR CETTE MISSION : groupe(), pour
 * GET /suivi/tableaux-de-bord/groupe (ARCHI-L7-ADDENDUM, ADR-L7-11).
 * commercial() et equipe() (EF-12.1, EF-12.2) sont HORS PERIMETRE.
 *
 * CHAQUE AGREGAT PORTE UN whereIn('filiale_id', $perimetreEffectif)
 * EXPLICITE EN PLUS du Global Scope (ADR-L7-11 decision (5)) : core.filiale
 * est de nature ::Structure (Global Scope -> filialesAutorisees()), qui vaut
 * TOUTES les filiales du groupe pour un compte cumulant admin_groupe et
 * dirigeant_groupe — sans le whereIn explicite, une ligne « par filiale »
 * deborderait du perimetre de supervision (ADR-L1-11).
 *
 * NOMBRE DE REQUETES CONSTANT, QUEL QUE SOIT LE NOMBRE DE FILIALES DU
 * PERIMETRE (ET-P03 plafonne a 10) : chaque grandeur est UNE requete groupee
 * (GROUP BY filiale_id), jamais une requete par filiale.
 */
final class TableauDeBord
{
    public function __construct(
        private readonly PerimetreDeConsolidation $perimetreDeConsolidation,
        private readonly DeviseDeConsolidation $deviseDeConsolidation,
        private readonly IndicateursCommerciaux $indicateursCommerciaux,
        private readonly CouvertureDecisionnelle $couvertureDecisionnelle,
        private readonly ResolveurParametreFiliale $parametres,
    ) {}

    /**
     * API-L7 operationId=tableauDeBordCommercialSuivi (EF-12.1). SOURCES
     * FERMEES : core.piste ET core.affectation_piste (pistes par statut),
     * suivi.action_suivi (les trois compteurs d'actions), core.activite
     * (activites de la semaine), core.devis (devis en cours). AUCUNE SOURCE
     * DE pilotage (ADR-L7-05).
     *
     * @param  array{du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    public function commercial(Utilisateur $sujet, Filiale $filiale, array $filtres): array
    {
        $jourDeReference = Carbon::now();
        $lundi = $jourDeReference->copy()->startOfWeek(Carbon::MONDAY);
        $dimanche = $jourDeReference->copy()->startOfWeek(Carbon::MONDAY)->addDays(6)->endOfDay();

        $pistesParStatut = $this->pistesParStatutPourCommercial($sujet, $filiale, $filtres);
        $pistesTotal = array_sum(array_column($pistesParStatut, 'nombre'));

        $actions = $this->compteursActions($sujet, $filiale, $jourDeReference, $lundi, $dimanche);
        $activitesDeLaSemaine = $this->activitesDeLaSemaine($sujet, $filiale, $lundi, $dimanche, $filtres['type_activite_id']);
        $montantDevisEnCours = $this->montantDevisEnCoursPourCommercial($sujet, $filiale, $filtres);

        return [
            'commercial' => ['id' => $sujet->getKey(), 'nom' => $sujet->nom, 'prenom' => $sujet->prenom],
            'filiale' => $this->filialeResume($filiale),
            'periode' => [
                'du' => $filtres['du'],
                'au' => $filtres['au'],
                'jour_de_reference' => $jourDeReference->toDateString(),
            ],
            'pistes_par_statut' => $pistesParStatut,
            'pistes_total' => $pistesTotal,
            'actions' => $actions,
            'activites_de_la_semaine' => $activitesDeLaSemaine,
            'montant_devis_en_cours' => $montantDevisEnCours,
        ];
    }

    /**
     * API-L7 operationId=tableauDeBordEquipeSuivi (EF-12.2). PORTEE : soit
     * UNE equipe (?equipe_id ou l'equipe du responsable_commercial), soit
     * TOUTE LA FILIALE (dg_filiale/dirigeant_groupe sans ?equipe_id — auquel
     * cas 'equipe' est null dans la reponse). ?equipe_id HORS PERIMETRE
     * (une autre filiale) rend un ENSEMBLE VIDE, jamais une erreur : filtre
     * sur equipe_id AND filiale_id ensemble suffit a l'exclure sans y
     * penser plus.
     *
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    public function equipe(Utilisateur $utilisateur, Filiale $filiale, array $filtres): array
    {
        $equipe = $this->resoudreEquipeCible($utilisateur, $filiale, $filtres['equipe_id']);

        $membres = Utilisateur::query()
            ->where('core.utilisateur.filiale_id', $filiale->getKey())
            ->when($equipe !== null, fn ($requete) => $requete->where('equipe_id', $equipe->getKey()))
            ->when($equipe === null && $filtres['equipe_id'] !== null, fn ($requete) => $requete->whereRaw('1 = 0'))
            ->when($filtres['commercial_id'] !== null, fn ($requete) => $requete->where('id', $filtres['commercial_id']))
            ->orderBy('id')
            ->get(['id', 'nom', 'prenom']);

        $membreIds = $membres->pluck('id')->all();

        $activitesParCommercial = $this->activitesParCommercial($membres, $filiale, $filtres);
        $activitesTotal = array_sum(array_map(fn (array $l): int => $l['total'], $activitesParCommercial));

        $devisEmis = $this->devisEmisPourMembres($membreIds, $filiale, $filtres);
        $pistesDormantes = $this->pistesDormantesPourMembres($membreIds, $filiale);

        return [
            'equipe' => $equipe === null ? null : ['id' => $equipe->getKey(), 'libelle' => $equipe->libelle],
            'filiale' => $this->filialeResume($filiale),
            'periode' => [
                'du' => $filtres['du'],
                'au' => $filtres['au'],
                'jour_de_reference' => Carbon::now()->toDateString(),
            ],
            'activites_par_commercial' => $activitesParCommercial,
            'activites_total' => $activitesTotal,
            'devis_emis' => $devisEmis,
            'pistes_dormantes' => $pistesDormantes,
        ];
    }

    /**
     * API-L7 operationId=consulterIndicateursCommerciaux (EF-12.4, Should).
     * COMPOSE Modules\Core\Services\IndicateursCommerciaux (cinq
     * indicateurs, core seul) et Modules\Suivi\Services\
     * CouvertureDecisionnelle (le sixieme, suivi.spectre_piste) — DEUX
     * SERVICES, JAMAIS une importation de Suivi par Core.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array<string, mixed>
     */
    public function indicateurs(array $perimetreEffectif, array $filtres): array
    {
        $cinq = $this->indicateursCommerciaux->calculer($perimetreEffectif, $filtres);
        $couverture = $this->couvertureMoyenne($perimetreEffectif, $filtres);

        return [
            'periode' => [
                'du' => $filtres['du'],
                'au' => $filtres['au'],
                'jour_de_reference' => Carbon::now()->toDateString(),
            ],
            'filiales_retenues' => count($perimetreEffectif),
            ...$cinq,
            'couverture_decisionnelle_moyenne' => $couverture,
        ];
    }

    /**
     * DECISION, ECRITE ICI POUR NE PAS ETRE DEVINEE : la moyenne des ratios
     * PAR PISTE rendus par Modules\Suivi\Services\CouvertureDecisionnelle::
     * pourPistes() (deja livre, jamais reecrit), sur les pistes NON
     * ARCHIVEES du perimetre/des filtres. AUCUN PISTE SANS SPECTRE DEFINI
     * N'ENTRE NI AU NUMERATEUR NI AU DENOMINATEUR (le service source les
     * omet deja, RG-09).
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function couvertureMoyenne(array $perimetreEffectif, array $filtres): array
    {
        if ($perimetreEffectif === []) {
            return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
        }

        $pisteIds = Piste::query()
            ->whereIn('core.piste.filiale_id', $perimetreEffectif)
            ->where('archive', false)
            ->when($filtres['commercial_id'] !== null, fn ($requete) => $requete->where('porteur_id', $filtres['commercial_id']))
            ->when($filtres['equipe_id'] !== null, fn ($requete) => $requete->whereHas(
                'porteur',
                fn ($sous) => $sous->where('equipe_id', $filtres['equipe_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('created_at', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('created_at', '<=', $filtres['au']))
            ->pluck('id')
            ->all();

        if ($pisteIds === []) {
            return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
        }

        $ratios = $this->couvertureDecisionnelle->pourPistes($pisteIds);

        if ($ratios === []) {
            return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
        }

        $sommeE4 = 0;

        foreach ($ratios as $ratio) {
            if (preg_match('/^(\d)\.(\d{4})$/', $ratio, $correspondances) !== 1) {
                continue;
            }

            $sommeE4 += ((int) $correspondances[1]) * 10000 + (int) $correspondances[2];
        }

        $compte = count($ratios);
        $dixMillemes = intdiv(2 * $sommeE4 + $compte, 2 * $compte);

        return ['valeur' => sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000), 'numerateur' => $sommeE4, 'denominateur' => $compte];
    }

    /**
     * @return array{id: int, code: string, raison_sociale: string, devise: string}
     */
    private function filialeResume(Filiale $filiale): array
    {
        return ['id' => $filiale->getKey(), 'code' => $filiale->code, 'raison_sociale' => $filiale->raison_sociale, 'devise' => $filiale->devise];
    }

    /**
     * ?equipe_id ABSENT : l'equipe du responsable_commercial appelant (API-
     * L7 EquipeIdFiltre) ; dg_filiale/dirigeant_groupe sans ?equipe_id ->
     * null (« toutes »). ?equipe_id PRESENT : l'equipe DESIGNEE, SEULEMENT
     * SI elle appartient a la filiale de contexte (sinon null, ce qui
     * produit un ensemble vide dans equipe() — jamais un 403, RG-06 le
     * reserve a X-Filiale-Id).
     */
    private function resoudreEquipeCible(Utilisateur $utilisateur, Filiale $filiale, ?int $equipeIdFiltre): ?Equipe
    {
        if ($equipeIdFiltre !== null) {
            return Equipe::query()->where('core.equipe.filiale_id', $filiale->getKey())->find($equipeIdFiltre);
        }

        if ($utilisateur->hasRole('responsable_commercial') && $utilisateur->equipe_id !== null) {
            return Equipe::query()->find($utilisateur->equipe_id);
        }

        return null;
    }

    /**
     * @param  array{du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return list<array{statut: string, nombre: int}>
     */
    private function pistesParStatutPourCommercial(Utilisateur $sujet, Filiale $filiale, array $filtres): array
    {
        $lignes = Piste::query()
            ->where('core.piste.filiale_id', $filiale->getKey())
            ->where('archive', false)
            ->where(fn ($requete) => $this->contraintePorteurOuCoCommercial($requete, $sujet->getKey()))
            ->when($filtres['categorie_solution_id'] !== null, fn ($requete) => $requete->whereHas(
                'categoriesSolution',
                fn ($sous) => $sous->where('categorie_solution_id', $filtres['categorie_solution_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('created_at', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('created_at', '<=', $filtres['au']))
            ->selectRaw('statut, count(*) as nombre')
            ->groupBy('statut')
            ->toBase()
            ->get();

        return $lignes->map(fn ($ligne): array => ['statut' => $ligne->statut, 'nombre' => (int) $ligne->nombre])->values()->all();
    }

    /**
     * @return array{en_retard: int, du_jour: int, de_la_semaine: int}
     */
    private function compteursActions(Utilisateur $sujet, Filiale $filiale, Carbon $jourDeReference, Carbon $lundi, Carbon $dimanche): array
    {
        $ligne = ActionSuivi::query()
            ->where('suivi.action_suivi.filiale_id', $filiale->getKey())
            ->where('responsable_id', $sujet->getKey())
            ->whereIn('statut', ActionSuivi::STATUTS_OUVERTS)
            ->selectRaw(
                'count(*) filter (where echeance < ?) as en_retard, count(*) filter (where echeance = ?) as du_jour, count(*) filter (where echeance between ? and ?) as de_la_semaine',
                [$jourDeReference->toDateString(), $jourDeReference->toDateString(), $lundi->toDateString(), $dimanche->toDateString()]
            )
            ->toBase()
            ->first();

        return [
            'en_retard' => (int) ($ligne->en_retard ?? 0),
            'du_jour' => (int) ($ligne->du_jour ?? 0),
            'de_la_semaine' => (int) ($ligne->de_la_semaine ?? 0),
        ];
    }

    private function activitesDeLaSemaine(Utilisateur $sujet, Filiale $filiale, Carbon $lundi, Carbon $dimanche, ?int $typeActiviteId): int
    {
        return (int) Activite::query()
            ->where('core.activite.filiale_id', $filiale->getKey())
            ->where('auteur_id', $sujet->getKey())
            ->whereBetween('date_heure', [$lundi, $dimanche])
            ->when($typeActiviteId !== null, fn ($requete) => $requete->where('type_activite_id', $typeActiviteId))
            ->count();
    }

    /**
     * @param  array{du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     */
    private function montantDevisEnCoursPourCommercial(Utilisateur $sujet, Filiale $filiale, array $filtres): int
    {
        return (int) Devis::query()
            ->where('core.devis.filiale_id', $filiale->getKey())
            ->whereIn('statut', ['en_validation', 'valide', 'emis'])
            ->whereHas('piste', fn ($requete) => $requete->where(fn ($sous) => $this->contraintePorteurOuCoCommercial($sous, $sujet->getKey())))
            ->when($filtres['categorie_solution_id'] !== null, fn ($requete) => $requete->whereHas(
                'piste.categoriesSolution',
                fn ($sous) => $sous->where('categorie_solution_id', $filtres['categorie_solution_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('date_emission', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('date_emission', '<=', $filtres['au']))
            ->sum('total_ht');
    }

    /**
     * RG-02, EF-7.2 — UNION porteur_id (colonne denormalisee) et
     * co-commercial ACTIF (core.affectation_piste, role='co_commercial',
     * date_fin NULL) : MEME PREDICAT que Modules\Core\Models\Piste::
     * estCoCommercial(), applique EN SQL plutot qu'en memoire pour rester
     * en UNE requete groupee.
     */
    /**
     * @param  Builder<Piste>  $requete
     * @return Builder<Piste>
     */
    private function contraintePorteurOuCoCommercial(Builder $requete, int $sujetId): Builder
    {
        return $requete->where('porteur_id', $sujetId)
            ->orWhereExists(function ($sous) use ($sujetId): void {
                $sous->selectRaw('1')
                    ->from('core.affectation_piste')
                    ->whereColumn('core.affectation_piste.piste_id', 'core.piste.id')
                    ->where('core.affectation_piste.utilisateur_id', $sujetId)
                    ->where('core.affectation_piste.role', 'co_commercial')
                    ->whereNull('core.affectation_piste.date_fin');
            });
    }

    /**
     * @param  Collection<int, Utilisateur>  $membres
     * @param  array{du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return list<array{commercial: array{id: int, nom: string, prenom: string}, total: int, par_type: list<array{type_activite: array{id: int, libelle: string}, nombre: int}>}>
     */
    private function activitesParCommercial(Collection $membres, Filiale $filiale, array $filtres): array
    {
        $membreIds = $membres->pluck('id')->all();

        if ($membreIds === []) {
            return [];
        }

        $lignes = Activite::query()
            ->where('core.activite.filiale_id', $filiale->getKey())
            ->whereIn('auteur_id', $membreIds)
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('date_heure', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('date_heure', '<=', $filtres['au']))
            ->when($filtres['type_activite_id'] !== null, fn ($requete) => $requete->where('type_activite_id', $filtres['type_activite_id']))
            ->join('core.type_activite', 'core.type_activite.id', '=', 'core.activite.type_activite_id')
            ->selectRaw('core.activite.auteur_id, core.activite.type_activite_id, core.type_activite.libelle, count(*) as nombre')
            ->groupBy('core.activite.auteur_id', 'core.activite.type_activite_id', 'core.type_activite.libelle')
            ->get();

        $parAuteur = $lignes->groupBy('auteur_id');

        return $membres->map(function (Utilisateur $membre) use ($parAuteur): array {
            $lignesDuMembre = $parAuteur->get($membre->getKey(), collect());

            $parType = $lignesDuMembre->map(fn ($ligne): array => [
                'type_activite' => ['id' => (int) $ligne->type_activite_id, 'libelle' => $ligne->libelle],
                'nombre' => (int) $ligne->nombre,
            ])->values()->all();

            return [
                'commercial' => ['id' => $membre->getKey(), 'nom' => $membre->nom, 'prenom' => $membre->prenom],
                'total' => (int) $lignesDuMembre->sum('nombre'),
                'par_type' => $parType,
            ];
        })->values()->all();
    }

    /**
     * @param  list<int>  $membreIds
     * @param  array{du: string|null, au: string|null}  $filtres
     * @return array{nombre: int, montant_total_ht: int}
     */
    private function devisEmisPourMembres(array $membreIds, Filiale $filiale, array $filtres): array
    {
        if ($membreIds === []) {
            return ['nombre' => 0, 'montant_total_ht' => 0];
        }

        $ligne = Devis::query()
            ->where('core.devis.filiale_id', $filiale->getKey())
            ->whereNotNull('date_emission')
            ->whereHas('piste', fn ($requete) => $requete->whereIn('porteur_id', $membreIds))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('date_emission', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('date_emission', '<=', $filtres['au']))
            ->selectRaw('count(*) as nombre, coalesce(sum(total_ht), 0) as montant_total_ht')
            ->toBase()
            ->first();

        return ['nombre' => (int) ($ligne->nombre ?? 0), 'montant_total_ht' => (int) ($ligne->montant_total_ht ?? 0)];
    }

    /**
     * RG-17, EF-13.4 — SEUL LE NOMBRE EST RENDU (ARB-L7-04). Piste NON
     * ARCHIVEE de statut 'qualification', 'en_cours', 'offre_emise' ou
     * 'negociation' dont la derniere activite est anterieure de plus de
     * seuil_jours au jour de reference, OU qui n'a aucune activite et dont
     * la creation l'est.
     *
     * @param  list<int>  $membreIds
     * @return array{nombre: int, seuil_jours: int}
     */
    private function pistesDormantesPourMembres(array $membreIds, Filiale $filiale): array
    {
        $seuilJours = $this->parametres->delaiPisteDormanteJours($filiale->getKey());
        $limite = Carbon::now()->subDays($seuilJours);

        if ($membreIds === []) {
            return ['nombre' => 0, 'seuil_jours' => $seuilJours];
        }

        $nombre = Piste::query()
            ->where('core.piste.filiale_id', $filiale->getKey())
            ->where('archive', false)
            ->whereIn('porteur_id', $membreIds)
            ->whereIn('statut', ['qualification', 'en_cours', 'offre_emise', 'negociation'])
            ->where(function ($requete) use ($limite): void {
                $requete->where(function ($sous) use ($limite): void {
                    $sous->whereNotExists(function ($activites): void {
                        $activites->selectRaw('1')->from('core.activite')->whereColumn('core.activite.piste_id', 'core.piste.id');
                    })->where('created_at', '<', $limite);
                })->orWhereExists(function ($activites) use ($limite): void {
                    $activites->selectRaw('1')
                        ->from('core.activite')
                        ->whereColumn('core.activite.piste_id', 'core.piste.id')
                        ->havingRaw('max(core.activite.date_heure) < ?', [$limite])
                        ->groupBy('core.activite.piste_id');
                });
            })
            ->count();

        return ['nombre' => $nombre, 'seuil_jours' => $seuilJours];
    }

    /**
     * @param  array{filiale_id: list<int>|null, du: string|null, au: string|null, type_activite_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    public function groupe(Utilisateur $utilisateur, array $filtres): array
    {
        $perimetre = $this->perimetreDeConsolidation->resoudre($utilisateur, 'suivi');

        $perimetreEffectif = $filtres['filiale_id'] === null
            ? $perimetre
            : array_values(array_intersect($perimetre, $filtres['filiale_id']));

        $deviseConsolidation = Groupe::query()->value('devise_consolidation') ?? 'XOF';

        // whereIn EXPLICITE : core.filiale est de nature ::Structure, son
        // Global Scope a filialesAutorisees() (LARGE pour un compte cumule),
        // le whereIn le retreint au perimetre effectif REEL.
        $filiales = Filiale::query()->whereIn('id', $perimetreEffectif)->orderBy('id')->get();

        $this->deviseDeConsolidation->exigerPerimetreHomogene($filiales, $deviseConsolidation);

        $brut = $this->donneesBrutesParFiliale($perimetreEffectif, $filtres);

        $lignes = $filiales->map(fn (Filiale $filiale): array => $this->ligne($filiale, $brut[$filiale->getKey()] ?? $this->ligneVide()))->all();

        return [
            'devise_consolidation' => $deviseConsolidation,
            'periode' => [
                'du' => $filtres['du'],
                'au' => $filtres['au'],
                'jour_de_reference' => Carbon::now()->toDateString(),
            ],
            'filiales_retenues' => count($perimetreEffectif),
            'totaux' => $this->totaux($brut, $perimetreEffectif),
            'par_filiale' => $lignes,
        ];
    }

    /**
     * @param  array{pistes: int, pistes_gagnees: int, activites: int, devis_emis: int, montant_devis_emis: int, devis_acceptes: int, montant_devis_acceptes: int}  $ligneBrute
     * @return array<string, mixed>
     */
    private function ligne(Filiale $filiale, array $ligneBrute): array
    {
        return [
            'filiale' => [
                'id' => $filiale->getKey(),
                'code' => $filiale->code,
                'raison_sociale' => $filiale->raison_sociale,
                'devise' => $filiale->devise,
            ],
            'pistes' => $ligneBrute['pistes'],
            'pistes_gagnees' => $ligneBrute['pistes_gagnees'],
            'activites' => $ligneBrute['activites'],
            'devis_emis' => $ligneBrute['devis_emis'],
            'montant_devis_emis' => $ligneBrute['montant_devis_emis'],
            'montant_devis_acceptes' => $ligneBrute['montant_devis_acceptes'],
            'taux_transformation' => $this->indicateurTaux($ligneBrute['devis_acceptes'], $ligneBrute['devis_emis']),
        ];
    }

    /**
     * @param  array<int, array{pistes: int, pistes_gagnees: int, activites: int, devis_emis: int, montant_devis_emis: int, devis_acceptes: int, montant_devis_acceptes: int}>  $brut
     * @param  list<int>  $perimetreEffectif
     * @return array<string, mixed>
     */
    private function totaux(array $brut, array $perimetreEffectif): array
    {
        // CE SONT DES SOMMES DE LIGNES, jamais un agregat calcule
        // independamment (API-L7, TotauxConsolidationSuivi).
        $somme = $this->ligneVide();

        foreach ($perimetreEffectif as $filialeId) {
            $ligne = $brut[$filialeId] ?? $this->ligneVide();

            foreach ($ligne as $cle => $valeur) {
                $somme[$cle] += $valeur;
            }
        }

        return [
            'pistes' => $somme['pistes'],
            'pistes_gagnees' => $somme['pistes_gagnees'],
            'activites' => $somme['activites'],
            'devis_emis' => $somme['devis_emis'],
            'montant_devis_emis' => $somme['montant_devis_emis'],
            'montant_devis_acceptes' => $somme['montant_devis_acceptes'],
            'taux_transformation' => $this->indicateurTaux($somme['devis_acceptes'], $somme['devis_emis']),
        ];
    }

    /**
     * API-L7, schema IndicateurTaux — CHAINE decimale a QUATRE decimales,
     * JAMAIS un float. Calcul recopie a la lettre de la description du
     * schema : intdiv(2 * numerateur * 10000 + denominateur,
     * 2 * denominateur). null SI ET SEULEMENT SI denominateur vaut 0.
     *
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function indicateurTaux(int $numerateur, int $denominateur): array
    {
        if ($denominateur === 0) {
            return ['valeur' => null, 'numerateur' => $numerateur, 'denominateur' => $denominateur];
        }

        $dixMillemes = intdiv(2 * $numerateur * 10000 + $denominateur, 2 * $denominateur);

        return [
            'valeur' => sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000),
            'numerateur' => $numerateur,
            'denominateur' => $denominateur,
        ];
    }

    /**
     * @return array{pistes: int, pistes_gagnees: int, activites: int, devis_emis: int, montant_devis_emis: int, devis_acceptes: int, montant_devis_acceptes: int}
     */
    private function ligneVide(): array
    {
        return [
            'pistes' => 0,
            'pistes_gagnees' => 0,
            'activites' => 0,
            'devis_emis' => 0,
            'montant_devis_emis' => 0,
            'devis_acceptes' => 0,
            'montant_devis_acceptes' => 0,
        ];
    }

    /**
     * TROIS requetes GROUPEES (GROUP BY filiale_id), constantes quel que
     * soit le nombre de filiales du perimetre.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{filiale_id: list<int>|null, du: string|null, au: string|null, type_activite_id: int|null}  $filtres
     * @return array<int, array{pistes: int, pistes_gagnees: int, activites: int, devis_emis: int, montant_devis_emis: int, devis_acceptes: int, montant_devis_acceptes: int}>
     */
    private function donneesBrutesParFiliale(array $perimetreEffectif, array $filtres): array
    {
        if ($perimetreEffectif === []) {
            return [];
        }

        $pistes = $this->comptesPistes($perimetreEffectif, $filtres['du'], $filtres['au']);
        $activites = $this->comptesActivites($perimetreEffectif, $filtres['du'], $filtres['au'], $filtres['type_activite_id']);
        $devis = $this->comptesDevis($perimetreEffectif, $filtres['du'], $filtres['au']);

        $brut = [];

        foreach ($perimetreEffectif as $filialeId) {
            $p = $pistes->get($filialeId);
            $a = $activites->get($filialeId);
            $d = $devis->get($filialeId);

            $brut[$filialeId] = [
                'pistes' => (int) ($p->total ?? 0),
                'pistes_gagnees' => (int) ($p->gagnees ?? 0),
                'activites' => (int) ($a->total ?? 0),
                'devis_emis' => (int) ($d->emis ?? 0),
                'montant_devis_emis' => (int) ($d->montant_emis ?? 0),
                'devis_acceptes' => (int) ($d->acceptes ?? 0),
                'montant_devis_acceptes' => (int) ($d->montant_acceptes ?? 0),
            ];
        }

        return $brut;
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function comptesPistes(array $perimetreEffectif, ?string $du, ?string $au): Collection
    {
        return Piste::query()
            ->whereIn('core.piste.filiale_id', $perimetreEffectif)
            ->where('archive', false)
            ->when($du !== null, fn ($requete) => $requete->whereDate('created_at', '>=', $du))
            ->when($au !== null, fn ($requete) => $requete->whereDate('created_at', '<=', $au))
            ->selectRaw('filiale_id, count(*) as total, count(*) filter (where statut = ?) as gagnees', ['gagnee'])
            ->groupBy('filiale_id')
            // toBase() : la requete garde le Global Scope deja applique par
            // Piste::query() (il agit sur le Builder AVANT toBase()), mais
            // le resultat n'est plus hydrate en modeles Piste — cette
            // selection groupee ne porte pas les colonnes d'un Piste reel.
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function comptesActivites(array $perimetreEffectif, ?string $du, ?string $au, ?int $typeActiviteId): Collection
    {
        return Activite::query()
            ->whereIn('core.activite.filiale_id', $perimetreEffectif)
            ->when($du !== null, fn ($requete) => $requete->whereDate('date_heure', '>=', $du))
            ->when($au !== null, fn ($requete) => $requete->whereDate('date_heure', '<=', $au))
            // EF-12.6 — N'A AUCUN EFFET sur les grandeurs qui ne derivent
            // pas de core.activite (API-L7, description du parametre).
            ->when($typeActiviteId !== null, fn ($requete) => $requete->where('type_activite_id', $typeActiviteId))
            ->selectRaw('filiale_id, count(*) as total')
            ->groupBy('filiale_id')
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function comptesDevis(array $perimetreEffectif, ?string $du, ?string $au): Collection
    {
        return Devis::query()
            ->whereIn('core.devis.filiale_id', $perimetreEffectif)
            // « devis_emis » = devis sorti du brouillon (date_emission
            // renseignee), quel que soit son statut final ensuite —
            // API-L7 devis_emis/montant_devis_emis.
            ->whereNotNull('date_emission')
            ->when($du !== null, fn ($requete) => $requete->whereDate('date_emission', '>=', $du))
            ->when($au !== null, fn ($requete) => $requete->whereDate('date_emission', '<=', $au))
            ->selectRaw(
                'filiale_id, count(*) as emis, coalesce(sum(total_ht), 0) as montant_emis, count(*) filter (where statut = ?) as acceptes, coalesce(sum(total_ht) filter (where statut = ?), 0) as montant_acceptes',
                ['accepte', 'accepte']
            )
            ->groupBy('filiale_id')
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }
}
