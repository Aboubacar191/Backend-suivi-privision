<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\TexteTypeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L4 § modele_donnees « suivi_texte_type » — docs/schema-donnees.md
 * ligne 527-528. Textes reutilisables d'une filiale, adresses par cle.
 *
 * Nature Structure (ADR-L4-08), pour la meme raison que ModeleDevis : ce
 * sont des textes d'edition, pas des donnees commerciales.
 *
 * AUCUNE LISTE BLANCHE DE CLES, contrairement a core_parametre_filiale : un
 * texte type est LU PAR UN UTILISATEUR, qui la choisit.
 *
 * @property int $id
 * @property int $filiale_id
 * @property string $cle
 * @property string $contenu
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class TexteType extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<TexteTypeFactory> */
    use HasFactory;

    protected $table = 'suivi_texte_type';

    protected $fillable = [
        'filiale_id',
        'cle',
        'contenu',
        'created_by',
        'updated_by',
    ];

    /**
     * ARCHI-L4 § ADR-L4-08 — Structure.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Structure;
    }

    protected static function newFactory(): TexteTypeFactory
    {
        return TexteTypeFactory::new();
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
