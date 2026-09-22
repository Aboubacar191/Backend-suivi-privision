<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\LigneDevisFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L4 § modele_donnees « suivi.ligne_devis » — docs/schema-donnees.md
 * lignes 517-521. Lignes d'un devis dont l'en-tete vit dans core.devis
 * (livre en L2).
 *
 * RG-30 EST GARANTI PAR TROIS COLONNES NOT NULL (ADR-L4-03) : designation,
 * prix_unitaire_ht et taux_tva sont COPIEES du catalogue a la creation de la
 * ligne. article_id NULLABLE = ligne libre, sans source a relire — une
 * modification ulterieure du catalogue ne peut donc jamais atteindre un
 * devis existant.
 *
 * total_ht est CALCULE ET PERSISTE par Suivi\Services\CalculDevis (RG-34,
 * mission separee), jamais saisi.
 *
 * RG-33 EST GARANTI PAR UN TRIGGER (migration 000330) : aucune ecriture des
 * que le devis parent n'est ni 'brouillon' ni 'en_validation'.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $devis_id
 * @property int|null $article_id
 * @property string|null $section
 * @property string $designation
 * @property string $quantite
 * @property int $prix_unitaire_ht
 * @property string $remise_pct
 * @property string $taux_tva
 * @property int $total_ht
 * @property int $ordre
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class LigneDevis extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<LigneDevisFactory> */
    use HasFactory;

    protected $table = 'suivi.ligne_devis';

    protected $fillable = [
        'filiale_id',
        'devis_id',
        'article_id',
        'section',
        'designation',
        'quantite',
        'prix_unitaire_ht',
        'remise_pct',
        'taux_tva',
        'total_ht',
        'ordre',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'quantite' => 'string', // decimal(10,2) — jamais 'float' ni 'decimal:N' (ADR-L4-01)
            'prix_unitaire_ht' => 'integer', // FCFA entier (CLAUDE.md regle 6)
            'remise_pct' => 'string',
            'taux_tva' => 'string',
            'total_ht' => 'integer',
            'ordre' => 'integer',
        ];
    }

    /**
     * ARCHI-L4 § ADR-L4-08 — Commerciale.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): LigneDevisFactory
    {
        return LigneDevisFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<Devis, $this>
     */
    public function devis(): BelongsTo
    {
        return $this->belongsTo(Devis::class, 'devis_id');
    }

    /**
     * @return BelongsTo<Article, $this>
     */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class, 'article_id');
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
