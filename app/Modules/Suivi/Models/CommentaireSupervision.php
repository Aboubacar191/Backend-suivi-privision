<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\CommentaireSupervisionFactory;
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
 * Mission BACKEND-suivi (13/10/2026), Partie 2 — suivi_commentaire_supervision,
 * docs/schema-donnees.md ligne 538 (« piste_id FK, auteur_id FK, texte, date »).
 * EF-13.1 (non numerotee), RG-22 (journal append-only, AUCUNE SUPPRESSION
 * PHYSIQUE, aucune methode de modification).
 *
 * filiale_id DENORMALISE depuis core_piste (celle du COMMENTAIRE, jamais
 * celle de l'auteur dirigeant_groupe — filiale_id nullable sur son compte,
 * ADR-L1-04) : MEME CONVENTION que Modules\Suivi\Models\ActionSuivi.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property int $auteur_id
 * @property string $texte
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class CommentaireSupervision extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<CommentaireSupervisionFactory> */
    use HasFactory;

    protected $table = 'suivi_commentaire_supervision';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'auteur_id',
        'texte',
    ];

    /**
     * ARCHI-L3 § conventions.nature_de_cloisonnement_des_six_tables_de_L3 —
     * MEME NATURE que suivi_action_suivi : donnee commerciale, le defaut du
     * trait (Commerciale) est confirme explicitement plutot que suppose.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): CommentaireSupervisionFactory
    {
        return CommentaireSupervisionFactory::new();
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
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'auteur_id');
    }
}
