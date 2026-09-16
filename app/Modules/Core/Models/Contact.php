<?php

namespace Modules\Core\Models;

use Database\Factories\Core\ContactFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L2 § modele_donnees « core.contact » — docs/schema-donnees.md
 * lignes 216-217.
 *
 * SUPPRESSION PHYSIQUE : interdite par construction (actif = false est la
 * desactivation). Aucun SoftDeletes.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $tiers_id
 * @property string $nom
 * @property string|null $prenom
 * @property string|null $fonction
 * @property string|null $telephone
 * @property string|null $email
 * @property int|null $fonction_decisionnelle_id
 * @property bool $actif
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class Contact extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<ContactFactory> */
    use HasFactory;

    protected $table = 'core.contact';

    protected $fillable = [
        'filiale_id',
        'tiers_id',
        'nom',
        'prenom',
        'fonction',
        'telephone',
        'email',
        'fonction_decisionnelle_id',
        'actif',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'actif' => 'boolean',
        ];
    }

    /**
     * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): ContactFactory
    {
        return ContactFactory::new();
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
     * @return BelongsTo<FonctionDecisionnelle, $this>
     */
    public function fonctionDecisionnelle(): BelongsTo
    {
        return $this->belongsTo(FonctionDecisionnelle::class, 'fonction_decisionnelle_id');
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
     * ARCHI-L2 § ADR-L2-02 — un contact n'a pas de titulaire propre : son
     * acces se DERIVE de celui du tiers auquel il appartient (meme titulaire,
     * meme equipe). Predicats du MODELE, appeles depuis ContactPolicy.
     */
    public function appartientAuTitulaire(Utilisateur $utilisateur): bool
    {
        return $this->tiers?->titulaire_id === $utilisateur->getKey();
    }

    public function releveDeLequipe(?int $equipeId): bool
    {
        return $equipeId !== null && $this->tiers?->titulaire?->equipe_id === $equipeId;
    }
}
