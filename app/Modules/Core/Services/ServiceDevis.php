<?php

namespace Modules\Core\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;

/**
 * API-L2 POST /devis — NOUVEAU en mission L2c (couche HTTP), meme raison que
 * Modules\Core\Services\ServiceEquipe (mission S4c de L1) : aucun service
 * dedie a la CREATION d'un en-tete de devis n'avait ete livre — seules les
 * TRANSITIONS (Modules\Core\Services\EmissionDevis,
 * Modules\Core\Services\ReponseDevis, Modules\Core\Services\TransitionStatutDevis)
 * existent, toutes appelees ici SANS ETRE REECRITES quand pertinent.
 *
 * ADR-L2-05 — « QUI ECRIT LES TOTAUX » : total_ht/total_tva/total_ttc/
 * total_recurrent_mensuel_ht/remise_globale ne sont acceptes QUE si le
 * module suivi est INACTIF pour la filiale du contexte (mode autonome
 * Pilocom, EF-P1.6). Interroge Modules\Core\Services\ActivationModule
 * (mission L1, non reecrit) : c'est un etat d'INSTALLATION (une ligne
 * core.module_filiale), pas une regle de format que la FormRequest pourrait
 * verifier sans acces a la base — la meme raison qui place RG-10
 * (date_activite_future) dans Modules\Core\Services\EnregistrementActivite
 * plutot que dans une FormRequest.
 */
class ServiceDevis
{
    private const CONTRAINTE_NUMERO_UNIQUE = 'uq_devis_numero';

    /**
     * @var list<string>
     */
    private const CHAMPS_TOTAUX = ['total_ht', 'total_tva', 'total_ttc', 'total_recurrent_mensuel_ht', 'remise_globale'];

    public function __construct(
        private readonly ActivationModule $modules,
        private readonly EmissionDevis $emission,
    ) {}

    /**
     * API-L2 POST /devis/{id}/emettre, schema EmissionDevis — RG-13, CA-35.
     * Modules\Core\Services\EmissionDevis::emettre() (livre, non reecrit)
     * pose le statut, la date par defaut (?? now()) et transitionne la
     * piste dans SA PROPRE transaction ; il ne connait ni mode_remise ni un
     * date_emission SAISI. mode_remise et une date_emission explicite sont
     * assignes sur L'INSTANCE avant l'appel : le save() interne
     * d'EmissionDevis::emettre() persiste TOUS les attributs "dirty" du
     * modele (Eloquent, pas seulement ceux que CE service a lui-meme
     * modifies), et son `??=` ne touche jamais une date_emission deja
     * posee ICI. Aucune ligne d'EmissionDevis n'est dupliquee ni reecrite.
     */
    public function emettre(Devis $devis, string $modeRemise, ?string $dateEmission, Utilisateur $auteur): Devis
    {
        $devis->mode_remise = $modeRemise;

        if ($dateEmission !== null) {
            $devis->date_emission = Carbon::parse($dateEmission);
        }

        return $this->emission->emettre($devis, $auteur);
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    public function creer(array $donnees, int $filialeId, Utilisateur $auteur): Devis
    {
        $piste = Piste::query()->findOrFail($donnees['piste_id']);

        $this->verifierTotauxAutorises($donnees, $filialeId);
        $this->verifierContactAppartientAuTiersDeLaPiste($donnees, $piste);

        return DB::transaction(function () use ($donnees, $filialeId, $auteur): Devis {
            try {
                // BUG-L1-03 (QA-L1, precedent S4c) — les colonnes a DEFAULT
                // PostgreSQL absentes de $donnees (totaux, devise,
                // remise_globale, externe quand le mode autonome ne les
                // fournit pas) sont explicitees ici : create() ne relit
                // jamais les DEFAULT, et API-L2 components.schemas.Devis
                // les declare NON nullables.
                return Devis::query()->create([
                    'total_ht' => 0,
                    'total_tva' => 0,
                    'total_ttc' => 0,
                    'total_recurrent_mensuel_ht' => 0,
                    'devise' => 'XOF',
                    'remise_globale' => '0',
                    'externe' => false,
                    ...$donnees,
                    'filiale_id' => $filialeId,
                    'version' => 1,
                    'parent_id' => null,
                    'statut' => 'brouillon',
                    'pdf_path' => null,
                    'created_by' => $auteur->getKey(),
                    'updated_by' => $auteur->getKey(),
                ]);
            } catch (QueryException $exception) {
                if ($this->estViolationIndexNumeroUnique($exception)) {
                    throw new ConflitDonnees(
                        'transition_statut_interdite',
                        'Ce numero de devis est deja utilise dans cette filiale.'
                    );
                }

                throw $exception;
            }
        });
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    private function verifierTotauxAutorises(array $donnees, int $filialeId): void
    {
        if (! $this->modules->estActif($filialeId, 'suivi')) {
            return;
        }

        $fournis = array_values(array_intersect(self::CHAMPS_TOTAUX, array_keys($donnees)));

        if ($fournis === []) {
            return;
        }

        throw new DonneeInvalideMetier(
            'totaux_calcules_par_le_module_suivi',
            'Les totaux sont recalcules par le module suivi et ne peuvent pas etre saisis (ADR-L2-05).',
            array_fill_keys($fournis, ['Ce champ est recalcule par le module suivi, il ne peut pas etre saisi.']),
        );
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    private function verifierContactAppartientAuTiersDeLaPiste(array $donnees, Piste $piste): void
    {
        $contactId = $donnees['contact_destinataire_id'] ?? null;

        if ($contactId === null) {
            return;
        }

        $appartient = Contact::query()
            ->where('id', $contactId)
            ->where('tiers_id', $piste->tiers_id)
            ->exists();

        if (! $appartient) {
            throw new DonneeInvalideMetier(
                'contact_hors_tiers',
                "Le contact destinataire n'appartient pas au tiers de cette piste.",
                ['contact_destinataire_id' => ["Le contact destinataire n'appartient pas au tiers de cette piste."]],
            );
        }
    }

    private function estViolationIndexNumeroUnique(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            && str_contains($exception->getMessage(), self::CONTRAINTE_NUMERO_UNIQUE);
    }
}
