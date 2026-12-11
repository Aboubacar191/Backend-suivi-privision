<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Core\Policies\Concerns\VerifiePerimetre;

/**
 * ARCHI-L1 § matrice_droits_L1.groupe_filiales_equipes — meme ligne que
 * GroupePolicy : L pour les cinq roles (avec restriction de perimetre pour
 * les roles concernes), C L M A pour admin_groupe seul.
 */
class FilialePolicy
{
    public function viewAny(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, [
            'commercial', 'responsable_commercial', 'dg_filiale', 'dirigeant_groupe', 'admin_groupe',
        ]);
    }

    public function view(Utilisateur $utilisateur, Filiale $filiale): bool
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return true;
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['commercial', 'responsable_commercial', 'dg_filiale'])) {
            return $utilisateur->filiale_id === $filiale->getKey();
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['dirigeant_groupe'])) {
            return VerifiePerimetre::dansLePerimetre($utilisateur, $filiale->getKey(), Filiale::class, $filiale->getKey());
        }

        return false;
    }

    /**
     * PATCH /filiales/{id}/parametres — attribue initialement (2026-10-01)
     * au role administrateur_filiale, aujourd'hui SUPPRIME (decision
     * utilisateur du 14/10/2026, docs/decisions.md) : la capacite est
     * REPORTEE SUR dg_filiale, SEUL, sur SA PROPRE filiale — exactement la
     * meme condition qu'avant, seul le nom du role change. ADR-L4-08
     * (Modules\Core\Models\ParametreFiliale) documentait "administre par
     * son DG et par l'admin groupe" : ce report ne fait que combler l'ecart
     * entre cette documentation d'origine et le cablage reel.
     */
    public function gererParametres(Utilisateur $utilisateur, Filiale $filiale): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['dg_filiale'])
            && $utilisateur->filiale_id === $filiale->getKey();
    }

    public function create(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    /**
     * ADDENDUM (audit page Paramètres dg_filiale, 05/12/2026, décision
     * utilisateur explicite) — ouvert initialement au seul admin_groupe,
     * cette methode bloquait le dg_filiale sur /filiales/{id} (PATCH) et
     * /filiales/{id}/logo (POST, meme gate, FilialeController::
     * televerserLogo()) alors meme que gererParametres() ci-dessus le lui
     * accorde deja sur la MEME ressource depuis le 14/10/2026 : un ecart
     * entre deux capacites d'administration de sa propre filiale, jamais
     * voulu (CDC : le dg_filiale "administre aussi la filiale"). Meme
     * condition exacte que gererParametres().
     */
    public function update(Utilisateur $utilisateur, Filiale $filiale): bool
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return true;
        }

        return RolesCumules::unRoleParmi($utilisateur, ['dg_filiale'])
            && $utilisateur->filiale_id === $filiale->getKey();
    }

    public function archiver(Utilisateur $utilisateur, Filiale $filiale): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }

    /**
     * Mission dev-backend (ecran admin_groupe /filiales-groupe, 15/10/2026,
     * decision utilisateur explicite, docs/decisions.md) — GET
     * /filiales/indicateurs-groupe (connexions/echecs 30 jours, comptes
     * verrouilles) ET le parametre ?avec_statistiques_administration=1 de
     * GET /filiales (repartition des roles, modules, derniere connexion PAR
     * FILIALE). RESERVE A admin_groupe SEUL, A LA DIFFERENCE de viewAny()
     * ci-dessus (ouvert aux cinq roles) : ces agregats couvrent TOUT LE
     * GROUPE (ou, pour le second cas, exposent la repartition des roles
     * d'une filiale entiere), une donnee d'administration que seul ce role
     * consulte dans les deux captures de reference de cette mission —
     * aucune des deux ne montre dg_filiale ni un autre role sur ces ecrans.
     * Une extension a dg_filiale (scopee a sa propre filiale) resterait a
     * demander explicitement si un jour necessaire : NON INVENTEE ICI.
     */
    public function voirIndicateursGroupe(Utilisateur $utilisateur): bool
    {
        return RolesCumules::unRoleParmi($utilisateur, ['admin_groupe']);
    }
}
