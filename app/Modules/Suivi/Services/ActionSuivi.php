<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Carbon;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi as ActionSuiviModele;
use Modules\Suivi\Models\AffectationCompte;

/**
 * ARCHI-L3 § conventions.structure_des_services_de_L3 — RG-11, RG-12.
 *
 * AMB-L3-03, arbitrage rendu (mission BACKEND-L3b) : une action doit se
 * rattacher a une piste OU une affectation. La garde applicative ICI double
 * desormais le CHECK de base chk_action_suivi_piste_ou_affectation
 * (migration 2026_09_17_000270).
 */
class ActionSuivi
{
    /**
     * @param  array{piste_id?: ?int, affectation_id?: ?int, activite_origine_id?: ?int, libelle: string, responsable_id: int, assigne_par?: ?int, echeance: string, priorite?: string}  $donnees
     */
    public function creer(array $donnees, Utilisateur $auteur): ActionSuiviModele
    {
        $pisteId = $donnees['piste_id'] ?? null;
        $affectationId = $donnees['affectation_id'] ?? null;

        if ($pisteId === null && $affectationId === null) {
            throw new DonneeInvalideMetier(
                'action_sans_rattachement',
                'Une action doit se rattacher a une piste ou a une affectation.'
            );
        }

        // filiale_id est DERIVEE du parent, explicitement — le renseigner
        // par defaut via Auth::user() (AppartientAFiliale) serait faux hors
        // contexte HTTP authentifie (commande, file) et pour un compte
        // groupe (filiale_id null).
        $filialeId = $pisteId !== null
            ? Piste::query()->whereKey($pisteId)->value('filiale_id')
            : AffectationCompte::query()->whereKey($affectationId)->value('filiale_id');

        return ActionSuiviModele::query()->create([
            ...$donnees,
            'filiale_id' => $filialeId,
            'statut' => 'a_faire',
            'nb_reports' => 0,
            'created_by' => $auteur->getKey(),
            'updated_by' => $auteur->getKey(),
        ]);
    }

    /**
     * RG-12 — reporte l'echeance, incremente nb_reports.
     */
    public function reporter(ActionSuiviModele $action, string $nouvelleEcheance, Utilisateur $auteur): ActionSuiviModele
    {
        $this->garantirNonTerminale($action);

        $action->echeance = Carbon::parse($nouvelleEcheance);
        $action->nb_reports = $action->nb_reports + 1;
        $action->statut = 'en_cours';
        $action->updated_by = $auteur->getKey();
        $action->save();

        return $action;
    }

    public function realiser(ActionSuiviModele $action, Utilisateur $auteur, ?int $activiteRealisationId = null): ActionSuiviModele
    {
        $this->garantirNonTerminale($action);

        $action->statut = 'realisee';
        $action->activite_realisation_id = $activiteRealisationId;
        $action->updated_by = $auteur->getKey();
        $action->save();

        return $action;
    }

    public function annuler(ActionSuiviModele $action, string $motif, Utilisateur $auteur): ActionSuiviModele
    {
        $this->garantirNonTerminale($action);

        $action->statut = 'annulee';
        $action->motif = $motif;
        $action->updated_by = $auteur->getKey();
        $action->save();

        return $action;
    }

    /**
     * ARB-L3-05 — troisieme branche de l'aiguillage du PATCH
     * /suivi/actions/{id} (docs/api.md ligne 96) : libelle et/ou priorite,
     * SANS toucher a l'echeance (reporter()) ni au statut (annuler()/
     * realiser()). Ajout PUREMENT ADDITIF : aucune signature existante ne
     * change.
     *
     * @param  array{libelle?: string, priorite?: string}  $champs  LISTE BLANCHE : seuls libelle et priorite sont ecrits, tout autre champ est ignore par ce service (le filtrage des champs interdits est une regle de FORME, portee par la FormRequest, hors perimetre).
     */
    public function modifier(ActionSuiviModele $action, array $champs, Utilisateur $auteur): ActionSuiviModele
    {
        $this->garantirNonTerminale($action);

        if (array_key_exists('libelle', $champs)) {
            $action->libelle = $champs['libelle'];
        }

        if (array_key_exists('priorite', $champs)) {
            $action->priorite = $champs['priorite'];
        }

        $action->updated_by = $auteur->getKey();
        $action->save();

        return $action;
    }

    private function garantirNonTerminale(ActionSuiviModele $action): void
    {
        if (in_array($action->statut, ['realisee', 'annulee'], true)) {
            throw new ConflitDonnees('action_deja_realisee', 'Cette action est deja terminee (realisee ou annulee).');
        }
    }
}
