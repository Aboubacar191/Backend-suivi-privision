<?php

namespace Modules\Core\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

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

        // ADR-L1-01 (contrat gele ARCHI-L1) : Modules\Core\Models\Utilisateur
        // est le SEUL modele authentifiable de l'application et implemente
        // Modules\Core\Contracts\ExposeFilialesAutorisees directement (voir
        // config/auth.php, providers.users.model). Le garde defensif de L0
        // (« que se passe-t-il si le modele authentifiable n'implemente pas
        // le contrat ? ») n'a plus d'objet : une seule classe authentifiable
        // existe, elle porte le contrat, et App\Models\User a ete supprime
        // (ADR-L1-01) — la coexistence redoutee est devenue IMPOSSIBLE
        // plutot que seulement interdite par une verification a l'execution.
        $builder->whereIn($model->qualifyColumn('filiale_id'), $utilisateur->filialesAutorisees());
    }
}
