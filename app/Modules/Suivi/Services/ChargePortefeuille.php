<?php

namespace Modules\Suivi\Services;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Suivi\Models\ActionSuivi as ActionSuiviModele;
use Modules\Suivi\Models\AffectationCompte as AffectationCompteModele;
use stdClass;

/**
 * ARB-L3-03 — GET /suivi/portefeuilles/charge, docs/api.md ligne 88. Quatre
 * indicateurs, tous derives des tables DEJA LIVREES de L3 et du parametre de
 * filiale delai_compte_non_travaille_jours (RG-28, EF-5.8) ; aucun cinquieme
 * indicateur n'est invente (taux de transformation, CA signe, pipeline —
 * releveraient de L7 ou de pilotage, CLAUDE.md regle 1).
 *
 * Nom IMPOSE par le contrat API-L3. UNE requete groupee par table source
 * (jamais une requete par commercial, seuils_qualite equivalent a
 * ADR-L3-03) : suivi_affectation_compte pour comptes_actifs,
 * montant_potentiel_total et comptes_non_travailles ; suivi_action_suivi,
 * cle DIFFERENTE (responsable_id), pour actions_en_retard.
 */
class ChargePortefeuille
{
    public function __construct(private readonly ResolveurParametreFiliale $parametres) {}

    /**
     * cle = commercial_id. MEME CONVENTION que
     * Suivi\Services\CouvertureDecisionnelle::pourPistes : un commercial
     * SANS AUCUNE ligne (ni affectation, ni action) est ABSENT du tableau —
     * c'est a l'appelant de traduire une cle absente en une ligne A ZERO
     * PARTOUT, ce qui est une reponse LEGITIME (docs/api.md ligne 88 : un
     * commercial sans portefeuille est l'information cherchee, pas une
     * absence de donnee).
     *
     * @param  list<int>  $utilisateurIds
     * @return array<int, array{comptes_actifs: int, montant_potentiel_total: int, comptes_non_travailles: int, actions_en_retard: int}>
     */
    public function pourCommerciaux(array $utilisateurIds): array
    {
        if ($utilisateurIds === []) {
            return [];
        }

        $resultats = [];

        foreach ($this->agregerAffectations($utilisateurIds) as $ligne) {
            $resultats[(int) $ligne->commercial_id] = [
                'comptes_actifs' => (int) $ligne->comptes_actifs,
                'montant_potentiel_total' => (int) $ligne->montant_potentiel_total,
                'comptes_non_travailles' => (int) $ligne->comptes_non_travailles,
                'actions_en_retard' => 0,
            ];
        }

        foreach ($this->agregerActionsEnRetard($utilisateurIds) as $ligne) {
            $id = (int) $ligne->responsable_id;

            $resultats[$id] ??= [
                'comptes_actifs' => 0,
                'montant_potentiel_total' => 0,
                'comptes_non_travailles' => 0,
                'actions_en_retard' => 0,
            ];
            $resultats[$id]['actions_en_retard'] = (int) $ligne->actions_en_retard;
        }

        return $resultats;
    }

    /**
     * UNE seule requete groupee sur suivi_affectation_compte pour LES N
     * commerciaux demandes (partition ACTIVE, AffectationCompte::actives(),
     * MEME DEFINITION DU TITULAIRE QUE RG-27 ET ADR-L3-07).
     *
     * comptes_non_travailles (RG-28, EF-5.8) : NOT EXISTS correle sur
     * core_activite, borne par delai_compte_non_travaille_jours LU PAR
     * FILIALE (jamais code en dur). Le cutoff n'est calcule QUE pour les
     * filiales REELLEMENT presentes parmi les affectations actives des
     * commerciaux demandes (collecte prealable, legere, bornee par le
     * nombre de filiales — jamais par le nombre de commerciaux), puis
     * injecte via un CASE...WHEN PARAMETRE : toujours UNE seule requete
     * d'agregation groupee, jamais une requete par commercial ni par ligne.
     *
     * @param  list<int>  $utilisateurIds
     * @return Collection<int, stdClass>
     */
    private function agregerAffectations(array $utilisateurIds): Collection
    {
        $filialeIds = AffectationCompteModele::query()
            ->actives()
            ->whereIn('commercial_id', $utilisateurIds)
            ->distinct()
            ->pluck('filiale_id')
            ->all();

        if ($filialeIds === []) {
            return collect();
        }

        [$expressionSeuil, $bindingsSeuil] = $this->expressionSeuilNonTravaille($filialeIds);

        return AffectationCompteModele::query()
            ->select('commercial_id')
            ->selectRaw('COUNT(*) AS comptes_actifs')
            ->selectRaw('COALESCE(SUM(montant_potentiel), 0) AS montant_potentiel_total')
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN NOT EXISTS (
                    SELECT 1 FROM core_activite act
                    WHERE act.tiers_id = suivi_affectation_compte.tiers_id
                      AND act.date_heure >= {$expressionSeuil}
                ) THEN 1 ELSE 0 END), 0) AS comptes_non_travailles",
                $bindingsSeuil
            )
            ->actives()
            ->whereIn('commercial_id', $utilisateurIds)
            ->groupBy('commercial_id')
            // toBase() : memes raisons que CouvertureDecisionnelle — les
            // colonnes agregees ne sont pas des attributs du modele, la
            // requete Eloquent applique d'abord ses scopes (dont le Global
            // Scope de filiale) puis se convertit en Query\Builder brut.
            ->toBase()
            ->get();
    }

    /**
     * UNE seule requete groupee sur suivi_action_suivi — AUTRE TABLE, AUTRE
     * CLE de regroupement (responsable_id, pas commercial_id) : elle ne se
     * combine pas avec agregerAffectations() dans un meme GROUP BY sans
     * fausser l'un des deux comptages (les jointures multiplieraient les
     * lignes). Deux requetes groupees, TOUTES DEUX bornees par N commerciaux
     * et non par N requetes, respectent la meme contrainte anti-N+1.
     *
     * MEME DEFINITION DU RETARD que RG-12 (ActionSuivi::STATUTS_OUVERTS) :
     * statut dans { a_faire, en_cours } ET echeance < aujourd'hui — la seule
     * definition du module, partagee avec le futur filtre en_retard de GET
     * /suivi/actions (L4, hors perimetre de cette mission).
     *
     * @param  list<int>  $utilisateurIds
     * @return Collection<int, stdClass>
     */
    private function agregerActionsEnRetard(array $utilisateurIds): Collection
    {
        return ActionSuiviModele::query()
            ->select('responsable_id')
            ->selectRaw('COUNT(*) AS actions_en_retard')
            ->whereIn('responsable_id', $utilisateurIds)
            ->whereIn('statut', ActionSuiviModele::STATUTS_OUVERTS)
            ->where('echeance', '<', Carbon::today()->toDateString())
            ->groupBy('responsable_id')
            ->toBase()
            ->get();
    }

    /**
     * Mission BACKEND-suivi (ecart maquette 42 « Comptes non travailles »,
     * second tableau, 12/10/2026) — GET /suivi/portefeuilles/comptes-non-
     * travailles. A LA DIFFERENCE DE pourCommerciaux() (un COMPTEUR par
     * commercial), cette methode rend la LISTE NOMMEE des affectations
     * concernees : UNE LIGNE PAR COMPTE, pas par commercial. MEME SOURCE
     * (suivi_affectation_compte ACTIF) et MEME SEUIL PARAMETRE PAR FILIALE
     * (self::expressionSeuilNonTravaille(), PUBLIC, AUCUNE logique de seuil
     * dupliquee) que comptes_non_travailles ci-dessus : les deux endpoints
     * doivent rester en accord, un compte qui alimente le compteur de
     * l'un alimente la ligne de l'autre.
     *
     * TOUTES LES COLONNES SONT QUALIFIEES EXPLICITEMENT (table.colonne),
     * MEME A TRAVERS whereIn/orderBy : core_tiers ET core_utilisateur
     * portent eux-memes une colonne 'statut' ; suivi_affectation_compte.
     * statut deviendrait AMBIGU (SQLSTATE[42702]) des que ces deux tables
     * sont jointes a affectation_compte dans la meme requete.
     * scopeActives() N'EST PAS REUTILISE ICI pour cette raison precise (il
     * ecrit whereIn('statut', ...) SANS qualification, correct seulement
     * tant qu'aucun JOIN n'est present) : la condition est reecrite,
     * qualifiee, directement.
     *
     * UNE SEULE requete, PAGINABLE NATIVEMENT EN SQL (ORDER BY + LIMIT/
     * OFFSET) : contrairement a ChargePortefeuilleController::
     * paginerEnMemoire (necessaire LA-BAS parce que le tri y porte sur une
     * valeur AGREGEE en PHP), ICI affecte_depuis_le EST une vraie colonne
     * SQL (suivi_affectation_compte.created_at), aucune pagination en
     * memoire n'est necessaire. toBase() : MEME RAISON que agregerAffectations()
     * ci-dessus — les alias de colonnes ne sont pas des attributs du modele
     * AffectationCompte, la requete Eloquent applique d'abord ses scopes
     * (dont le Global Scope de filiale) puis se convertit en Query\Builder
     * brut, hydratable sans surprise par le Resource appelant.
     *
     * derniere_activite_le (sous-requete groupee par tiers_id, MEME PATRON
     * que Suivi\Services\TableauDeBord::mesPistesRecentes) sert SEULEMENT a
     * calculer jours_sans_activite cote Resource (NULL si le tiers n'a
     * JAMAIS eu d'activite, auquel cas le Resource retombe sur
     * affecte_depuis_le) : ce n'est PAS un cinquieme indicateur invente, la
     * maquette 42 affiche explicitement cette colonne.
     *
     * @param  list<int>  $utilisateurIds
     */
    public function requeteComptesNonTravailles(array $utilisateurIds): QueryBuilder
    {
        if ($utilisateurIds === []) {
            return AffectationCompteModele::query()->whereRaw('1 = 0')->toBase();
        }

        $filialeIds = AffectationCompteModele::query()
            ->actives()
            ->whereIn('commercial_id', $utilisateurIds)
            ->distinct()
            ->pluck('filiale_id')
            ->all();

        if ($filialeIds === []) {
            return AffectationCompteModele::query()->whereRaw('1 = 0')->toBase();
        }

        [$expressionSeuil, $bindingsSeuil] = $this->expressionSeuilNonTravaille($filialeIds);

        $derniereActiviteParTiers = DB::table('core_activite')
            ->selectRaw('tiers_id, MAX(date_heure) as derniere_activite')
            ->whereNotNull('tiers_id')
            ->groupBy('tiers_id');

        return AffectationCompteModele::query()
            ->whereIn('suivi_affectation_compte.statut', AffectationCompteModele::STATUTS_ACTIFS)
            ->whereIn('suivi_affectation_compte.commercial_id', $utilisateurIds)
            ->join('core_tiers', 'core_tiers.id', '=', 'suivi_affectation_compte.tiers_id')
            ->join('core_utilisateur', 'core_utilisateur.id', '=', 'suivi_affectation_compte.commercial_id')
            ->leftJoinSub(
                $derniereActiviteParTiers,
                'derniere_activite_tiers',
                'derniere_activite_tiers.tiers_id',
                '=',
                'suivi_affectation_compte.tiers_id'
            )
            ->whereRaw(
                "NOT EXISTS (
                    SELECT 1 FROM core_activite act
                    WHERE act.tiers_id = suivi_affectation_compte.tiers_id
                      AND act.date_heure >= {$expressionSeuil}
                )",
                $bindingsSeuil
            )
            ->orderBy('suivi_affectation_compte.created_at')
            ->selectRaw(
                'suivi_affectation_compte.id as affectation_id, '.
                'suivi_affectation_compte.created_at as affecte_depuis_le, '.
                'derniere_activite_tiers.derniere_activite as derniere_activite_le, '.
                'core_tiers.id as tiers_id, core_tiers.raison_sociale as tiers_raison_sociale, '.
                'core_utilisateur.id as commercial_id, core_utilisateur.nom as commercial_nom, '.
                'core_utilisateur.prenom as commercial_prenom'
            )
            ->toBase();
    }

    /**
     * VISIBILITE ELARGIE A public (mission BACKEND-suivi, 12/10/2026) :
     * Modules\Suivi\Services\TableauDeBord::comptesNonTravaillesListePourMembres()
     * la REUTILISE pour composer, elle-meme, une requete NOT EXISTS sur
     * suivi_affectation_compte/core.activite destinee a UNE LISTE de
     * comptes (et non a un compteur) — AUCUNE LOGIQUE DE SEUIL N'EST
     * DUPLIQUEE, c'est LA MEME EXPRESSION PARAMETREE PAR FILIALE (jamais une
     * valeur codee en dur) qui sert les deux appelants.
     *
     * @param  list<int>  $filialeIds
     * @return array{0: string, 1: list<int|string>}
     */
    public function expressionSeuilNonTravaille(array $filialeIds): array
    {
        $parties = [];
        $bindings = [];

        foreach (array_unique($filialeIds) as $filialeId) {
            $seuil = Carbon::now()->subDays($this->parametres->delaiCompteNonTravailleJours($filialeId));
            $parties[] = 'WHEN ? THEN ?';
            $bindings[] = $filialeId;
            $bindings[] = $seuil->toDateTimeString();
        }

        $expression = 'CASE suivi_affectation_compte.filiale_id '.implode(' ', $parties).' END';

        return [$expression, $bindings];
    }
}
