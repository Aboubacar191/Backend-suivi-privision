<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\ModeleDevisFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L4 § modele_donnees « suivi_modele_devis » —
 * docs/schema-donnees.md ligne 527-528. Entete, pied, mentions legales et
 * logo du document PDF d'une filiale.
 *
 * Nature Structure (ADR-L4-08) : ni prix, ni client, ni montant — du
 * parametrage d'edition administrable par l'admin groupe
 * (docs/securite-droits.md ligne 118).
 *
 * UN SEUL MODELE PAR FILIALE (UNIQUE (filiale_id), DERIVE).
 *
 * logo_path, cachet_path : MEME REGIME QUE pdf_path ET bon_accord_path
 * (ET-09) — jamais exposes en clair dans une Resource.
 *
 * SPEC-DEVIS-2026-0001 (2026-10-09) — sept reglages de personnalisation fine
 * du PDF, TOUS a defaut inoffensif (nullable ou true) : une filiale qui ne
 * regle rien conserve exactement le rendu d'avant cette extension. Le
 * DEFAUT APPLIQUE quand un champ nullable vaut null est une responsabilite de
 * Modules\Suivi\Services\GenerationPdfDevis, jamais de ce modele.
 *
 * @property int $id
 * @property int $filiale_id
 * @property string|null $entete
 * @property string|null $pied
 * @property string|null $mentions_legales
 * @property string|null $logo_path
 * @property string|null $cachet_path
 * @property string|null $couleur_principale
 * @property string|null $intitule_document
 * @property array<int, string>|null $cles_conditions_commerciales
 * @property array<string, string|null>|null $libelles_colonnes
 * @property bool $afficher_sous_totaux_sections
 * @property bool $afficher_montant_lettres
 * @property bool $afficher_signature_commercial
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class ModeleDevis extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<ModeleDevisFactory> */
    use HasFactory;

    protected $table = 'suivi_modele_devis';

    protected $fillable = [
        'filiale_id',
        'entete',
        'pied',
        'mentions_legales',
        'logo_path',
        'cachet_path',
        'couleur_principale',
        'intitule_document',
        'cles_conditions_commerciales',
        'libelles_colonnes',
        'afficher_sous_totaux_sections',
        'afficher_montant_lettres',
        'afficher_signature_commercial',
        'created_by',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cles_conditions_commerciales' => 'array',
            'libelles_colonnes' => 'array',
            'afficher_sous_totaux_sections' => 'boolean',
            'afficher_montant_lettres' => 'boolean',
            'afficher_signature_commercial' => 'boolean',
        ];
    }

    /**
     * ARCHI-L4 § ADR-L4-08 — Structure.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Structure;
    }

    protected static function newFactory(): ModeleDevisFactory
    {
        return ModeleDevisFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function createur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'created_by');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function modificateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'updated_by');
    }
}
