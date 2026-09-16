<?php

namespace Modules\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Contracts\ExposeFilialesAutorisees;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Scopes\FiltragePerimetreFiliale;

/**
 * RGL0-05, CA-04 — trait de cloisonnement par filiale, a utiliser sur tout
 * modele Eloquent metier (CLAUDE.md : « toute table metier porte
 * filiale_id »). Il fait deux choses :
 *
 *   1. applique le Global Scope Modules\Core\Models\Scopes\FiltragePerimetreFiliale,
 *      qui restreint chaque lecture aux filiales autorisees de l'utilisateur
 *      authentifie (docs/securite-droits.md § 2) ;
 *   2. renseigne filiale_id a la creation quand l'appelant ne l'a pas fourni.
 *
 * `bootAppartientAFiliale()` suit la convention Eloquent boot{NomDuTrait}() :
 * Illuminate\Database\Eloquent\Concerns\HasAttributes::bootTraits() l'appelle
 * automatiquement pour tout modele qui `use` ce trait, sans avoir a
 * surcharger booted().
 */
trait AppartientAFiliale
{
    public static function bootAppartientAFiliale(): void
    {
        static::addGlobalScope(new FiltragePerimetreFiliale);

        static::creating(static function (Model $model): void {
            static::renseignerFilialeParDefaut($model);
        });
    }

    /**
     * RGL0-05 — renseigne filiale_id a la creation si absent.
     *
     * Cas limite (SPEC-L0 cas_limites) : en contexte console (commande
     * artisan, seeder, job de file), Auth::user() vaut null. Le trait ne
     * devine alors rien : filiale_id reste tel quel (probablement null), et
     * c'est a l'appelant systeme de le renseigner explicitement — la
     * contrainte NOT NULL de la migration reste le filet de securite final.
     * Deviner une filiale en l'absence d'utilisateur serait pire qu'une
     * erreur explicite : une donnee rattachee a la mauvaise filiale par
     * defaut.
     */
    protected static function renseignerFilialeParDefaut(Model $model): void
    {
        if ($model->getAttribute('filiale_id') !== null) {
            return;
        }

        $utilisateur = Auth::user();

        if (! $utilisateur instanceof ExposeFilialesAutorisees) {
            return;
        }

        $model->setAttribute('filiale_id', $utilisateur->filialeId());
    }

    /**
     * ARCHI-L1-ADDENDUM § standards.nature_de_cloisonnement_d_un_modele,
     * ADR-L1-11 point (4) — DEFAUT : ::Commerciale, l'ensemble le PLUS
     * ETROIT. Un modele qui oublie de se declarer est cloisonne trop fort,
     * jamais trop faiblement : il echoue en se fermant (des lignes
     * attendues manquent, les tests du lot tombent), jamais en ouvrant. Le
     * defaut est un FILET, pas une dispense : chaque modele de nature
     * Structure DOIT redeclarer explicitement natureCloisonnement() dans SA
     * PROPRE classe (verifie par reflexion, test d'architecture 2).
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }
}
