<?php

namespace Modules\Core\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\AffectationPiste as AffectationPisteModele;
use Modules\Core\Models\Piste;
use Modules\Core\Models\PisteCategorieSolution;
use Modules\Core\Models\Utilisateur;

/**
 * API-L2 POST /pistes, PATCH /pistes/{id} — NOUVEAU en mission L2c (couche
 * HTTP), meme raison que Modules\Core\Services\ServiceEquipe (mission S4c de
 * L1) : aucun service dedie a la CREATION ni a la MODIFICATION D'ENSEMBLE
 * (intervenants, categories) d'une piste n'avait ete livre — seule
 * l'affectation UNITAIRE d'un intervenant (Modules\Core\Services\AffectationPiste)
 * et les transitions de statut (Modules\Core\Services\TransitionStatutPiste)
 * existent. Ce service les APPELLE, il n'en reecrit aucune.
 *
 * API-L2 operationId=creerPiste, RG-02 : « l'affectation ecrit
 * core_affectation_piste ET piste.porteur_id dans la MEME transaction » —
 * la piste est creee avec son porteur_id (colonne NOT NULL), puis
 * AffectationPiste::definirPorteur() pose la ligne d'affectation, SOURCE DE
 * VERITE, dans la meme transaction (elle re-ecrit porteur_id a l'identique,
 * ce n'est jamais une seconde source).
 */
class ServicePiste
{
    public function __construct(private readonly AffectationPiste $affectations) {}

    /**
     * API-L2 operationId=listerPistes — delegue le filtrage par intervenant
     * a Modules\Core\Models\Piste::visiblesPar() (le Global Scope de filiale
     * restant applique en amont, sans etre retire).
     *
     * @return LengthAwarePaginator<int, Piste>
     */
    public function liste(
        Utilisateur $utilisateur,
        ?string $statut,
        ?int $porteurId,
        ?int $tiersId,
        bool $archive,
        ?string $q,
        int $parPage = 25,
        ?int $filialeId = null,
    ): LengthAwarePaginator {
        $requete = Piste::visiblesPar($utilisateur)->where('archive', $archive);

        if ($statut !== null) {
            $requete->where('statut', $statut);
        }

        if ($porteurId !== null) {
            $requete->where('porteur_id', $porteurId);
        }

        if ($tiersId !== null) {
            $requete->where('tiers_id', $tiersId);
        }

        // Autorisation deja verifiee par PisteController::index() avant
        // d'atteindre ici (PistePolicy::viewListeFiliale()) : ce filtre ne
        // fait que RESTREINDRE une requete deja bornee au perimetre, jamais
        // l'elargir.
        if ($filialeId !== null) {
            $requete->where('filiale_id', $filialeId);
        }

        if ($q !== null && $q !== '') {
            $requete->whereRaw('lower(intitule) like ?', ['%'.mb_strtolower($q).'%']);
        }

        return $requete->orderByDesc('id')->paginate($parPage);
    }

    /**
     * @param  array<string, mixed>  $donnees  attributs Piste + porteur_id (requis), co_commerciaux_ids et categories_solution_ids (facultatifs)
     */
    public function creer(array $donnees, int $filialeId, Utilisateur $auteur): Piste
    {
        $porteurId = (int) $donnees['porteur_id'];
        /** @var list<int> $coCommerciauxIds */
        $coCommerciauxIds = $donnees['co_commerciaux_ids'] ?? [];
        /** @var list<int> $categoriesIds */
        $categoriesIds = $donnees['categories_solution_ids'] ?? [];

        unset($donnees['co_commerciaux_ids'], $donnees['categories_solution_ids']);

        return DB::transaction(function () use ($donnees, $porteurId, $coCommerciauxIds, $categoriesIds, $filialeId, $auteur): Piste {
            // BUG-L1-03 (QA-L1, precedent S4c) — DEFAULT PostgreSQL non
            // relu par create() : 'concurrence' est explicite ici plutot
            // que laisse au DEFAULT 'inconnu' de la colonne, pour que
            // l'instance retournee ne rende jamais null (API-L2
            // components.schemas.Piste.concurrence n'est pas nullable).
            $piste = Piste::query()->create([
                ...$donnees,
                'filiale_id' => $filialeId,
                'porteur_id' => $porteurId,
                'statut' => 'qualification',
                'concurrence' => $donnees['concurrence'] ?? 'inconnu',
                'archive' => false,
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);

            // RG-02 — l'affectation-source pose la ligne d'audit ET
            // reconfirme piste.porteur_id, dans CETTE MEME transaction
            // (Modules\Core\Services\AffectationPiste::definirPorteur).
            $this->affectations->definirPorteur($piste, Utilisateur::query()->findOrFail($porteurId), $auteur);

            foreach ($coCommerciauxIds as $utilisateurId) {
                $this->affectations->ajouterCoCommercial($piste, Utilisateur::query()->findOrFail($utilisateurId), $auteur);
            }

            $this->synchroniserCategories($piste, $categoriesIds, $filialeId, $auteur);

            return $piste;
        });
    }

    /**
     * @param  array<string, mixed>  $donnees  champs Piste + archive, categories_solution_ids et co_commerciaux_ids facultatifs
     */
    public function modifier(Piste $piste, array $donnees, Utilisateur $auteur): Piste
    {
        $categoriesIds = $donnees['categories_solution_ids'] ?? null;
        $coCommerciauxIds = $donnees['co_commerciaux_ids'] ?? null;

        unset($donnees['categories_solution_ids'], $donnees['co_commerciaux_ids']);

        return DB::transaction(function () use ($piste, $donnees, $categoriesIds, $coCommerciauxIds, $auteur): Piste {
            $piste->fill($donnees);
            $piste->updated_by = $auteur->getKey();
            $piste->save();

            if ($categoriesIds !== null) {
                $this->synchroniserCategories($piste, $categoriesIds, $piste->filiale_id, $auteur);
            }

            if ($coCommerciauxIds !== null) {
                $this->synchroniserCoCommerciaux($piste, $coCommerciauxIds, $auteur);
            }

            return $piste;
        });
    }

    /**
     * API-L2 POST /pistes/{id}/porteur, ChangementPorteurPiste — RG-02,
     * CA-33. « Cloture l'affectation sortante, ouvre l'entrante et met a
     * jour piste.porteur_id dans LA MEME transaction » : delegue a
     * Modules\Core\Services\AffectationPiste::definirPorteur(), non
     * reecrit. transferer_co_commerciaux=false retire EN PLUS les
     * co-commerciaux actifs (Modules\Core\Services\AffectationPiste::retirer(),
     * jamais une suppression physique, RG-22).
     */
    public function changerPorteur(Piste $piste, Utilisateur $nouveauPorteur, bool $transfererCoCommerciaux, Utilisateur $auteur): Piste
    {
        $this->verifierPisteReaffectable($piste);

        return DB::transaction(function () use ($piste, $nouveauPorteur, $transfererCoCommerciaux, $auteur): Piste {
            $this->affectations->definirPorteur($piste, $nouveauPorteur, $auteur);

            if (! $transfererCoCommerciaux) {
                $coCommerciauxActifsIds = AffectationPisteModele::query()
                    ->where('piste_id', $piste->getKey())
                    ->where('role', 'co_commercial')
                    ->whereNull('date_fin')
                    ->pluck('utilisateur_id')
                    ->all();

                foreach ($coCommerciauxActifsIds as $utilisateurId) {
                    $this->affectations->retirer($piste, Utilisateur::query()->findOrFail($utilisateurId), $auteur);
                }
            }

            return $piste->refresh();
        });
    }

    /**
     * API-L2 operationId=changerPorteurPiste, 409 — « la piste est archivee
     * ou dans un statut terminal (gagnee, perdue, abandonnee) : on ne
     * reaffecte pas une affaire close. »
     */
    private function verifierPisteReaffectable(Piste $piste): void
    {
        if ($piste->archive || in_array($piste->statut, ['gagnee', 'perdue', 'abandonnee'], true)) {
            throw new ConflitDonnees(
                'transition_statut_interdite',
                'Cette piste est archivee ou close : le porteur ne peut plus etre change.'
            );
        }
    }

    /**
     * EF-7.8 — « remplace l'ensemble des categories » : ce n'est pas une
     * entite historisee par RG-22 (contrairement a piste/activite/devis), le
     * remplacement physique (delete + recreation) est donc conforme au
     * contrat, qui l'exige explicitement ("Un tableau vide les retire
     * toutes").
     *
     * @param  list<int>  $categoriesIds
     */
    private function synchroniserCategories(Piste $piste, array $categoriesIds, int $filialeId, Utilisateur $auteur): void
    {
        PisteCategorieSolution::query()->where('piste_id', $piste->getKey())->delete();

        foreach (array_unique($categoriesIds) as $categorieId) {
            PisteCategorieSolution::query()->create([
                'filiale_id' => $filialeId,
                'piste_id' => $piste->getKey(),
                'categorie_solution_id' => $categorieId,
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);
        }
    }

    /**
     * RG-02, CA-33 — « remplace l'ensemble des co-commerciaux actifs. Le
     * porteur n'en fait jamais partie » (deja garanti par la FormRequest,
     * qui refuse porteur_id dans le tableau). Cloture les affectations
     * actives absentes du nouvel ensemble, ouvre celles qui manquent —
     * jamais de suppression physique (Modules\Core\Services\AffectationPiste).
     *
     * @param  list<int>  $coCommerciauxIds
     */
    private function synchroniserCoCommerciaux(Piste $piste, array $coCommerciauxIds, Utilisateur $auteur): void
    {
        $actifsIds = AffectationPisteModele::query()
            ->where('piste_id', $piste->getKey())
            ->where('role', 'co_commercial')
            ->whereNull('date_fin')
            ->pluck('utilisateur_id')
            ->all();

        $nouveaux = array_unique($coCommerciauxIds);

        foreach (array_diff($actifsIds, $nouveaux) as $utilisateurId) {
            $this->affectations->retirer($piste, Utilisateur::query()->findOrFail($utilisateurId), $auteur);
        }

        foreach (array_diff($nouveaux, $actifsIds) as $utilisateurId) {
            $this->affectations->ajouterCoCommercial($piste, Utilisateur::query()->findOrFail($utilisateurId), $auteur);
        }
    }
}
