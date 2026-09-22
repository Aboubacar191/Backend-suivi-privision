<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\ArticleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L4 § modele_donnees « suivi.article » — docs/schema-donnees.md
 * lignes 511-515. Catalogue de la filiale (EF-11.x, RG-30, RG-31).
 *
 * Nature Commerciale, malgre les apparences d'un referentiel : elle porte
 * prix_revient et prix_plancher, c'est-a-dire la marge de la filiale. Un
 * compte admin_groupe SEUL obtient l'ensemble vide, donc zero article, donc
 * aucun acces aux prix de revient (docs/securite-droits.md ligne 118).
 *
 * prix_revient EST LA COLONNE LA PLUS SENSIBLE DU MODULE : elle n'entre dans
 * AUCUNE Resource lue par un role 'commercial' (ARCHI-L4 conventions.
 * confidentialite_du_prix_de_revient, mission separee). Meme patron que
 * mot_de_passe_hache.
 *
 * Montants en entiers FCFA, taux en decimal — cast 'string' impose, jamais
 * 'float' ni 'decimal:N' (CLAUDE.md regle 6, ADR-L4-01).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $categorie_solution_id
 * @property string $reference
 * @property string $designation
 * @property string|null $description
 * @property string $type
 * @property string $unite
 * @property int $prix_ht
 * @property string $taux_tva
 * @property int|null $prix_plancher
 * @property string|null $remise_max
 * @property int|null $prix_revient
 * @property bool $recurrent
 * @property string|null $periodicite
 * @property int|null $duree_engagement_defaut
 * @property bool $actif
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class Article extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<ArticleFactory> */
    use HasFactory;

    protected $table = 'suivi.article';

    protected $fillable = [
        'filiale_id',
        'categorie_solution_id',
        'reference',
        'designation',
        'description',
        'type',
        'unite',
        'prix_ht',
        'taux_tva',
        'prix_plancher',
        'remise_max',
        'prix_revient',
        'recurrent',
        'periodicite',
        'duree_engagement_defaut',
        'actif',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'prix_ht' => 'integer', // FCFA entier (CLAUDE.md regle 6)
            'taux_tva' => 'string', // decimal(5,2) — jamais 'float' ni 'decimal:N' (ADR-L4-01)
            'prix_plancher' => 'integer',
            'remise_max' => 'string',
            'prix_revient' => 'integer',
            'recurrent' => 'boolean',
            'duree_engagement_defaut' => 'integer',
            'actif' => 'boolean',
        ];
    }

    /**
     * ARCHI-L4 § ADR-L4-08 — Commerciale.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): ArticleFactory
    {
        return ArticleFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<CategorieSolution, $this>
     */
    public function categorieSolution(): BelongsTo
    {
        return $this->belongsTo(CategorieSolution::class, 'categorie_solution_id');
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
