<?php

namespace Modules\Core\Models;

use Database\Factories\Core\TypeActiviteFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Enums\NatureCloisonnement;

/**
 * ARCHI-L1 § modele_donnees « core_type_activite » — EF-2.1, US-17, RG-P12.
 * Seul des cinq referentiels a porter une colonne propre : compte_rdv, lue
 * par pilotage (DetecteurRdvQualifie, L5) — elle vit dans core, jamais dans
 * suivi.
 */
class TypeActivite extends Referentiel
{
    protected $table = 'core_type_activite';

    protected $fillable = [
        'filiale_id',
        'libelle',
        'ordre',
        'compte_rdv',
        'actif',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'compte_rdv' => 'boolean',
        ]);
    }

    protected static function newFactory(): TypeActiviteFactory
    {
        return TypeActiviteFactory::new();
    }

    /**
     * ARCHI-L1-ADDENDUM § standards.nature_de_cloisonnement_d_un_modele,
     * ADR-L1-11 point (5) — parametrage de filiale (C L M pour
     * admin_groupe), pas du contenu commercial.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Structure;
    }

    /**
     * ARCHI-L1-ADDENDUM — ecran 90 « Parametrage de la filiale › Types
     * d'activite » : colonne « Utilisations » de la maquette, exposee cote
     * API sous components.schemas.TypeActivite.nb_activites. COMPTE DERIVE,
     * JAMAIS STOCKE : source de verite = core_activite.type_activite_id
     * (Modules\Core\Models\Activite::typeActivite()). Chargee via
     * withCount('activites') par ServiceRechercheReferentiel::liste(),
     * jamais par un acces direct a cette relation depuis un controleur.
     *
     * @return HasMany<Activite, $this>
     */
    public function activites(): HasMany
    {
        return $this->hasMany(Activite::class, 'type_activite_id');
    }
}
