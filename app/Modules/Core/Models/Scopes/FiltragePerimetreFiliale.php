<?php

namespace Modules\Core\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Contracts\ExposeFilialesAutorisees;
use RuntimeException;

/**
 * RGL0-05, CA-04 — Global Scope de cloisonnement par filiale.
 *
 * docs/securite-droits.md § 2 : trois filtres se cumulent a chaque requete,
 * dans l'ordre module actif -> perimetre (ce scope) -> role (Policy). Ce
 * scope porte a lui seul le deuxieme filtre pour tout modele utilisant le
 * trait Modules\Core\Models\Concerns\AppartientAFiliale.
 *
 * Retirer ce scope via withoutGlobalScope() est interdit hors commande
 * systeme, et doit alors etre commente et justifie a l'endroit de l'appel
 * (docs/securite-droits.md § 2).
 *
 * @implements Scope<Model>
 */
class FiltragePerimetreFiliale implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $utilisateur = Auth::user();

        // Cas limite impose par SPEC-L0 (cas_limites) : auth() vaut null en
        // contexte console — commandes artisan, seeders, jobs de la file
        // d'attente. Deux comportements sont exclus par la mission : planter
        // (appel de methode sur null), et filtrer sur null en produisant
        // whereIn('filiale_id', []), qui masquerait SILENCIEUSEMENT toutes
        // les donnees pour tout le monde. On choisit donc de NE PAS
        // appliquer de filtre du tout dans ce cas : le contexte console est
        // un contexte systeme deja privilegie (au meme titre que les
        // migrations elles-memes, qui s'executent hors de toute requete HTTP
        // utilisateur), non expose a un utilisateur final. La protection
        // reelle du cloisonnement s'exerce en contexte HTTP authentifie, seul
        // contexte ou la couche Policy (filtre n°3) s'applique egalement.
        // Un seeder ou une commande qui doit rester dans le perimetre d'une
        // filiale filtre explicitement, comme n'importe quelle requete
        // systeme — ce n'est pas le role de ce scope de le deviner.
        if ($utilisateur === null) {
            return;
        }

        if (! $utilisateur instanceof ExposeFilialesAutorisees) {
            // Le contrat Modules\Core\Contracts\ExposeFilialesAutorisees
            // n'est pas honore par le modele utilisateur authentifie. En
            // l'etat du lot L0, core.utilisateur n'existe pas encore et
            // App\Models\User ne l'implemente pas : aucun code de ce lot
            // n'emprunte ce chemin (aucune Policy, aucune route, cf.
            // hors_perimetre de SPEC-L0). On refuse plutot que de laisser
            // filer une requete non filtree si un modele venait a etre
            // interroge en contexte HTTP authentifie sans que le contrat
            // soit implemente : un oubli silencieux serait une faille de
            // cloisonnement, pas une simple erreur de type.
            throw new RuntimeException(sprintf(
                'RGL0-05 : le modele utilisateur authentifie [%s] doit implementer %s pour que le cloisonnement par filiale (CA-04) s\'applique.',
                $utilisateur::class,
                ExposeFilialesAutorisees::class,
            ));
        }

        $builder->whereIn($model->qualifyColumn('filiale_id'), $utilisateur->filialesAutorisees());
    }
}
