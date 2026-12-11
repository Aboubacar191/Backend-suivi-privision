<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;

/**
 * API-L2 POST /tiers/{id}/contacts, PATCH /contacts/{id} — NOUVEAU en
 * mission L2c (couche HTTP), meme raison que Modules\Core\Services\ServiceEquipe
 * (mission S4c de L1) : aucun service dedie a core_contact n'avait ete
 * livre.
 *
 * API-L2 operationId=creerContact : « le tiers du chemin est la SEULE
 * source de tiers_id (...) filiale_id est deduit du tiers, jamais du
 * corps » — c'est ce service qui l'impose, la FormRequest ne connaissant
 * pas le tiers cible avant que le controleur ne le charge.
 *
 * API-L2 operationId=modifierContact : la desactivation (actif=false) est
 * REFUSEE (409 transition_statut_interdite) si ce contact est encore
 * core_tiers.contact_facturation_id d'un tiers — RG-25, « desactiver un
 * contact encore designe comme contact de facturation rendrait le dossier
 * de facturation inexploitable en silence ».
 */
class ServiceContact
{
    /**
     * @param  array<string, mixed>  $donnees
     */
    public function creer(Tiers $tiers, array $donnees, Utilisateur $auteur): Contact
    {
        // BUG-L1-03 (QA-L1, precedent S4c) — 'actif' est explicite plutot
        // que laisse au DEFAULT PostgreSQL (true) : create() ne relit pas
        // les DEFAULT, l'instance retournee rendrait actif=null dans le 201
        // sinon (API-L2 components.schemas.Contact.actif n'est pas nullable).
        return DB::transaction(fn (): Contact => Contact::query()->create([
            ...$donnees,
            'filiale_id' => $tiers->filiale_id,
            'tiers_id' => $tiers->getKey(),
            'actif' => true,
            'created_by' => $auteur->getKey(),
            'updated_by' => $auteur->getKey(),
        ]));
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    public function modifier(Contact $contact, array $donnees, Utilisateur $auteur): Contact
    {
        if (($donnees['actif'] ?? true) === false) {
            $this->verifierPasContactDeFacturation($contact);
        }

        return DB::transaction(function () use ($contact, $donnees, $auteur): Contact {
            $contact->fill($donnees);
            $contact->updated_by = $auteur->getKey();
            $contact->save();

            return $contact;
        });
    }

    /**
     * RG-25 — un contact encore reference par core_tiers.contact_facturation_id
     * ne peut pas etre desactive : le dossier de facturation du tiers
     * converti deviendrait inexploitable sans avertissement.
     */
    private function verifierPasContactDeFacturation(Contact $contact): void
    {
        $estContactDeFacturation = Tiers::query()
            ->where('contact_facturation_id', $contact->getKey())
            ->exists();

        if ($estContactDeFacturation) {
            throw new ConflitDonnees(
                'transition_statut_interdite',
                'Ce contact est le contact de facturation d\'un tiers : il ne peut pas etre desactive (RG-25).'
            );
        }
    }
}
