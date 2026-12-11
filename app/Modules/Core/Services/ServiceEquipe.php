<?php

namespace Modules\Core\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Exceptions\RefusMetier;
use Modules\Core\Exceptions\ResponsableHorsFiliale;
use Modules\Core\Exceptions\ResponsableSansRoleAttendu;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * EF-1.2, US-12 — gestion des equipes.
 *
 * NOUVEAU en mission S4c (couche HTTP), au meme titre et pour la meme raison
 * que Modules\Core\Services\ServiceFiliale : aucun service dedie a
 * core_equipe n'avait ete livre. core_equipe porte le trait
 * AppartientAFiliale (Equipe::query() est donc deja cloisonnee par le
 * Global Scope Modules\Core\Models\Scopes\FiltragePerimetreFiliale) : ce
 * service n'a donc PAS a repeter le filtrage par perimetre, seulement la
 * regle « responsable_id doit appartenir a la meme filiale ».
 *
 * RESTRICTION dg_filiale a la creation (decision utilisateur du 21/10/2026,
 * docs/decisions.md) — EquipePolicy::create() autorise desormais
 * admin_groupe OU dg_filiale, mais Policy::create() ne recoit aucune
 * instance cible (l'equipe n'existe pas encore) ni le payload soumis : la
 * restriction de PERIMETRE (filiale forcee, responsable obligatoire et
 * verifie) vit donc ICI, meme raisonnement de placement que
 * Modules\Core\Services\ServiceCompteUtilisateur::agitEnDgFilialeRestreint()
 * (voir son docbloc de classe pour le detail des trois raisons). Discipline
 * identique : REFUS EXPLICITE, JAMAIS DE CORRECTION SILENCIEUSE, des qu'une
 * valeur soumise contredit le perimetre de l'auteur. Un compte qui CUMULE
 * dg_filiale et admin_groupe garde le perimetre large d'admin_groupe,
 * JAMAIS la restriction.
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
        if ($this->agitEnDgFilialeRestreint($auteur)) {
            $this->verifierFilialeRestreinteALaCreation($donnees['filiale_id'], $auteur);
            $this->verifierResponsableCommercialObligatoire($donnees['responsable_id'] ?? null);
        }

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

    /**
     * Un compte qui CUMULE dg_filiale et admin_groupe garde les pleins
     * pouvoirs d'admin_groupe (conventions.roles_cumules, EC-03) : cette
     * restriction ne s'applique qu'au dg_filiale « pur ». Meme mecanique que
     * Modules\Core\Services\ServiceCompteUtilisateur::agitEnDgFilialeRestreint().
     */
    private function agitEnDgFilialeRestreint(Utilisateur $auteur): bool
    {
        return RolesCumules::unRoleParmi($auteur, ['dg_filiale'])
            && ! RolesCumules::unRoleParmi($auteur, ['admin_groupe']);
    }

    /**
     * filiale_id est TOUJOURS presente (EcritureEquipeRequest : required) :
     * pas de cas « absent » a forcer ici, contrairement a
     * ServiceCompteUtilisateur. Refus EXPLICITE, jamais de correction
     * silencieuse, des qu'une valeur differente de celle de l'auteur est
     * soumise.
     */
    private function verifierFilialeRestreinteALaCreation(int $filialeId, Utilisateur $auteur): void
    {
        if ($filialeId !== $auteur->filiale_id) {
            throw new RefusMetier(
                'filiale_hors_perimetre_dg_filiale',
                'Un dirigeant de filiale ne peut creer une equipe que dans sa propre filiale.',
            );
        }
    }

    /**
     * Decision utilisateur du 21/10/2026 : un dg_filiale restreint doit
     * affecter un responsable commercial valide DES LA CREATION — refus
     * explicite si absent/null, ou si l'utilisateur designe ne porte pas le
     * role responsable_commercial. N'affecte PAS
     * verifierResponsableMemeFiliale() ci-dessus, qui reste la SEULE
     * verification pour admin_groupe (lacune preexistante assumee : le role
     * du responsable n'est toujours pas verifie pour admin_groupe, hors
     * perimetre de cette mission).
     */
    private function verifierResponsableCommercialObligatoire(?int $responsableId): void
    {
        if ($responsableId === null) {
            throw new ResponsableSansRoleAttendu;
        }

        $responsable = Utilisateur::query()->find($responsableId);

        if ($responsable === null || ! $responsable->hasRole('responsable_commercial')) {
            throw new ResponsableSansRoleAttendu;
        }
    }
}
