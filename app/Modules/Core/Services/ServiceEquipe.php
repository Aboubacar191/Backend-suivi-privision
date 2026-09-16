<?php

namespace Modules\Core\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Exceptions\ResponsableHorsFiliale;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Utilisateur;

/**
 * EF-1.2, US-12 — gestion des equipes.
 *
 * NOUVEAU en mission S4c (couche HTTP), au meme titre et pour la meme raison
 * que Modules\Core\Services\ServiceFiliale : aucun service dedie a
 * core.equipe n'avait ete livre. core.equipe porte le trait
 * AppartientAFiliale (Equipe::query() est donc deja cloisonnee par le
 * Global Scope Modules\Core\Models\Scopes\FiltragePerimetreFiliale) : ce
 * service n'a donc PAS a repeter le filtrage par perimetre, seulement la
 * regle « responsable_id doit appartenir a la meme filiale ».
 */
class ServiceEquipe
{
    public function __construct(private readonly JournalAudit $journal) {}

    /**
     * @return LengthAwarePaginator<int, Equipe>
     */
    public function liste(?string $q, ?bool $actif, int $parPage = 25): LengthAwarePaginator
    {
        $requete = Equipe::query();

        if ($q !== null && $q !== '') {
            $requete->whereRaw('lower(libelle) like ?', ['%'.mb_strtolower($q).'%']);
        }

        if ($actif !== null) {
            $requete->where('actif', $actif);
        }

        return $requete->orderBy('libelle')->paginate($parPage);
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    public function creer(array $donnees, Utilisateur $auteur): Equipe
    {
        $this->verifierResponsableMemeFiliale($donnees['responsable_id'] ?? null, $donnees['filiale_id']);

        $donnees['created_by'] = $auteur->getKey();
        $donnees['updated_by'] = $auteur->getKey();

        // BUG-L1-03 : refresh() obligatoire pour relire le DEFAULT PostgreSQL
        // de actif, sans quoi la reponse 201 rend actif=null (voir
        // ServiceFiliale::creer pour la meme cause).
        $equipe = Equipe::query()->create($donnees)->refresh();

        $this->journal->enregistrer(
            utilisateurId: $auteur->getKey(),
            action: 'creation_equipe',
            objetType: Equipe::class,
            objetId: $equipe->getKey(),
            avant: null,
            apres: ['filiale_id' => $equipe->filiale_id, 'libelle' => $equipe->libelle],
            ip: null,
        );

        return $equipe;
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    public function modifier(Equipe $equipe, array $donnees, Utilisateur $auteur): Equipe
    {
        if (array_key_exists('responsable_id', $donnees) && $donnees['responsable_id'] !== null) {
            $this->verifierResponsableMemeFiliale($donnees['responsable_id'], $equipe->filiale_id);
        }

        $avant = $equipe->only(['libelle', 'responsable_id', 'actif']);

        $donnees['updated_by'] = $auteur->getKey();

        $equipe->fill($donnees)->save();

        $this->journal->enregistrer(
            utilisateurId: $auteur->getKey(),
            action: 'modification_equipe',
            objetType: Equipe::class,
            objetId: $equipe->getKey(),
            avant: $avant,
            apres: $equipe->only(['libelle', 'responsable_id', 'actif']),
            ip: null,
        );

        return $equipe->refresh();
    }

    private function verifierResponsableMemeFiliale(?int $responsableId, int $filialeId): void
    {
        if ($responsableId === null) {
            return;
        }

        $responsable = Utilisateur::query()->find($responsableId);

        if ($responsable === null || $responsable->filiale_id !== $filialeId) {
            throw new ResponsableHorsFiliale;
        }
    }
}
