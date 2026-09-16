<?php

namespace Modules\Core\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Models\Referentiel;
use Modules\Core\Models\Utilisateur;

/**
 * ADR-L1-06 — service UNIQUE, PARAMETRE par la classe du modele, factorisant
 * le comportement des cinq referentiels de filiale (origine_contact,
 * fonction_decisionnelle, categorie_solution, motif_perte, type_activite).
 * EF-2.1 a EF-2.5, US-17, RG-18, CA-23, CA-24.
 *
 * AUCUNE suppression : ni ici, ni ailleurs (RG-18, CA-24). Le modele abstrait
 * Modules\Core\Models\Referentiel leve deja une exception sur deleting().
 *
 * @template TReferentiel of Referentiel
 */
class ServiceReferentiel
{
    public function __construct(private readonly JournalAudit $journal) {}

    /**
     * @param  class-string<TReferentiel>  $modele
     * @return LengthAwarePaginator<int, TReferentiel>
     */
    public function liste(string $modele, int $parPage = 25): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, TReferentiel> $page */
        $page = $modele::query()->orderBy('ordre')->orderBy('libelle')->paginate($parPage);

        return $page;
    }

    /**
     * @param  class-string<TReferentiel>  $modele
     * @param  array<string, mixed>  $donnees
     * @return TReferentiel
     */
    public function creer(string $modele, array $donnees, Utilisateur $auteur): Referentiel
    {
        $donnees['created_by'] = $auteur->getKey();
        $donnees['updated_by'] = $auteur->getKey();

        /** @var TReferentiel $ligne */
        $ligne = $modele::query()->create($donnees);

        // BUG-L1-03 : refresh() obligatoire pour relire les DEFAULT
        // PostgreSQL (ordre, actif, compte_rdv pour TypeActivite), sans quoi
        // la reponse 201 rend ces champs requis a null (conformite API-L1).
        return $ligne->refresh();
    }

    /**
     * Couvre modification ET reordonnancement : les deux sont un UPDATE au
     * sens de la matrice des droits (colonne M), aucun n'est une
     * suppression.
     *
     * @param  TReferentiel  $ligne
     * @param  array<string, mixed>  $donnees
     * @return TReferentiel
     */
    public function modifier(Referentiel $ligne, array $donnees, Utilisateur $auteur): Referentiel
    {
        $avant = $ligne->only(['libelle', 'ordre', 'actif']);

        $donnees['updated_by'] = $auteur->getKey();
        $ligne->fill($donnees)->save();

        $this->journal->enregistrer(
            utilisateurId: $auteur->getKey(),
            action: 'modification_referentiel',
            objetType: $ligne::class,
            objetId: $ligne->getKey(),
            avant: $avant,
            apres: $ligne->only(['libelle', 'ordre', 'actif']),
            ip: null,
        );

        return $ligne->refresh();
    }

    /**
     * RG-18, CA-24 — DESACTIVATION, jamais suppression.
     *
     * @param  TReferentiel  $ligne
     * @return TReferentiel
     */
    public function desactiver(Referentiel $ligne, Utilisateur $auteur): Referentiel
    {
        return $this->modifier($ligne, ['actif' => false], $auteur);
    }
}
