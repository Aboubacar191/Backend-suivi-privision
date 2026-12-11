<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Modules\Core\Exceptions\RefusMetier;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * EF-1.3, EF-1.5, US-12 — orchestre la creation/modification d'un compte
 * AUTOUR de Modules\Core\Services\ServiceUtilisateur (livre, non modifie),
 * pour les deux besoins que ce dernier ne couvre pas :
 *
 *  1. EcritureUtilisateur ne transmet aucun mot de passe (EF-1.5, « decision
 *     deliberee ») : core_utilisateur.password est pourtant NOT NULL. Ce
 *     service genere donc un mot de passe ALEATOIRE INUTILISABLE (jamais
 *     communique) avant d'appeler ServiceUtilisateur::creer(), puis envoie
 *     le lien de definition via le meme canal que la reinitialisation
 *     (Password::sendResetLink, reutilise par symetrie avec
 *     Modules\Core\Services\Authentification::demanderReinitialisation()).
 *  2. 'roles' n'est pas une colonne fillable de core_utilisateur (les roles
 *     vivent dans les tables spatie, ADR-L1-06.consequence_sur_spatie) :
 *     ServiceUtilisateur::creer()/modifier() l'ignorent silencieusement.
 *     Ce service appelle syncRoles() explicitement, apres coup.
 *
 * NOUVEAU en mission S4c — a signaler au tech-lead : sans ce service,
 * POST /utilisateurs echouerait des le premier appel (contrainte NOT NULL
 * sur password) et aucun role ne serait jamais attribue.
 *
 * RESTRICTION 1 — dg_filiale (decision utilisateur du 14/10/2026,
 * docs/decisions.md, qui REMPLACE celle du 13/10/2026 portee jusqu'ici par
 * administrateur_filiale, role SUPPRIME). Memes raisons de placement que
 * ci-dessous (RESTRICTION 2) : perimetre dependant du PAYLOAD, pas
 * seulement de l'acteur, donc hors de portee d'une Policy a la creation.
 *
 * RESTRICTION 2 — responsable_commercial (NOUVELLE capacite, decision
 * utilisateur du 14/10/2026, INDEPENDANTE de la RESTRICTION 1) : peut
 * creer/modifier UNIQUEMENT un compte commercial, UNIQUEMENT dans SA PROPRE
 * equipe ET SA PROPRE filiale.
 *
 * Trois raisons a cet emplacement, pour les DEUX restrictions, et pas un
 * autre :
 *   - PAS dans UtilisateurPolicy : create() ne recoit aucune instance cible
 *     (elle n'existe pas encore a la creation) et AUCUNE Policy Laravel ne
 *     recoit le payload de la requete — la restriction (roles attribuables,
 *     filiale/equipe forcees) depend pourtant entierement de CE QUI est
 *     soumis, pas seulement de QUI soumet.
 *   - PAS dans EcritureUtilisateurRequest/EcritureUtilisateurPartielleRequest
 *     : la regle depend de l'ACTEUR (quel role PORTE l'auteur de la
 *     requete), jamais de la seule FORME des donnees — ce n'est donc pas une
 *     regle de validation mais une regle de gestion, qui vit dans la couche
 *     Service (CLAUDE.md § 2).
 *   - ICI, $auteur est deja disponible, et c'est le DERNIER point commun
 *     avant l'ecriture en base (ServiceUtilisateur::creer()/modifier()) :
 *     verifier ici garantit un refus FAIL-FAST, avant toute ecriture
 *     partielle.
 *
 * Decision assumee pour les DEUX restrictions : REFUS EXPLICITE, JAMAIS DE
 * CORRECTION SILENCIEUSE, des qu'une valeur EXPLICITEMENT fournie contredit
 * le perimetre de l'auteur (filiale/equipe differente, role hors liste
 * attribuable). Seule exception, documentee comme telle : filiale_id (et,
 * pour la RESTRICTION 2, equipe_id) ABSENT (pas different, ABSENT) du corps
 * d'une CREATION est FORCE a celle de l'auteur — un acteur restreint ne cree
 * jamais un compte « hors de son propre perimetre », et ne pas le forcer
 * laisserait le champ a NULL (comptes groupe), une incoherence pire qu'une
 * correction implicite documentee.
 *
 * CUMUL dg_filiale + responsable_commercial (sans admin_groupe) : profite
 * du perimetre le PLUS LARGE des deux (celui de dg_filiale — trois roles
 * attribuables, filiale seule forcee), JAMAIS du plus etroit. C'est la
 * raison d'etre de l'exemption 'dg_filiale' dans
 * agitEnResponsableCommercialRestreint() ci-dessous : un compte qui cumule
 * les deux n'est PAS compte comme un responsable_commercial restreint, il
 * reste couvert par la restriction dg_filiale (moins etroite).
 */
class ServiceCompteUtilisateur
{
    /**
     * Roles qu'un dg_filiale (non cumule avec admin_groupe) peut attribuer
     * a un compte — strictement les roles DE FILIALE. admin_groupe et
     * dirigeant_groupe (roles GROUPE, hors de son perimetre) en sont
     * delibatement exclus : les y ajouter serait une escalade de privilege.
     *
     * @var list<string>
     */
    private const ROLES_ATTRIBUABLES_PAR_DG_FILIALE = [
        'commercial', 'responsable_commercial', 'dg_filiale',
    ];

    /**
     * Roles qu'un responsable_commercial (non cumule avec admin_groupe ni
     * dg_filiale) peut attribuer a un compte — UN SEUL role, commercial.
     * Un responsable_commercial ne peut jamais creer un pair ni un
     * superieur, meme dans sa propre equipe.
     *
     * @var list<string>
     */
    private const ROLES_ATTRIBUABLES_PAR_RESPONSABLE_COMMERCIAL = ['commercial'];

    /**
     * Libelle humain pour les deux codes de restriction — UNIQUEMENT pour
     * la lisibilite du message d'erreur (le code machine, lui, reste le
     * slug de role brut : role_hors_perimetre_dg_filiale,
     * filiale_hors_perimetre_responsable_commercial, etc.).
     *
     * @var array<string, string>
     */
    private const LIBELLES_RESTRICTION = [
        'dg_filiale' => 'dirigeant de filiale',
        'responsable_commercial' => 'responsable commercial',
    ];

    public function __construct(private readonly ServiceUtilisateur $serviceUtilisateur) {}

    /**
     * @param  array<string, mixed>  $donnees
     * @param  list<string>  $roles
     */
    public function creer(array $donnees, array $roles, Utilisateur $auteur): Utilisateur
    {
        if ($this->agitEnDgFilialeRestreint($auteur)) {
            $this->refuserRolesHorsPerimetre($roles, self::ROLES_ATTRIBUABLES_PAR_DG_FILIALE, 'dg_filiale');
            $donnees = $this->forcerOuVerifierFilialeALaCreation($donnees, $auteur, 'dg_filiale');
        }

        if ($this->agitEnResponsableCommercialRestreint($auteur)) {
            $this->refuserRolesHorsPerimetre($roles, self::ROLES_ATTRIBUABLES_PAR_RESPONSABLE_COMMERCIAL, 'responsable_commercial');
            $donnees = $this->forcerOuVerifierFilialeALaCreation($donnees, $auteur, 'responsable_commercial');
            $donnees = $this->forcerOuVerifierEquipeALaCreation($donnees, $auteur);
        }

        $donnees['password'] = Str::random(48);

        $utilisateur = $this->serviceUtilisateur->creer($donnees, $auteur);
        $utilisateur->syncRoles($roles);

        // EF-1.5 : « un lien de reinitialisation est envoye a l'interesse ».
        Password::sendResetLink(['email' => $utilisateur->email]);

        return $utilisateur;
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @param  list<string>|null  $roles  null : roles inchanges (absent du corps PATCH)
     */
    public function modifier(Utilisateur $cible, array $donnees, ?array $roles, Utilisateur $auteur): Utilisateur
    {
        if ($this->agitEnDgFilialeRestreint($auteur)) {
            // Un PATCH qui ne touche pas aux roles ($roles === null) ne
            // verifie rien ici : rien n'est soumis, rien a refuser.
            if ($roles !== null) {
                $this->refuserRolesHorsPerimetre($roles, self::ROLES_ATTRIBUABLES_PAR_DG_FILIALE, 'dg_filiale');
            }

            $this->refuserChangementDeFiliale($donnees, $cible, 'dg_filiale');
        }

        if ($this->agitEnResponsableCommercialRestreint($auteur)) {
            if ($roles !== null) {
                $this->refuserRolesHorsPerimetre($roles, self::ROLES_ATTRIBUABLES_PAR_RESPONSABLE_COMMERCIAL, 'responsable_commercial');
            }

            $this->refuserChangementDeFiliale($donnees, $cible, 'responsable_commercial');
            $this->refuserChangementDequipe($donnees, $cible);
        }

        $utilisateur = $this->serviceUtilisateur->modifier($cible, $donnees, $auteur);

        if ($roles !== null) {
            $utilisateur->syncRoles($roles);
        }

        return $utilisateur;
    }

    /**
     * Un compte qui CUMULE dg_filiale et admin_groupe garde les pleins
     * pouvoirs d'admin_groupe (conventions.roles_cumules, EC-03) : cette
     * restriction ne s'applique qu'au dg_filiale « pur ». Renomme depuis
     * agitEnAdministrateurFilialeRestreint() le 14/10/2026 : meme
     * mecanique, role porteur different (administrateur_filiale est
     * supprime).
     */
    private function agitEnDgFilialeRestreint(Utilisateur $auteur): bool
    {
        return RolesCumules::unRoleParmi($auteur, ['dg_filiale'])
            && ! RolesCumules::unRoleParmi($auteur, ['admin_groupe']);
    }

    /**
     * Un compte qui CUMULE responsable_commercial et admin_groupe OU
     * dg_filiale garde le perimetre le PLUS LARGE des deux (jamais le plus
     * etroit, voir le docbloc de classe) : cette restriction ne s'applique
     * qu'au responsable_commercial qui ne cumule AUCUN des deux.
     */
    private function agitEnResponsableCommercialRestreint(Utilisateur $auteur): bool
    {
        return RolesCumules::unRoleParmi($auteur, ['responsable_commercial'])
            && ! RolesCumules::unRoleParmi($auteur, ['admin_groupe', 'dg_filiale']);
    }

    /**
     * @param  list<string>  $roles
     * @param  list<string>  $rolesAttribuables
     */
    private function refuserRolesHorsPerimetre(array $roles, array $rolesAttribuables, string $codeRestriction): void
    {
        $rolesRefuses = array_values(array_diff($roles, $rolesAttribuables));

        if ($rolesRefuses !== []) {
            throw new RefusMetier(
                "role_hors_perimetre_{$codeRestriction}",
                sprintf(
                    "Un %s ne peut pas attribuer le role '%s' : seuls les roles (%s) sont attribuables.",
                    self::LIBELLES_RESTRICTION[$codeRestriction],
                    implode("', '", $rolesRefuses),
                    implode(', ', $rolesAttribuables),
                ),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    private function forcerOuVerifierFilialeALaCreation(array $donnees, Utilisateur $auteur, string $codeRestriction): array
    {
        if (! array_key_exists('filiale_id', $donnees)) {
            // Absent, pas different : force a la filiale de l'auteur (seule
            // exception documentee a « jamais de correction silencieuse »,
            // voir docbloc de classe).
            $donnees['filiale_id'] = $auteur->filiale_id;

            return $donnees;
        }

        if ($donnees['filiale_id'] !== $auteur->filiale_id) {
            throw new RefusMetier(
                "filiale_hors_perimetre_{$codeRestriction}",
                sprintf('Un %s ne peut creer un compte que dans sa propre filiale.', self::LIBELLES_RESTRICTION[$codeRestriction]),
            );
        }

        return $donnees;
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    private function forcerOuVerifierEquipeALaCreation(array $donnees, Utilisateur $auteur): array
    {
        if (! array_key_exists('equipe_id', $donnees)) {
            // Absent, pas different : force a l'equipe de l'auteur, meme
            // raisonnement que filiale_id ci-dessus.
            $donnees['equipe_id'] = $auteur->equipe_id;

            return $donnees;
        }

        if ($donnees['equipe_id'] !== $auteur->equipe_id) {
            throw new RefusMetier(
                'equipe_hors_perimetre_responsable_commercial',
                'Un responsable commercial ne peut creer un compte que dans sa propre equipe.',
            );
        }

        return $donnees;
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    private function refuserChangementDeFiliale(array $donnees, Utilisateur $cible, string $codeRestriction): void
    {
        if (array_key_exists('filiale_id', $donnees) && $donnees['filiale_id'] !== $cible->filiale_id) {
            throw new RefusMetier(
                "filiale_hors_perimetre_{$codeRestriction}",
                sprintf('Un %s ne peut pas faire changer un compte de filiale.', self::LIBELLES_RESTRICTION[$codeRestriction]),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    private function refuserChangementDequipe(array $donnees, Utilisateur $cible): void
    {
        if (array_key_exists('equipe_id', $donnees) && $donnees['equipe_id'] !== $cible->equipe_id) {
            throw new RefusMetier(
                'equipe_hors_perimetre_responsable_commercial',
                'Un responsable commercial ne peut pas faire changer un compte d\'equipe.',
            );
        }
    }
}
