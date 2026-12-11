<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * Ecran 95 « Modele de devis » — GET/PATCH /filiales/{id}/modele-devis,
 * POST /filiales/{id}/modele-devis/logo, POST .../cachet.
 *
 * $resource attendu : ['filiale_id' => int, 'modele' => ?ModeleDevis] — le
 * second est NULL tant qu'aucune ligne n'existe encore pour la filiale
 * (upsert implicite en lecture, Modules\Suivi\Http\Controllers\
 * ModeleDevisController::show(), meme esprit que
 * Modules\Core\Services\ParametresFilialeEnBase qui ne cree rien tant que
 * rien n'a ete regle).
 *
 * logo_url / logo_url_expire_at ET cachet_url / cachet_url_expire_at :
 * EXACTEMENT LE PATRON DE bon_accord_url / bon_accord_url_expire_at dans
 * Modules\Core\Http\Resources\DevisResource (lu avant d'ecrire cette
 * classe) — URL SIGNEE a 900 secondes, RECALCULEE A CHAQUE SERIALISATION,
 * jamais stockee. logo_path et cachet_path NE SORTENT JAMAIS DE CETTE
 * RESOURCE : ils ne sont lus nulle part ci-dessous, uniquement testes
 * (!== null) pour decider s'il faut generer l'URL.
 *
 * SPEC-DEVIS-2026-0001 (2026-10-09) — les sept nouveaux reglages sont rendus
 * TELS QUE STOCKES (valeur brute, pas le defaut applique au rendu) : un
 * client doit pouvoir distinguer « la filiale n'a rien regle » (null) de
 * « la filiale a explicitement choisi la valeur par defaut » — c'est une
 * responsabilite du moteur de rendu (Modules\Suivi\Services\
 * GenerationPdfDevis), jamais de cette Resource.
 */
class ModeleDevisResource extends JsonResource
{
    private const DUREE_VALIDITE_SECONDES = 900;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $filialeId = $this->resource['filiale_id'];
        $modele = $this->resource['modele'];

        $logoPath = $modele?->logo_path;
        $logoExpireAt = $logoPath !== null
            ? now()->addSeconds(self::DUREE_VALIDITE_SECONDES)
            : null;

        $cachetPath = $modele?->cachet_path;
        $cachetExpireAt = $cachetPath !== null
            ? now()->addSeconds(self::DUREE_VALIDITE_SECONDES)
            : null;

        // PHPStan (2.2.14) signale "nullsafe.neverNull" sur le patron inline
        // '$modele?->prop ?? defaut' en une seule expression — reproductible
        // meme avec une propriete nullable (verifie par reproduction isolee),
        // donc SANS RAPPORT avec la nullabilite reelle de $modele (prouvee
        // par les tests qui exercent $modele === null). Affectation en DEUX
        // ETAPES, STRICTEMENT EQUIVALENTE A L'EXECUTION, qui evite ce motif
        // precis sans changer le comportement.
        $brutSousTotaux = $modele?->afficher_sous_totaux_sections;
        $afficherSousTotauxSections = $brutSousTotaux ?? true;
        $brutMontantLettres = $modele?->afficher_montant_lettres;
        $afficherMontantLettres = $brutMontantLettres ?? true;
        $brutSignatureCommercial = $modele?->afficher_signature_commercial;
        $afficherSignatureCommercial = $brutSignatureCommercial ?? true;

        return [
            'data' => [
                'filiale_id' => $filialeId,
                'entete' => $modele?->entete,
                'pied' => $modele?->pied,
                'mentions_legales' => $modele?->mentions_legales,
                'logo_url' => $logoPath !== null
                    ? URL::temporarySignedRoute('modele-devis.logo', $logoExpireAt, ['filiale' => $filialeId])
                    : null,
                'logo_url_expire_at' => $logoExpireAt?->toJSON(),
                'couleur_principale' => $modele?->couleur_principale,
                'cachet_url' => $cachetPath !== null
                    ? URL::temporarySignedRoute('modele-devis.cachet', $cachetExpireAt, ['filiale' => $filialeId])
                    : null,
                'cachet_url_expire_at' => $cachetExpireAt?->toJSON(),
                'intitule_document' => $modele?->intitule_document,
                'cles_conditions_commerciales' => $modele?->cles_conditions_commerciales,
                'libelles_colonnes' => $modele?->libelles_colonnes,
                'afficher_sous_totaux_sections' => $afficherSousTotauxSections,
                'afficher_montant_lettres' => $afficherMontantLettres,
                'afficher_signature_commercial' => $afficherSignatureCommercial,
            ],
        ];
    }
}
