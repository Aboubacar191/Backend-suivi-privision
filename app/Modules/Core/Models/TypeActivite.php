<?php

namespace Modules\Core\Models;

use Database\Factories\Core\TypeActiviteFactory;

/**
 * ARCHI-L1 § modele_donnees « core.type_activite » — EF-2.1, US-17, RG-P12.
 * Seul des cinq referentiels a porter une colonne propre : compte_rdv, lue
 * par pilotage (DetecteurRdvQualifie, L5) — elle vit dans core, jamais dans
 * suivi.
 */
class TypeActivite extends Referentiel
{
    protected $table = 'core.type_activite';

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
}
