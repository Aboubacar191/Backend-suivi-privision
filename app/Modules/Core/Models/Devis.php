<?php

namespace Modules\Core\Models;

use Database\Factories\Core\DevisFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L2 § modele_donnees « core.devis » — docs/schema-donnees.md
 * lignes 319-329. EN-TETE SEUL en L2 : les lignes (suivi.ligne_devis) sont
 * L4 — ce modele existe et fonctionne sans elles (EF-P1.6, mode autonome
 * Pilocom).
 *
 * LES TOTAUX SONT STOCKES SUR L'EN-TETE ET FONT AUTORITE (ADR-L2-05). Qui
 * les ecrit depend du module installe : en L2 ils sont SAISIS (FormRequest,
 * mission separee) ; en L4 ils sont RECALCULES par Suivi\Services\CalculDevis.
 * Ce modele ne lit JAMAIS suivi.ligne_devis.
 *
 * AUCUNE numerotation en L2 (RG-32 et core.compteur_devis sont L4,
 * AMB-L2-05) : numero reste NULL sauf devis externe.
 *
 * SUPPRESSION PHYSIQUE INTERDITE (RG-22) : un devis sort par statut, aucun
 * SoftDeletes.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property string|null $numero
 * @property int $version
 * @property int|null $parent_id
 * @property int|null $contact_destinataire_id
 * @property Carbon|null $date_emission
 * @property Carbon|null $date_validite
 * @property Carbon|null $date_acceptation
 * @property int $total_ht
 * @property int $total_tva
 * @property int $total_ttc
 * @property int $total_recurrent_mensuel_ht
 * @property int|null $duree_engagement_mois
 * @property string $devise
 * @property string $remise_globale
 * @property string $statut
 * @property string|null $pdf_path
 * @property string|null $bon_accord_path Amendement MOA du 17/09/2026 (EF-11.15).
 *                                        NE DOIT JAMAIS SORTIR DE L'API : aucune Resource ne l'expose (voir
 *                                        DevisResource, qui rend bon_accord_url a la place).
 * @property string|null $mode_remise
 * @property bool $externe
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class Devis extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<DevisFactory> */
    use HasFactory;

    protected $table = 'core.devis';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'numero',
        'version',
        'parent_id',
        'contact_destinataire_id',
        'date_emission',
        'date_validite',
        'date_acceptation',
        'total_ht',
        'total_tva',
        'total_ttc',
        'total_recurrent_mensuel_ht',
        'duree_engagement_mois',
        'devise',
        'remise_globale',
        'statut',
        'pdf_path',
        'bon_accord_path',
        'mode_remise',
        'externe',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'date_emission' => 'date',
            'date_validite' => 'date',
            'date_acceptation' => 'date',
            'total_ht' => 'integer', // FCFA entier (CLAUDE.md regle 6)
            'total_tva' => 'integer',
            'total_ttc' => 'integer',
            'total_recurrent_mensuel_ht' => 'integer',
            'duree_engagement_mois' => 'integer',
            'remise_globale' => 'decimal:2', // pourcentage, pas un montant
            'externe' => 'boolean',
        ];
    }

    /**
     * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): DevisFactory
    {
        return DevisFactory::new();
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
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contactDestinataire(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_destinataire_id');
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
     * ARCHI-L2 § ADR-L2-02 — un devis n'a pas de porteur propre : son acces
     * se DERIVE ENTIEREMENT de sa piste (piste_id NOT NULL). Predicats du
     * MODELE, appeles depuis DevisPolicy.
     */
    public function appartientA(Utilisateur $utilisateur): bool
    {
        return $this->piste->porteur_id === $utilisateur->getKey() || $this->piste->estCoCommercial($utilisateur);
    }

    public function releveDeLequipe(?int $equipeId): bool
    {
        return $this->piste->releveDeLequipe($equipeId);
    }
}
