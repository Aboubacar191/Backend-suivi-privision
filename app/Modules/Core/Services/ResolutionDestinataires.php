<?php

namespace Modules\Core\Services;

use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L7 § ADR-L7-02, decision point (2) — QUATRE RESOLUTIONS ET PAS UNE
 * DE PLUS, toutes DERIVEES de tables existantes, AUCUNE TABLE NOUVELLE :
 *   - « le porteur »                              -> core.piste.porteur_id ;
 *   - « son responsable »                          -> core.equipe.responsable_id
 *     de l'equipe du concerne ;
 *   - « les responsables commerciaux de la filiale » -> public.model_has_roles
 *     joint a core.utilisateur sur filiale_id, actif = true ;
 *   - « le directeur general »                     -> idem avec le role dg_filiale.
 *
 * TROIS REGLES DE BORD (ADR-L7-02), appliquees UNIFORMEMENT par
 * self::estEligible() a TOUTE resolution de cette classe : un utilisateur
 * INACTIF n'est jamais destinataire ; admin_groupe n'est JAMAIS
 * destinataire, d'aucun type ; dirigeant_groupe n'est destinataire d'AUCUN
 * type (aucun des quatorze ne le cite) — meme si le compte cumule ce role
 * avec un role commercial (RolesCumules), il est exclu ICI, plutot que de
 * compter sur le hasard d'un jeu de donnees ou aucun compte ne cumule.
 *
 * Rend des LISTES D'IDENTIFIANTS DEJA RESOLUS (list<int>), la forme attendue
 * par Modules\Core\Services\DemandeNotification::$destinataires. Ce service
 * NE CONNAIT NI Modules\Core\Contracts\EmetteurNotification NI
 * core.notification : il resout des destinataires, il n'emet rien.
 */
final class ResolutionDestinataires
{
    /**
     * « le porteur » — core.piste.porteur_id.
     *
     * @return list<int>
     */
    public function porteurDePiste(Piste $piste): array
    {
        return $this->filtrer([$piste->porteur]);
    }

    /**
     * « son responsable » — core.equipe.responsable_id de l'equipe du
     * concerne. [] si le concerne n'a pas d'equipe, ou si son equipe n'a
     * pas (encore) de responsable nomme (EF-1.2, responsable_id nullable).
     *
     * @return list<int>
     */
    public function responsableDe(Utilisateur $concerne): array
    {
        $equipe = $concerne->equipe;

        if ($equipe === null) {
            return [];
        }

        return $this->filtrer([$equipe->responsable]);
    }

    /**
     * « les responsables commerciaux de la filiale ».
     *
     * @return list<int>
     */
    public function responsablesCommerciauxDeFiliale(int $filialeId): array
    {
        return $this->parRoleEtFiliale('responsable_commercial', $filialeId);
    }

    /**
     * « le directeur general » — role dg_filiale de la filiale.
     *
     * @return list<int>
     */
    public function directeurGeneralDeFiliale(int $filialeId): array
    {
        return $this->parRoleEtFiliale('dg_filiale', $filialeId);
    }

    /**
     * whereHas('roles', ...) PLUTOT QUE LE SCOPE role() de spatie : ce
     * dernier resout le role par Role::findByName() et LEVE
     * RoleDoesNotExist si le role n'a pas encore ete seede (chemins
     * console/job sans utilisateur authentifie, par exemple). Un role
     * absent doit rendre un ENSEMBLE VIDE de destinataires, jamais faire
     * echouer la resolution.
     *
     * @return list<int>
     */
    private function parRoleEtFiliale(string $role, int $filialeId): array
    {
        return Utilisateur::query()
            ->whereHas('roles', static fn ($requete) => $requete->where('name', $role))
            ->where('filiale_id', $filialeId)
            ->where('actif', true)
            ->get()
            ->filter(fn (Utilisateur $utilisateur): bool => $this->estEligible($utilisateur))
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * @param  list<?Utilisateur>  $candidats
     * @return list<int>
     */
    private function filtrer(array $candidats): array
    {
        return collect($candidats)
            ->filter(fn (?Utilisateur $utilisateur): bool => $utilisateur !== null && $this->estEligible($utilisateur))
            ->pluck('id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * ADR-L7-02 — TROIS REGLES DE BORD : inactif jamais destinataire ;
     * admin_groupe jamais destinataire ; dirigeant_groupe jamais
     * destinataire.
     */
    private function estEligible(Utilisateur $utilisateur): bool
    {
        return $utilisateur->actif === true
            && ! $utilisateur->hasRole('admin_groupe')
            && ! $utilisateur->hasRole('dirigeant_groupe');
    }
}
