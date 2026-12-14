<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Http\Requests\EcritureGroupePartielleRequest;
use Modules\Core\Http\Requests\EcritureLogoGroupeRequest;
use Modules\Core\Http\Resources\GroupeResource;
use Modules\Core\Models\Groupe;
use Modules\Core\Services\StockageLogoGroupe;

/**
 * Audit du 2026-12-07 (audit admin_groupe) — GET/PATCH /groupe, POST/GET
 * /groupe/logo. GroupePolicy existait deja (ARCHI-L1 § matrice_droits_L1)
 * mais n'etait reliee a AUCUNE route : l'ecran frontend « Parametres >
 * Groupe » simulait entierement la sauvegarde (HoldingSettingsService
 * renvoyait une constante en dur, jamais d'appel HTTP reel).
 *
 * Modules\Core\Models\Groupe::class docblock : « cree a l'installation,
 * avant qu'aucun utilisateur n'existe » — AUCUNE route de CREATION ici
 * (delibere, pas un oubli) : une seule ligne core_groupe existe par
 * installation (CLAUDE.md « un groupe et ses filiales »), resolue ici sans
 * parametre d'URL plutot que par un {id} — aucun utilisateur n'est
 * rattache a un groupe_id (Modules\Core\Models\Utilisateur n'en porte pas,
 * perimetre GLOBAL pour admin_groupe/dirigeant_groupe), il n'y a donc rien
 * a y faire correspondre.
 */
class GroupeController extends ControllerAbstrait
{
    public function __construct(
        private readonly StockageLogoGroupe $stockageLogo,
    ) {}

    private function resoudreGroupe(): Groupe
    {
        return Groupe::query()->orderBy('id')->firstOrFail();
    }

    public function show(): JsonResponse
    {
        $groupe = $this->resoudreGroupe();

        $this->authorize('view', $groupe);

        return (new GroupeResource($groupe))->response();
    }

    public function update(EcritureGroupePartielleRequest $request): JsonResponse
    {
        $groupe = $this->resoudreGroupe();

        $this->authorize('update', $groupe);

        $groupe->fill($request->validated());
        $groupe->save();

        return (new GroupeResource($groupe))->response();
    }

    /**
     * MEME PATRON EXACT QUE FilialeController::televerserLogo() : ECRITURE
     * DU NOUVEAU FICHIER D'ABORD (stocker() leve si l'ecriture echoue,
     * auquel cas l'ancien logo n'est jamais touche), SUPPRESSION DE
     * L'ANCIEN FICHIER APRES CONFIRMATION DE L'ECRITURE DU NOUVEAU, JAMAIS
     * AVANT.
     */
    public function televerserLogo(EcritureLogoGroupeRequest $request): JsonResponse
    {
        $groupe = $this->resoudreGroupe();

        $this->authorize('update', $groupe);

        $ancienChemin = $groupe->logo_path;

        $nouveauChemin = $this->stockageLogo->stocker($request->file('logo'), $groupe->getKey());

        if ($ancienChemin !== null) {
            $this->stockageLogo->supprimer($ancienChemin);
        }

        $groupe->logo_path = $nouveauChemin;
        $groupe->save();

        return (new GroupeResource($groupe))->response();
    }

    /**
     * Point de livraison signe, route nommee 'groupe.logo' — MEME PATRON
     * EXACT QUE FilialeController::livrerLogo() (SEC-L4-01) : 404 si groupe
     * ou logo introuvable, JAMAIS 403 pour ces deux cas (un 403
     * confirmerait l'existence d'une ressource a quelqu'un qui n'a pas le
     * droit de savoir qu'elle existe) ; 403 reste reserve a un refus
     * applicatif (GroupePolicy::view) sur une ressource qui existe bel et
     * bien.
     *
     * Incident deploiement 2026-12-14 : Storage::response() (StreamedResponse,
     * transfert chunked) traversait un octet 0x0A parasite ajoute par un
     * intermediaire du mutualise (reverse proxy anti-bot), corrompant la
     * signature PNG cote navigateur alors que Laravel produisait un flux
     * parfaitement propre (verifie par capture directe du contenu du
     * controleur). Contenu charge en memoire et renvoye par une Response
     * classique (Content-Length explicite, non chunked) : insensible a ce
     * type d'alteration de flux.
     */
    public function livrerLogo(): Response
    {
        $groupe = Groupe::query()->orderBy('id')->first();

        abort_if($groupe === null, 404);

        $this->authorize('view', $groupe);

        abort_if($groupe->logo_path === null, 404);

        abort_unless($this->stockageLogo->existe($groupe->logo_path), 404);

        $disque = Storage::disk($this->stockageLogo->nomDisque());

        return response($disque->get($groupe->logo_path), 200, [
            'Content-Type' => $disque->mimeType($groupe->logo_path) ?: 'application/octet-stream',
        ]);
    }
}
