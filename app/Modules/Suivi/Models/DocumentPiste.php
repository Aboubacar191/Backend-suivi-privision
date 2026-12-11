<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\DocumentPisteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;

/**
 * Decision LLM Council D1 (16/11/2026) — suivi_document_piste.
 * Piece jointe rattachee a une core_piste (et consultable depuis le
 * core_tiers parent). Stockage sur disque prive 'local' (ET-09), archivage
 * sans suppression physique (RG-22).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property string $nom_original
 * @property string $chemin
 * @property string $mime_type
 * @property int $taille_octets
 * @property bool $archive
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class DocumentPiste extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<DocumentPisteFactory> */
    use HasFactory;

    protected $table = 'suivi_document_piste';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'nom_original',
        'chemin',
        'mime_type',
        'taille_octets',
        'archive',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'taille_octets' => 'integer',
            'archive' => 'boolean',
        ];
    }

    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): DocumentPisteFactory
    {
        return DocumentPisteFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<Piste, $this>
     */
    public function piste(): BelongsTo
    {
        return $this->belongsTo(Piste::class, 'piste_id');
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
