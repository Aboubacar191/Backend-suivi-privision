<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L2 § modele_donnees « core.participant_activite » —
 * docs/schema-donnees.md lignes 311-312.
 *
 * Exactement un de contact_id / utilisateur_id est renseigne (CHECK
 * chk_participant_activite_un_seul, migration 000048) — jamais zero, jamais
 * les deux.
 *
 * filiale_id present malgre le caractere de table de liaison (regle 2 de
 * CLAUDE.md).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $activite_id
 * @property int|null $contact_id
 * @property int|null $utilisateur_id
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class ParticipantActivite extends Model
{
    use AppartientAFiliale;

    protected $table = 'core.participant_activite';

    protected $fillable = [
        'filiale_id',
        'activite_id',
        'contact_id',
        'utilisateur_id',
        'created_by',
        'updated_by',
    ];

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
     * @return BelongsTo<Activite, $this>
     */
    public function activite(): BelongsTo
    {
        return $this->belongsTo(Activite::class, 'activite_id');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'utilisateur_id');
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
