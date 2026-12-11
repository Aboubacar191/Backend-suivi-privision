<?php

namespace Modules\Core\Services;

/**
 * ARCHI-L7 § conventions.structure_des_services_de_L7.core --
 * Core\Contracts\EmetteurNotification::emettre(DemandeNotification $demande).
 * Objet READONLY, sur le patron de Modules\Core\Services\Resultats\ConnexionReussie :
 * evite de faire transiter un tableau non type hors du service.
 *
 * $destinataires est une liste DEJA RESOLUE de core_utilisateur.id -- la
 * traduction d'un role en comptes (« le porteur de la piste », « les
 * responsables commerciaux de la filiale »...) est la responsabilite de
 * Core\Services\ResolutionDestinataires (ADR-L7-02), pas de ce DTO ni de
 * Core\Services\EmissionNotification : cette resolution reste HORS
 * PERIMETRE de la fondation posee ici (mission L7a), avec les 14 appelants
 * qui la solliciteront.
 *
 * $filialeId est la filiale DE L'OBJET DECLENCHEUR, jamais celle d'un
 * destinataire (conventions.nature_de_cloisonnement_de_la_table_de_L7) --
 * un dirigeant_groupe (filiale_id NULL sur son compte) peut donc bien etre
 * destinataire d'une DemandeNotification dont filialeId est renseigne.
 *
 * $canal N'EST PAS UN CHAMP DE CE DTO : la matrice de canal par type est
 * NON NEGOCIABLE (ADR-L7-02) et vit dans Core\Services\EmissionNotification,
 * pas chez l'appelant.
 */
final readonly class DemandeNotification
{
    /**
     * @param  list<int>  $destinataires  Identifiants deja resolus de core_utilisateur.
     */
    public function __construct(
        public string $type,
        public int $filialeId,
        public array $destinataires,
        public string $titre,
        public string $message,
        public ?string $objetType = null,
        public ?int $objetId = null,
    ) {}
}
