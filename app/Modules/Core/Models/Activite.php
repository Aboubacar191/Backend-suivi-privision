<?php

namespace Modules\Core\Models;

use Database\Factories\Core\ActiviteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L2 § modele_donnees « core.activite » — docs/schema-donnees.md
 * lignes 304-309. TABLE LA PLUS VOLUMINEUSE DE L2.
 *
 * date_heure JAMAIS dans le futur (RG-10) : porte par la FormRequest et par
 * Core\Services\EnregistrementActivite (mission separee), pas par ce
 * modele. Modification libre pendant delai_modification_activite_heures,
 * puis correctif : une NOUVELLE ligne portant correctif_de_id, la ligne
 * d'origine n'est jamais ecrasee (RG-22).
 *
 * SUPPRESSION PHYSIQUE INTERDITE (RG-22) : aucun SoftDeletes.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int|null $piste_id
 * @property int $tiers_id
 * @property int $type_activite_id
 * @property Carbon $date_heure
 * @property int|null $duree_minutes
 * @property string $objet
 * @property string|null $compte_rendu
 * @property int $auteur_id
 * @property float|null $latitude
 * @property float|null $longitude
 * @property int|null $correctif_de_id
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class Activite extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<ActiviteFactory> */
    use HasFactory;

    protected $table = 'core.activite';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'tiers_id',
        'type_activite_id',
        'date_heure',
        'duree_minutes',
        'objet',
        'compte_rendu',
        'auteur_id',
        'latitude',
        'longitude',
        'correctif_de_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date_heure' => 'datetime',
            'duree_minutes' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
        ];
    }

    /**
     * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): ActiviteFactory
    {
        return ActiviteFactory::new();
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
     * @return BelongsTo<Tiers, $this>
     */
    public function tiers(): BelongsTo
    {
        return $this->belongsTo(Tiers::class, 'tiers_id');
    }

    /**
     * @return BelongsTo<TypeActivite, $this>
     */
    public function typeActivite(): BelongsTo
    {
        return $this->belongsTo(TypeActivite::class, 'type_activite_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'auteur_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function correctifDe(): BelongsTo
    {
        return $this->belongsTo(self::class, 'correctif_de_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function correctifs(): HasMany
    {
        return $this->hasMany(self::class, 'correctif_de_id');
    }

    /**
     * @return HasMany<ParticipantActivite, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(ParticipantActivite::class, 'activite_id');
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

    /**
     * ARCHI-L2 § ADR-L2-02, branche 'commercial' d'ActivitePolicy — l'auteur
     * voit toujours ce qu'il a saisi ; a defaut, l'acces se DERIVE de la
     * piste rattachee (porteur ou co-commercial), quand elle existe
     * (piste_id NULLABLE : prospection amont, EF-5.7). Predicat du MODELE.
     */
    public function appartientA(Utilisateur $utilisateur): bool
    {
        if ($this->auteur_id === $utilisateur->getKey()) {
            return true;
        }

        return $this->piste !== null
            && ($this->piste->porteur_id === $utilisateur->getKey() || $this->piste->estCoCommercial($utilisateur));
    }

    /**
     * Branche 'responsable_commercial' — l'activite releve de l'equipe si sa
     * piste en releve, ou a defaut si son auteur en fait partie (activite
     * sans piste, prospection amont).
     */
    public function releveDeLequipe(?int $equipeId): bool
    {
        if ($equipeId === null) {
            return false;
        }

        if ($this->piste !== null && $this->piste->releveDeLequipe($equipeId)) {
            return true;
        }

        return $this->auteur?->equipe_id === $equipeId;
    }
}
