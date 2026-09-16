<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Referentiel;
use Modules\Core\Models\Utilisateur;

/**
 * API-L1 PUT /referentiels/{ressource}/ordre — CA-23. « Operation
 * d'ensemble et transactionnelle : un identifiant hors de la filiale du
 * contexte fait echouer TOUTE la requete ».
 *
 * NOUVEAU en mission S4c (couche HTTP) : Modules\Core\Services\ServiceReferentiel
 * (livre, non modifie) ne porte pas d'operation d'ensemble ; son
 * commentaire dit explicitement que le reordonnancement « est un UPDATE »
 * couvert par modifier(), applique ici ELEMENT PAR ELEMENT dans UNE SEULE
 * transaction.
 */
class ServiceReordonnancementReferentiel
{
    /**
     * @param  ServiceReferentiel<Referentiel>  $service
     */
    public function __construct(private readonly ServiceReferentiel $service) {}

    /**
     * @param  list<array{0: Referentiel, 1: int}>  $paires  [ligne deja autorisee, nouvel ordre]
     */
    public function appliquer(array $paires, Utilisateur $auteur): void
    {
        DB::transaction(function () use ($paires, $auteur): void {
            foreach ($paires as [$ligne, $ordre]) {
                $this->service->modifier($ligne, ['ordre' => $ordre], $auteur);
            }
        });
    }
}
