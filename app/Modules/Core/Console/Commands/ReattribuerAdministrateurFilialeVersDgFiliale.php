<?php

namespace Modules\Core\Console\Commands;

use Illuminate\Console\Command;
use Modules\Core\Models\Utilisateur;

/**
 * Commande UNE FOIS (one-shot), PAS planifiee dans bootstrap/app.php
 * withSchedule() — a la difference de Modules\Core\Console\Commands\
 * PurgerNotifications (ADR-L7-06, recurrente quotidienne). Vehicule du
 * correctif de DONNEES demande par l'utilisateur le 14/10/2026
 * (docs/decisions.md) : le role administrateur_filiale est SUPPRIME de
 * database/seeders/RolesSeeder.php et toutes ses capacites sont
 * REPORTEES SUR dg_filiale (FilialePolicy, TexteTypePolicy,
 * JournalAuditPolicy, UtilisateurPolicy, ServiceCompteUtilisateur).
 *
 * AVANT que ce retrait ne laisse un compte sans AUCUN role valide, cette
 * commande reattribue a dg_filiale tout compte qui porte ENCORE
 * administrateur_filiale. Au moment d'ecrire ceci, UN SEUL compte est
 * concerne en base (id=8, « Administrateur Filiale », filiale_id=1, AUCUN
 * autre role cumule, verifie manuellement avant cette mission) — mais la
 * commande n'en fait PAS une hypothese figee : elle interroge les comptes
 * qui portent le role, jamais un identifiant fixe en dur, pour rester
 * correcte si l'etat reel de la base differe de ce qui a ete verifie.
 *
 * IDEMPOTENTE : un deuxieme passage, ou un passage sur un jeu de donnees ou
 * plus personne ne porte ce role, ne fait rien (SUCCESS, message explicite,
 * aucune ecriture). Pour chaque compte trouve : CONSERVE tous ses roles
 * actuels SAUF administrateur_filiale, et AJOUTE dg_filiale s'il ne l'a pas
 * deja — jamais un syncRoles(['dg_filiale']) brut, qui ecraserait
 * silencieusement un eventuel AUTRE role cumule (aucun n'est attendu ici,
 * mais la commande ne le suppose pas).
 */
class ReattribuerAdministrateurFilialeVersDgFiliale extends Command
{
    protected $signature = 'core:reattribuer-administrateur-filiale-vers-dg-filiale';

    protected $description = 'Reattribue a dg_filiale tout compte portant encore le role supprime administrateur_filiale (migration de donnees, decision utilisateur du 14/10/2026).';

    public function handle(): int
    {
        $comptes = Utilisateur::query()
            ->whereHas('roles', fn ($requete) => $requete->where('name', 'administrateur_filiale'))
            ->get();

        if ($comptes->isEmpty()) {
            $this->info('core:reattribuer-administrateur-filiale-vers-dg-filiale : aucun compte a traiter.');

            return self::SUCCESS;
        }

        foreach ($comptes as $compte) {
            $rolesConserves = $compte->getRoleNames()
                ->reject(fn (string $role): bool => $role === 'administrateur_filiale')
                ->values()
                ->all();

            if (! in_array('dg_filiale', $rolesConserves, true)) {
                $rolesConserves[] = 'dg_filiale';
            }

            $compte->syncRoles($rolesConserves);

            $this->info(sprintf(
                'core:reattribuer-administrateur-filiale-vers-dg-filiale : compte #%d (%s) reattribue a [%s].',
                $compte->getKey(),
                $compte->email,
                implode(', ', $rolesConserves),
            ));
        }

        return self::SUCCESS;
    }
}
