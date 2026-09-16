<?php

namespace Modules\Core\Models;

use Database\Factories\Core\TiersFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L2 § modele_donnees « core.tiers » — RG-21, RG-25, EF-4.2, EF-4.3.
 *
 * Colonnes de facturation (adresse_facturation, contact_facturation_id,
 * conditions_paiement) : objet valide MOA le 14/09/2026 (docs/decisions.md).
 * AUCUN CHECK de base n'exige ces champs au statut 'client' : l'exigence de
 * RG-25/EF-4.2 est portee par Core\Services\ConversionTiers (mission
 * separee), pas par ce modele.
 *
 * SUPPRESSION PHYSIQUE INTERDITE (RG-22) : pas de SoftDeletes, archivage par
 * statut = 'archive'.
 *
 * @property int $id
 * @property int $filiale_id
 * @property string|null $code_client
 * @property string $raison_sociale
 * @property string|null $groupe_appartenance
 * @property string|null $forme_juridique
 * @property int|null $capital
 * @property string|null $activite
 * @property string|null $rccm
 * @property string|null $compte_contribuable
 * @property string|null $adresse_geo
 * @property string|null $adresse_postale
 * @property string|null $ville
 * @property string|null $email
 * @property string|null $site_web
 * @property string|null $telephone
 * @property string|null $fax
 * @property int|null $nb_filiales
 * @property int|null $nb_agences
 * @property Carbon|null $date_creation
 * @property int|null $effectif
 * @property int|null $chiffre_affaires
 * @property string|null $actionnariat
 * @property string $statut
 * @property int|null $titulaire_id
 * @property Carbon|null $converti_at
 * @property int|null $piste_origine_id
 * @property int|null $devis_origine_id
 * @property int|null $complete_pct
 * @property string|null $adresse_facturation
 * @property int|null $contact_facturation_id
 * @property string|null $conditions_paiement
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class Tiers extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<TiersFactory> */
    use HasFactory;

    protected $table = 'core.tiers';

    protected $fillable = [
        'filiale_id',
        'code_client',
        'raison_sociale',
        'groupe_appartenance',
        'forme_juridique',
        'capital',
        'activite',
        'rccm',
        'compte_contribuable',
        'adresse_geo',
        'adresse_postale',
        'ville',
        'email',
        'site_web',
        'telephone',
        'fax',
        'nb_filiales',
        'nb_agences',
        'date_creation',
        'effectif',
        'chiffre_affaires',
        'actionnariat',
        'statut',
        'titulaire_id',
        'converti_at',
        'piste_origine_id',
        'devis_origine_id',
        'complete_pct',
        'adresse_facturation',
        'contact_facturation_id',
        'conditions_paiement',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'capital' => 'integer',
            'nb_filiales' => 'integer',
            'nb_agences' => 'integer',
            'date_creation' => 'date',
            'effectif' => 'integer',
            'chiffre_affaires' => 'integer',
            'converti_at' => 'date',
            'complete_pct' => 'integer',
        ];
    }

    /**
     * ARCHI-L1-ADDENDUM § standards.nature_de_cloisonnement_d_un_modele,
     * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2 —
     * declaration explicite dans SA PROPRE classe, le defaut du trait n'est
     * pas une dispense.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): TiersFactory
    {
        return TiersFactory::new();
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
    public function titulaire(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'titulaire_id');
    }

    /**
     * @return BelongsTo<Piste, $this>
     */
    public function pisteOrigine(): BelongsTo
    {
        return $this->belongsTo(Piste::class, 'piste_origine_id');
    }

    /**
     * @return BelongsTo<Devis, $this>
     */
    public function devisOrigine(): BelongsTo
    {
        return $this->belongsTo(Devis::class, 'devis_origine_id');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contactFacturation(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_facturation_id');
    }

    /**
     * @return HasMany<Contact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class, 'tiers_id');
    }

    /**
     * @return HasMany<Piste, $this>
     */
    public function pistes(): HasMany
    {
        return $this->hasMany(Piste::class, 'tiers_id');
    }

    /**
     * @return HasMany<HistoriqueStatutTiers, $this>
     */
    public function historiqueStatuts(): HasMany
    {
        return $this->hasMany(HistoriqueStatutTiers::class, 'tiers_id');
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
     * ARCHI-L2 § ADR-L2-02, branche 'responsable_commercial' de TiersPolicy —
     * un tiers releve de l'equipe du titulaire courant. Predicat du MODELE
     * (GARDE 1 ne porte que sur les fichiers de Policy).
     */
    public function releveDeLequipe(?int $equipeId): bool
    {
        return $equipeId !== null && $this->titulaire?->equipe_id === $equipeId;
    }
}
