<?php

namespace Modules\Core\Models;

use Database\Factories\Core\NotificationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L7 § ADR-L7-01, ADR-L7-06 — docs/schema-donnees.md lignes 374-426.
 * QUATORZE colonnes reelles (voir l'ecart signale dans la migration
 * database/migrations/core/2026_09_24_000054_create_core_notification_table.php,
 * pas seize comme l'annonce la prose du contrat).
 *
 * ECRITURE : Core\Services\EmissionNotification est L'UNIQUE point
 * d'insertion de cette table pour tout le projet (seuils_qualite.
 * ecrivains_de_core_notification = 1). Aucun autre code du projet
 * n'insere dans core_notification.
 *
 * CLOISONNEMENT PAR DESTINATAIRE D'ABORD, PAR FILIALE ENSUITE
 * (conventions.nature_de_cloisonnement_de_la_table_de_L7) : le discriminant
 * PRINCIPAL est destinataire_id (voir self::visiblesPar()), le trait
 * AppartientAFiliale n'agit qu'en DEFENSE EN PROFONDEUR. filiale_id porte
 * la filiale de L'OBJET DECLENCHEUR, jamais celle du destinataire -- un
 * dirigeant_groupe (filiale_id NULL sur son compte) peut donc etre
 * destinataire d'une notification dont filiale_id est renseignee.
 *
 * objet_type / objet_id SONT OPAQUES (ADR-L7-01) : AUCUNE relation morphTo
 * n'est declaree ici, et ne doit jamais l'etre -- core importerait
 * Modules\Suivi et Modules\Pilotage et casserait les installations a
 * module unique. Le client reconstruit le lien lui-meme.
 *
 * AUCUN created_by / updated_by (derogation ecrite du dictionnaire) : une
 * notification est produite par un mecanisme systeme, pas par un auteur
 * metier.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $destinataire_id
 * @property string $type
 * @property string $canal
 * @property string $titre
 * @property string $message
 * @property string|null $objet_type
 * @property int|null $objet_id
 * @property string $statut_envoi
 * @property Carbon|null $envoye_at
 * @property Carbon|null $lu_at
 */
class Notification extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<NotificationFactory> */
    use HasFactory;

    protected $table = 'core_notification';

    protected $fillable = [
        'filiale_id',
        'destinataire_id',
        'type',
        'canal',
        'titre',
        'message',
        'objet_type',
        'objet_id',
        'statut_envoi',
        'envoye_at',
        'lu_at',
    ];

    protected function casts(): array
    {
        return [
            'objet_id' => 'integer',
            'envoye_at' => 'datetime',
            'lu_at' => 'datetime',
        ];
    }

    /**
     * ARCHI-L7 § conventions.nature_de_cloisonnement_de_la_table_de_L7 --
     * Commerciale, DECLAREE EXPLICITEMENT (comme L6 l'a exige de ses six
     * tables), bien qu'elle soit deja le defaut du trait AppartientAFiliale.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): NotificationFactory
    {
        return NotificationFactory::new();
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
    public function destinataire(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'destinataire_id');
    }

    /**
     * ARCHI-L7 § conventions.nature_de_cloisonnement_de_la_table_de_L7 --
     * « Sur GET /notifications, le filtre en base est
     * where('destinataire_id', $u->id) : il est applique par le scope, la
     * Policy ne fait que confirmer sur le detail. » AUCUN role n'y deroge :
     * ni dg_filiale, ni dirigeant_groupe, ni admin_groupe ne lit les
     * notifications d'autrui -- c'est une decision de confidentialite,
     * pas un oubli (forme_imposee_des_policies_commerciales.
     * la_policy_de_notification_est_l_exception_qui_confirme). Meme
     * convention nominative que Modules\Core\Models\Utilisateur::visiblesPar().
     *
     * @return Builder<self>
     */
    public static function visiblesPar(Utilisateur $utilisateur): Builder
    {
        return self::query()->where('destinataire_id', $utilisateur->getKey());
    }
}
