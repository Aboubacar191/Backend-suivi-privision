<?php

namespace Modules\Suivi\Policies;

use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Suivi\Models\TexteType;

/**
 * Mission dev-backend (ecran 96 « Textes types » du frontend commercial) —
 * CRUD complet de suivi_texte_type. POLICY DEDIEE, et non ModeleEditionPolicy
 * (deja enregistree sur TexteType::class dans SuiviServiceProvider pour
 * ModeleDevis ET TexteType, mais HORS PERIMETRE D'API-L4, jamais atteinte
 * par aucune route avant ce commit) : le perimetre demande ici differe de
 * celui de ModeleEditionPolicy sur l'ECRITURE (voir update()/create()
 * ci-dessous), et SuiviServiceProvider est mis a jour pour que CETTE classe
 * soit desormais la Policy REELLEMENT consultee par Gate::policy(TexteType::class).
 * ModeleEditionPolicy reste la Policy de ModeleDevis::class, inchangee —
 * Modules\Suivi\Http\Controllers\ModeleDevisController n'appelle de toute
 * facon jamais authorize() sur une instance de ModeleDevis : il reutilise
 * directement FilialePolicy sur la Filiale, meme patron que
 * ParametreFilialeController (consigne explicite de la mission).
 *
 * LECTURE (viewAny) : GRANTED LARGEMENT, meme patron qu'ArticlePolicy::
 * viewAny — « Un compte admin_groupe SEUL obtient l'ensemble vide par le
 * Global Scope » (TexteType::natureCloisonnement() = Structure ->
 * filialesAutorisees()). Ce n'est pas la Policy qui restreint la lecture a
 * la filiale courante, c'est le Global Scope. MEME ENSEMBLE DE FILIALES
 * QUE FilialePolicy::view AUTORISERAIT (propre filiale pour
 * commercial/responsable_commercial/dg_filiale, perimetre de supervision
 * pour dirigeant_groupe, toutes pour admin_groupe) : filialesAutorisees()
 * EST l'ensemble UNI entre roles qui porte exactement cette semantique
 * (ARCHI-L1-ADDENDUM, ADR-L1-11 point 6).
 *
 * ECRITURE (create/update/delete) : ETAIT administrateur_filiale SEUL sur
 * sa propre filiale, MEME REGLE QUE FilialePolicy::gererParametres, avec
 * une divergence DELIBEREMENT SIGNALEE (aucun elargissement a dg_filiale ni
 * a admin_groupe). Ce role est SUPPRIME le 14/10/2026 (decision
 * utilisateur, docs/decisions.md) : la capacite est REPORTEE SUR
 * dg_filiale, SEUL — la divergence signalee ci-dessus devient donc CADUQUE
 * (elle visait a ne PAS elargir a dg_filiale ; dg_filiale EST desormais le
 * role porteur, ce n'est plus un elargissement mais un simple changement de
 * nom du role restreint). Si admin_groupe devait aussi pouvoir ecrire des
 * textes types (comme il le peut aujourd'hui sur ModeleEditionPolicy::
 * create(), jamais cablee sur aucune route avant ce commit), ce serait
 * TOUJOURS un elargissement DELIBERE a demander au tech-lead — ce patron ne
 * le fait pas de lui-meme.
 */
class TexteTypePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, [
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe',
        ]);
    }

    public function view(Utilisateur $utilisateur, TexteType $texteType): bool
    {
        // Le Global Scope (filialesAutorisees(), nature Structure) a deja
        // filtre toute lecture par find()/query() : une instance atteinte
        // ici appartient donc deja a une filiale permise. view() ne refait
        // que le controle de ROLE, comme viewAny().
        return $this->viewAny($utilisateur);
    }

    /**
     * Aucune instance n'existe encore : filiale_id sera derive de
     * l'appelant par Modules\Core\Models\Concerns\AppartientAFiliale
     * (creating()), jamais accepte en entree (meme regle que
     * EcritureArticleRequest) — « sa propre filiale » est donc garanti par
     * construction, sans parametre supplementaire a verifier ici.
     */
    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['dg_filiale'])
            && $utilisateur->filiale_id !== null;
    }

    public function update(Utilisateur $utilisateur, TexteType $texteType): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['dg_filiale'])
            && $utilisateur->filiale_id === $texteType->filiale_id;
    }

    public function delete(Utilisateur $utilisateur, TexteType $texteType): bool
    {
        return $this->update($utilisateur, $texteType);
    }
}
