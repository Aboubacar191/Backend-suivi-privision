<?php

namespace Modules\Core\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Contracts\ExposeFilialesAutorisees;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Exceptions\ModeleAuthentifiableNonConforme;

/**
 * RGL0-05, CA-04 — Global Scope de cloisonnement par filiale.
 *
 * docs/securite-droits.md § 2 : trois filtres se cumulent a chaque requete,
 * dans l'ordre module actif -> perimetre (ce scope) -> role (Policy). Ce
 * scope porte a lui seul le deuxieme filtre pour tout modele utilisant le
 * trait Modules\Core\Models\Concerns\AppartientAFiliale.
 *
 * ARCHI-L1-ADDENDUM, ADR-L1-11 point (6) — choisit l'ensemble a appliquer
 * selon $model->natureCloisonnement() : ::Structure -> filialesAutorisees(),
 * ::Commerciale -> perimetreCommercial(). Un ensemble VIDE produit
 * whereIn(colonne, []) donc zero ligne : le scope ne se retire JAMAIS au
 * motif que l'ensemble est vide (standards.mode_d_echec_impose).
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

        // Cas limite SPEC-L0 (cas_limites) : contexte console (artisan,
        // seeders, jobs) -> Auth::user() vaut null. On NE filtre PAS du tout
        // (jamais whereIn('filiale_id', []), qui masquerait SILENCIEUSEMENT
        // toutes les donnees) : le contexte console est deja un contexte
        // systeme privilegie, non expose a un utilisateur final ; un
        // seeder/une commande qui doit rester dans une filiale filtre
        // explicitement, ce n'est pas le role de ce scope de le deviner.
        if ($utilisateur === null) {
            return;
        }

        $this->garantirConformiteDuContrat($utilisateur);

        $filiales = $this->natureDuModele($model) === NatureCloisonnement::Structure
            ? $utilisateur->filialesAutorisees()
            : $utilisateur->perimetreCommercial();

        $builder->whereIn($model->qualifyColumn('filiale_id'), $filiales);
    }

    /**
     * ADR-L1-13 — ADR-L1-01 posait un modele authentifiable UNIQUE et en
     * deduisait une IMPOSSIBILITE structurelle de coexistence. Mesure (audit
     * QA, storage/app/qa-l1/POINT-E.txt) : cette impossibilite n'est que
     * CONVENTIONNELLE, elle tient tant que config/auth.php n'est pas
     * surcharge (AUTH_MODEL, second garde, paquet tiers). Ce garde restaure
     * ferme le systeme AU POINT D'USAGE si la contradiction survient malgre
     * tout : il couvre les vecteurs que la configuration figee (sans
     * env()) ne couvre pas.
     *
     * class_implements() et non « instanceof » : depuis que config/auth.php
     * resout 'model' en dur (ADR-L1-13 point 1), Larastan RESOUT
     * STATIQUEMENT Auth::user() au type Utilisateur et considere donc un
     * « instanceof ExposeFilialesAutorisees » toujours vrai
     * (instanceof.alwaysTrue) — exactement la certitude conventionnelle, et
     * non structurelle, que ce garde existe pour ne pas presumer a
     * l'execution. La verification par reflexion des interfaces reellement
     * implementees par la classe RUNTIME de $utilisateur echappe a cette
     * sur-certitude statique tout en controlant EXACTEMENT la meme chose.
     */
    private function garantirConformiteDuContrat(object $utilisateur): void
    {
        if (! in_array(ExposeFilialesAutorisees::class, class_implements($utilisateur) ?: [], true)) {
            throw new ModeleAuthentifiableNonConforme($utilisateur::class);
        }
    }

    /**
     * method_exists() et non « instanceof AppartientAFiliale » :
     * AppartientAFiliale est un TRAIT PHP, jamais un type valide pour
     * instanceof (silencieusement toujours faux). En pratique ce scope
     * n'est ajoute que par des modeles utilisant le trait
     * (bootAppartientAFiliale()) ; le repli ::Commerciale ne joue que pour
     * un appel direct hors de ce mecanisme (tests unitaires bas niveau du
     * Scope) — et reste le plus etroit, coherent avec le defaut du trait.
     */
    private function natureDuModele(Model $model): NatureCloisonnement
    {
        return method_exists($model, 'natureCloisonnement')
            ? $model->natureCloisonnement()
            : NatureCloisonnement::Commerciale;
    }
}
