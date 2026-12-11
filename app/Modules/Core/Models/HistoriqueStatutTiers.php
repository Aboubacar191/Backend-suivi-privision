<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L2 § modele_donnees « core_historique_statut_tiers » —
 * docs/schema-donnees.md lignes 215-216. ADR-L2-04 (AMB-L2-03) : la DEMANDE
 * de conversion prospect -> client est une ligne de cette table a
 * valide_par NULL ; tiers.statut ne bascule qu'a la validation.
 *
 * Table en AJOUT SEUL, SAUF valide_par : seule colonne modifiable apres
 * insertion, au moment de la validation (Core\Services\ConversionTiers,
 * mission separee). Toute lecture d'historique destinee a l'affichage ou au
 * comptage doit filtrer valide_par IS NOT NULL (pas de scope ici : hors
 * perimetre de cette mission).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $tiers_id
 * @property string $ancien_statut
 * @property string $nouveau_statut
 * @property string|null $motif
 * @property Carbon $date
 * @property int|null $piste_id
 * @property int|null $devis_id
 * @property int|null $valide_par
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class HistoriqueStatutTiers extends Model
{
    use AppartientAFiliale;

    protected $table = 'core_historique_statut_tiers';

    protected $fillable = [
        'filiale_id',
        'tiers_id',
        'ancien_statut',
        'nouveau_statut',
        'motif',
        'date',
        'piste_id',
        'devis_id',
        'valide_par',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'datetime',
        ];
    }

    /**
     * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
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
     * @return BelongsTo<Piste, $this>
     */
    public function piste(): BelongsTo
    {
        return $this->belongsTo(Piste::class, 'piste_id');
    }

    /**
     * @return BelongsTo<Devis, $this>
     */
    public function devis(): BelongsTo
    {
        return $this->belongsTo(Devis::class, 'devis_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function valideur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'valide_par');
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
     * ADR-L2-04 point (5) — toute lecture destinee a l'AFFICHAGE ou au
     * COMPTAGE exclut la demande de conversion EN ATTENTE (nouveau_statut =
     * 'client' ET valide_par NULL, fait non encore survenu) : sans ce
     * filtre, elle serait comptee comme une conversion averee. C'est LUI qui
     * doit etre utilise, jamais un where ecrit a la main.
     *
     * RG-26 (ajout) — valide_par NULL n'a CE sens-la (« demande en attente »)
     * que pour nouveau_statut = 'client' (seul write-path qui le produit
     * avant cet ajout, Core\Services\ConversionTiers::demander()). Pour
     * toute AUTRE valeur de nouveau_statut, valide_par NULL signifie
     * « bascule automatique, aucun acteur humain » (Core\Services\
     * TransitionStatutTiers::basculerAncienClient()) : un fait deja survenu,
     * jamais une demande en suspens. Un blanket whereNotNull('valide_par')
     * aurait cache cette ligne, alors qu'elle n'a rien a valider.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeValides(Builder $query): Builder
    {
        return $query->where(function (Builder $sous): void {
            $sous->whereNotNull('valide_par')->orWhere('nouveau_statut', '!=', 'client');
        });
    }
}
