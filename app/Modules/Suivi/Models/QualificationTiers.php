<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\QualificationTiersFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Concerns\AccessibleParTiersCommercial;

/**
 * Decision LLM Council D3 (16/11/2026) — suivi_qualification_tiers.
 * Qualification financiere et actionnariale Grands Comptes rattachee en 1:1 a
 * core_tiers.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $tiers_id
 * @property string|null $groupe_appartenance
 * @property string|null $forme_juridique
 * @property int|null $capital_social
 * @property string|null $part_actionnariat_prive
 * @property string|null $part_actionnariat_public
 * @property int|null $nombre_filiales
 * @property int|null $nombre_agences
 * @property Carbon|null $date_creation_entreprise
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class QualificationTiers extends Model
{
    use AccessibleParTiersCommercial;
    use AppartientAFiliale;

    /** @use HasFactory<QualificationTiersFactory> */
    use HasFactory;

    protected $table = 'suivi_qualification_tiers';

    protected $fillable = [
        'filiale_id',
        'tiers_id',
        'groupe_appartenance',
        'forme_juridique',
        'capital_social',
        'part_actionnariat_prive',
        'part_actionnariat_public',
        'nombre_filiales',
        'nombre_agences',
        'date_creation_entreprise',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'capital_social' => 'integer',
            'part_actionnariat_prive' => 'decimal:2',
            'part_actionnariat_public' => 'decimal:2',
            'nombre_filiales' => 'integer',
            'nombre_agences' => 'integer',
            'date_creation_entreprise' => 'date',
        ];
    }

    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): QualificationTiersFactory
    {
        return QualificationTiersFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<Tiers, $this>
     */
    public function tiers(): BelongsTo
    {
        return $this->belongsTo(Tiers::class, 'tiers_id');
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
