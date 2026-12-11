<?php

namespace Modules\Core\Models;

use Database\Factories\Core\FilialeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ARCHI-L1 § modele_donnees « core_filiale » — EF-1.1, US-12, RG-01.
 *
 * DEROGATION MOTIVEE (contrat) : pas de filiale_id (elle EST la filiale),
 * pas de created_by/updated_by (la premiere filiale precede le premier
 * utilisateur). Le trait AppartientAFiliale ne s'y applique pas ; la
 * restriction de lecture releve de FilialePolicy (hors perimetre de ce lot).
 */
class Filiale extends Model
{
    /** @use HasFactory<FilialeFactory> */
    use HasFactory;

    protected $table = 'core_filiale';

    protected $fillable = [
        'groupe_id',
        'code',
        'raison_sociale',
        'pays',
        'ville',
        'devise',
        'rccm',
        'compte_contribuable',
        'adresse',
        'telephone',
        'email',
        'logo_path',
        'actif',
    ];

    protected function casts(): array
    {
        return [
            'actif' => 'boolean',
        ];
    }

    /**
     * Mission dev-backend (ecran admin_groupe /filiales-groupe, 15/10/2026,
     * decision utilisateur explicite, docs/decisions.md) — decoration
     * TRANSITOIRE, PAR REQUETE HTTP, posee par Modules\Core\Http\Controllers\
     * FilialeController::index() quand ?avec_statistiques_administration=1
     * est demande ET autorise (FilialePolicy::voirIndicateursGroupe).
     * PROPRIETE PHP ORDINAIRE, VOLONTAIREMENT HORS DE $attributes Eloquent :
     * un save() ulterieur sur cette instance ne l'ecrirait jamais en base
     * (core_filiale ne porte aucune colonne de ce nom), a la difference
     * d'un setAttribute() qui l'aurait exposee au prochain UPDATE. null en
     * dehors de ce chemin (store(), update(), ou tout usage du modele qui ne
     * passe pas par cette decoration).
     *
     * @var array{commerciaux: int, repartition_roles: array{dg: int, responsable: int, commercial: int}, modules: array{crm: bool, pilocom: bool}, derniere_connexion_at: ?string}|null
     */
    public ?array $statistiquesAdministration = null;

    /**
     * @return BelongsTo<Groupe, $this>
     */
    public function groupe(): BelongsTo
    {
        return $this->belongsTo(Groupe::class, 'groupe_id');
    }

    /**
     * @return HasMany<Equipe, $this>
     */
    public function equipes(): HasMany
    {
        return $this->hasMany(Equipe::class, 'filiale_id');
    }

    /**
     * @return HasMany<Utilisateur, $this>
     */
    public function utilisateurs(): HasMany
    {
        return $this->hasMany(Utilisateur::class, 'filiale_id');
    }

    protected static function newFactory(): FilialeFactory
    {
        return FilialeFactory::new();
    }

    /**
     * BUG-L1-07 (QA-L1) — ARCHI-L1 § modele_donnees « core_filiale »
     * (contrat gele) annonce ce scope explicite comme co-porteur, avec
     * FilialePolicy, de la restriction de lecture. Il n'existait pas sur ce
     * modele ; son comportement etait duplique dans
     * Modules\Core\Services\ServiceFiliale::liste(), qui l'appelle
     * desormais au lieu de repeter le whereIn().
     *
     * @return Builder<self>
     */
    public static function visiblesPar(Utilisateur $utilisateur): Builder
    {
        return self::query()->whereIn('id', $utilisateur->filialesAutorisees());
    }
}
