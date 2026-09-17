<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\AffectationCompteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L3 § modele_donnees « suivi.affectation_compte » —
 * docs/schema-donnees.md lignes 439-444. Table maitresse du portefeuille de
 * comptes (EF-5.x). RG-27 (un seul titulaire actif par tiers, verrouille par
 * un index unique partiel), RG-28 (objectif et echeance obligatoires).
 *
 * AUCUNE SUPPRESSION PHYSIQUE (RG-22) : une reaffectation cloture la ligne
 * en statut 'reaffectee' et en cree une nouvelle.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $tiers_id
 * @property int $commercial_id
 * @property int $affecte_par
 * @property string $objectif
 * @property int|null $montant_potentiel
 * @property Carbon $echeance
 * @property string $priorite
 * @property string|null $consignes
 * @property string $statut
 * @property string|null $motif_cloture
 * @property Carbon|null $cloture_at
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class AffectationCompte extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<AffectationCompteFactory> */
    use HasFactory;

    /**
     * ARCHI-L3 § modele_donnees « suivi.affectation_compte » — partition des
     * six statuts en ACTIFS et TERMINAUX (RG-27). Source UNIQUE de la
     * definition, reprise par l'index unique partiel de la migration, par
     * Suivi\Services\AffectationCompte et par Suivi\Services\ComptesDetenus
     * (ADR-L3-05, ADR-L3-07) : trois lecteurs, une seule regle.
     *
     * @var list<string>
     */
    public const STATUTS_ACTIFS = ['affectee', 'en_prospection', 'piste_ouverte'];

    /** @var list<string> */
    public const STATUTS_TERMINAUX = ['cloturee_succes', 'cloturee_sans_suite', 'reaffectee'];

    protected $table = 'suivi.affectation_compte';

    protected $fillable = [
        'filiale_id',
        'tiers_id',
        'commercial_id',
        'affecte_par',
        'objectif',
        'montant_potentiel',
        'echeance',
        'priorite',
        'consignes',
        'statut',
        'motif_cloture',
        'cloture_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'montant_potentiel' => 'integer',
            'echeance' => 'date',
            'cloture_at' => 'datetime',
        ];
    }

    /**
     * ARCHI-L3 § conventions.nature_de_cloisonnement_des_six_tables_de_L3.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): AffectationCompteFactory
    {
        return AffectationCompteFactory::new();
    }

    /**
     * ADR-L3-05, ADR-L3-07 — scope NOMME des lignes ACTIVES (self::STATUTS_ACTIFS).
     *
     * @param  Builder<self>  $requete
     * @return Builder<self>
     */
    public function scopeActives(Builder $requete): Builder
    {
        return $requete->whereIn('statut', self::STATUTS_ACTIFS);
    }

    /**
     * ARCHI-L3 § ADR-L3-06, branche 'responsable_commercial' d'AffectationComptePolicy.
     */
    public function releveDeLequipe(?int $equipeId): bool
    {
        return $equipeId !== null && $this->commercial?->equipe_id === $equipeId;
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
    public function commercial(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'commercial_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function affectePar(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'affecte_par');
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
