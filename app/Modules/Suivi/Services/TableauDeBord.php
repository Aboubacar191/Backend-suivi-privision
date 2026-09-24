<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DeviseDeConsolidation;
use Modules\Core\Services\PerimetreDeConsolidation;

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
    ) {}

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
            ->whereIn('filiale_id', $perimetreEffectif)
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
            ->whereIn('filiale_id', $perimetreEffectif)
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
            ->whereIn('filiale_id', $perimetreEffectif)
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
