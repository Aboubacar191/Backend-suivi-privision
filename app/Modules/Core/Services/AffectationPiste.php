<?php

namespace Modules\Core\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\UtilisateurHorsFiliale;
use Modules\Core\Models\AffectationPiste as AffectationPisteModele;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L2 § modele_donnees « core_affectation_piste » — RG-02, EF-7.2,
 * EF-7.6. « Une piste a exactement un porteur actif et zero a n
 * co-commerciaux, tous de la filiale de la piste. » AUCUNE ligne n'est
 * supprimee (RG-22) : une reaffectation renseigne date_fin et cree une
 * nouvelle ligne, date_fin etant la SEULE colonne modifiable apres
 * insertion.
 */
class AffectationPiste
{
    private const CONTRAINTE_PORTEUR_UNIQUE = 'uq_affectation_piste_porteur';

    private const CONTRAINTE_ROLE_ACTIF_UNIQUE = 'uq_affectation_piste_active';

    /**
     * RG-02 — cloture l'affectation 'porteur' active (le cas echeant) et en
     * ouvre une nouvelle, PUIS ecrit piste.porteur_id : la denormalisation
     * et sa source de verite sont ecrites dans LA MEME transaction
     * (conventions.structure_des_services_de_L2).
     */
    public function definirPorteur(Piste $piste, Utilisateur $utilisateur, Utilisateur $auteur, ?string $motif = null): AffectationPisteModele
    {
        $this->verifierMemeFiliale($piste, $utilisateur);

        return DB::transaction(function () use ($piste, $utilisateur, $auteur, $motif): AffectationPisteModele {
            AffectationPisteModele::query()
                ->where('piste_id', $piste->getKey())
                ->where('role', 'porteur')
                ->whereNull('date_fin')
                ->update([
                    'date_fin' => now()->toDateString(),
                    'updated_by' => $auteur->getKey(),
                ]);

            $affectation = $this->creer($piste, $utilisateur, 'porteur', $auteur, $motif, self::CONTRAINTE_PORTEUR_UNIQUE);

            $piste->porteur_id = $utilisateur->getKey();
            $piste->updated_by = $auteur->getKey();
            $piste->save();

            return $affectation;
        });
    }

    /**
     * RG-02 — co-commercial supplementaire, sans effet sur piste.porteur_id.
     */
    public function ajouterCoCommercial(Piste $piste, Utilisateur $utilisateur, Utilisateur $auteur, ?string $motif = null): AffectationPisteModele
    {
        $this->verifierMemeFiliale($piste, $utilisateur);

        return DB::transaction(
            fn (): AffectationPisteModele => $this->creer($piste, $utilisateur, 'co_commercial', $auteur, $motif, self::CONTRAINTE_ROLE_ACTIF_UNIQUE)
        );
    }

    /**
     * EF-7.6 — retire un intervenant (porteur ou co-commercial) SANS
     * supprimer la ligne : date_fin renseignee, tracee.
     */
    public function retirer(Piste $piste, Utilisateur $utilisateur, Utilisateur $auteur, ?string $motif = null): void
    {
        DB::transaction(function () use ($piste, $utilisateur, $auteur, $motif): void {
            AffectationPisteModele::query()
                ->where('piste_id', $piste->getKey())
                ->where('utilisateur_id', $utilisateur->getKey())
                ->whereNull('date_fin')
                ->update([
                    'date_fin' => now()->toDateString(),
                    'motif' => $motif,
                    'updated_by' => $auteur->getKey(),
                ]);
        });
    }

    private function creer(
        Piste $piste,
        Utilisateur $utilisateur,
        string $role,
        Utilisateur $auteur,
        ?string $motif,
        string $contrainteAttendue,
    ): AffectationPisteModele {
        try {
            return AffectationPisteModele::query()->create([
                'filiale_id' => $piste->filiale_id,
                'piste_id' => $piste->getKey(),
                'utilisateur_id' => $utilisateur->getKey(),
                'role' => $role,
                'date_debut' => now()->toDateString(),
                'date_fin' => null,
                'attribue_par' => $auteur->getKey(),
                'motif' => $motif,
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);
        } catch (QueryException $exception) {
            if ($this->estViolationIndex($exception, $contrainteAttendue)) {
                throw new ConflitDonnees(
                    'transition_statut_interdite',
                    'Cette affectation est deja active sur cette piste (RG-02).'
                );
            }

            throw $exception;
        }
    }

    private function estViolationIndex(QueryException $exception, string $contrainte): bool
    {
        $code = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        return in_array($code, ['23505', '23000'], true) && str_contains($exception->getMessage(), $contrainte);
    }

    private function verifierMemeFiliale(Piste $piste, Utilisateur $utilisateur): void
    {
        if ($utilisateur->filiale_id !== $piste->filiale_id) {
            throw new UtilisateurHorsFiliale;
        }
    }
}
