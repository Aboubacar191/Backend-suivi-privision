<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Filiale;
use Modules\Suivi\Http\Requests\EcritureCachetModeleDevisRequest;
use Modules\Suivi\Http\Requests\EcritureLogoModeleDevisRequest;
use Modules\Suivi\Http\Requests\EcritureModeleDevisRequest;
use Modules\Suivi\Http\Resources\ModeleDevisResource;
use Modules\Suivi\Models\ModeleDevis;
use Modules\Suivi\Services\StockageCachetFiliale;
use Modules\Suivi\Services\StockageLogoFiliale;

/**
 * Mission dev-backend (ecran 95 « Modele de devis ») — GET+PATCH
 * /filiales/{id}/modele-devis, POST /filiales/{id}/modele-devis/logo, et le
 * point de livraison signe GET /filiales/{id}/modele-devis/logo (route
 * nommee 'modele-devis.logo').
 *
 * UN SEUL MODELE PAR FILIALE (suivi_modele_devis.filiale_id UNIQUE) :
 * show() fait un UPSERT IMPLICITE EN LECTURE — si aucune ligne n'existe
 * encore, elle rend un objet a champs texte null et logo_url null, SANS
 * creer de ligne tant que rien n'est ecrit (meme esprit que
 * Modules\Core\Services\ParametresFilialeEnBase qui ne cree rien tant que
 * rien n'a ete regle).
 *
 * Autorisation : REUTILISE FilialePolicy DIRECTEMENT (consigne explicite
 * de la mission, meme patron que Modules\Core\Http\Controllers\
 * ParametreFilialeController) — AUCUNE Policy dediee a ModeleDevis n'est
 * appelee ici. Gate::policy(ModeleDevis::class, ModeleEditionPolicy::class)
 * (SuiviServiceProvider) reste enregistree mais N'EST JAMAIS CONSULTEE par
 * ce controleur : lecture via FilialePolicy::view, ecriture (update() et
 * televerserLogo()) via FilialePolicy::gererParametres.
 */
class ModeleDevisController extends ControllerAbstrait
{
    public function __construct(
        private readonly StockageLogoFiliale $stockage,
        private readonly StockageCachetFiliale $stockageCachet,
    ) {}

    public function show(int $filialeId): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($filialeId);

        $this->authorize('view', $filiale);

        return $this->reponse($filiale);
    }

    public function update(EcritureModeleDevisRequest $request, int $filialeId): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($filialeId);

        $this->authorize('gererParametres', $filiale);

        $utilisateur = $this->utilisateurCourant($request);
        $donnees = $request->validated();

        $modele = ModeleDevis::query()->where('filiale_id', $filiale->getKey())->first()
            ?? new ModeleDevis(['filiale_id' => $filiale->getKey(), 'created_by' => $utilisateur->getKey()]);

        // SPEC-DEVIS-2026-0001 — sept nouveaux reglages ajoutes a la boucle
        // d'upsert partiel, EXACTEMENT meme logique que les trois champs
        // d'origine (array_key_exists, pas isset : un champ envoye a null
        // est bien present et doit effacer la valeur precedente, sauf pour
        // les trois booleens qui ne l'acceptent jamais — deja refuse en
        // amont par EcritureModeleDevisRequest). cachet_path est ABSENT de
        // cette liste : il ne s'ecrit jamais par ce chemin (voir
        // televerserCachet()).
        foreach ([
            'entete', 'pied', 'mentions_legales',
            'couleur_principale', 'intitule_document',
            'cles_conditions_commerciales', 'libelles_colonnes',
            'afficher_sous_totaux_sections', 'afficher_montant_lettres', 'afficher_signature_commercial',
        ] as $champ) {
            if (array_key_exists($champ, $donnees)) {
                $modele->setAttribute($champ, $donnees[$champ]);
            }
        }

        $modele->updated_by = $utilisateur->getKey();
        $modele->save();

        return $this->reponse($filiale, $modele);
    }

    public function televerserLogo(EcritureLogoModeleDevisRequest $request, int $filialeId): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($filialeId);

        $this->authorize('gererParametres', $filiale);

        $utilisateur = $this->utilisateurCourant($request);

        $modele = ModeleDevis::query()->where('filiale_id', $filiale->getKey())->first()
            ?? new ModeleDevis(['filiale_id' => $filiale->getKey(), 'created_by' => $utilisateur->getKey()]);

        $ancienChemin = $modele->logo_path;

        // ECRITURE DU NOUVEAU FICHIER D'ABORD : stocker() leve si l'ecriture
        // echoue, auquel cas l'ancien logo n'est jamais touche.
        $nouveauChemin = $this->stockage->stocker($request->file('logo'), $filiale->getKey());

        // SUPPRESSION DE L'ANCIEN FICHIER APRES CONFIRMATION DE L'ECRITURE
        // DU NOUVEAU, JAMAIS AVANT : si une etape intermediaire echouait
        // entre les deux suppressions, l'ancien logo resterait visible
        // plutot que de disparaitre sans remplacement.
        if ($ancienChemin !== null) {
            $this->stockage->supprimer($ancienChemin);
        }

        $modele->logo_path = $nouveauChemin;
        $modele->updated_by = $utilisateur->getKey();
        $modele->save();

        return $this->reponse($filiale, $modele);
    }

    /**
     * SPEC-DEVIS-2026-0001 (2026-10-09) — MIROIR EXACT DE televerserLogo()
     * ci-dessus, pour le cachet numerise (suivi_modele_devis.cachet_path).
     */
    public function televerserCachet(EcritureCachetModeleDevisRequest $request, int $filialeId): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($filialeId);

        $this->authorize('gererParametres', $filiale);

        $utilisateur = $this->utilisateurCourant($request);

        $modele = ModeleDevis::query()->where('filiale_id', $filiale->getKey())->first()
            ?? new ModeleDevis(['filiale_id' => $filiale->getKey(), 'created_by' => $utilisateur->getKey()]);

        $ancienChemin = $modele->cachet_path;

        // ECRITURE DU NOUVEAU FICHIER D'ABORD : stocker() leve si l'ecriture
        // echoue, auquel cas l'ancien cachet n'est jamais touche.
        $nouveauChemin = $this->stockageCachet->stocker($request->file('cachet'), $filiale->getKey());

        // SUPPRESSION DE L'ANCIEN FICHIER APRES CONFIRMATION DE L'ECRITURE
        // DU NOUVEAU, JAMAIS AVANT : meme raison exacte que televerserLogo().
        if ($ancienChemin !== null) {
            $this->stockageCachet->supprimer($ancienChemin);
        }

        $modele->cachet_path = $nouveauChemin;
        $modele->updated_by = $utilisateur->getKey();
        $modele->save();

        return $this->reponse($filiale, $modele);
    }

    /**
     * Point de livraison signe, route nommee 'modele-devis.logo' — SERT LE
     * FICHIER via Storage::disk('local')->response(), jamais un lien direct
     * (disque prive, hors webroot). MIDDLEWARE 'auth:sanctum' PUIS 'signed'
     * (routes/api.php) : une signature invalide ou expiree est rejetee par
     * Illuminate\Routing\Middleware\ValidateSignature AVANT MEME D'ATTEINDRE
     * cette methode (donc avant toute verification de droits applicatifs) ;
     * sur le CHEMIN NOMINAL (signature valide), FilialePolicy::view
     * s'applique quand meme explicitement ci-dessous — meme discipline que
     * Modules\Core\Http\Controllers\DevisController::bonAccord/pdf
     * (SEC-L4-01), qui exige 'auth:sanctum' EN PLUS de 'signed' pour que
     * l'autorisation applicative reste possible (Auth::user() ne doit
     * jamais valoir null sur ce chemin).
     *
     * Incident deploiement 2026-12-14 (meme constat que GroupeController::
     * livrerLogo() / FilialeController::livrerLogo()) : Storage::response()
     * (StreamedResponse, chunked) traversait un octet parasite ajoute par un
     * intermediaire du mutualise, corrompant la signature PNG cote
     * navigateur. Contenu charge en memoire et renvoye par une Response
     * classique (Content-Length explicite, non chunked) : insensible a ce
     * type d'alteration de flux.
     */
    public function livrerLogo(int $filialeId): Response
    {
        $filiale = Filiale::query()->find($filialeId);

        abort_if($filiale === null, 404);

        $this->authorize('view', $filiale);

        $modele = ModeleDevis::query()->where('filiale_id', $filiale->getKey())->first();

        abort_if($modele === null || $modele->logo_path === null, 404);

        abort_unless($this->stockage->existe($modele->logo_path), 404);

        $disque = Storage::disk($this->stockage->nomDisque());

        return response($disque->get($modele->logo_path), 200, [
            'Content-Type' => $disque->mimeType($modele->logo_path) ?: 'application/octet-stream',
        ]);
    }

    /**
     * SPEC-DEVIS-2026-0001 (2026-10-09) — MIROIR EXACT DE livrerLogo()
     * ci-dessus, route nommee 'modele-devis.cachet'. Memes garanties : URL
     * signee (auth:sanctum PUIS signed, SEC-L4-01), FilialePolicy::view
     * appelee explicitement sur le chemin nominal (une signature invalide
     * ou expiree est rejetee avant d'atteindre cette methode).
     *
     * Meme correctif deploiement 2026-12-14 que livrerLogo() ci-dessus.
     */
    public function livrerCachet(int $filialeId): Response
    {
        $filiale = Filiale::query()->find($filialeId);

        abort_if($filiale === null, 404);

        $this->authorize('view', $filiale);

        $modele = ModeleDevis::query()->where('filiale_id', $filiale->getKey())->first();

        abort_if($modele === null || $modele->cachet_path === null, 404);

        abort_unless($this->stockageCachet->existe($modele->cachet_path), 404);

        $disque = Storage::disk($this->stockageCachet->nomDisque());

        return response($disque->get($modele->cachet_path), 200, [
            'Content-Type' => $disque->mimeType($modele->cachet_path) ?: 'application/octet-stream',
        ]);
    }

    private function reponse(Filiale $filiale, ?ModeleDevis $modele = null): JsonResponse
    {
        $modele ??= ModeleDevis::query()->where('filiale_id', $filiale->getKey())->first();

        return (new ModeleDevisResource([
            'filiale_id' => $filiale->getKey(),
            'modele' => $modele,
        ]))->response();
    }
}
