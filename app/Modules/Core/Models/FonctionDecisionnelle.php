<?php

namespace Modules\Core\Models;

use Database\Factories\Core\FonctionDecisionnelleFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Enums\NatureCloisonnement;

/**
 * ARCHI-L1 § modele_donnees « core_fonction_decisionnelle » — EF-2.2, US-17.
 * Consommee en L2 par core_contact et le spectre de decision (L3).
 */
class FonctionDecisionnelle extends Referentiel
{
    protected $table = 'core_fonction_decisionnelle';

    /**
     * Demande directe (hors maquette) — ecran 91, colonne « Code » (PCA, DG,
     * DF, DSI...). Seul des cinq referentiels a porter cette colonne propre,
     * meme patron que TypeActivite::$fillable pour compte_rdv : on redeclare
     * ici la liste complete plutot que de l'etendre, Referentiel::$fillable
     * etant une propriete (non une methode) qu'on ne peut pas composer avec
     * array_merge() sans dupliquer de toute facon son contenu.
     */
    protected $fillable = [
        'filiale_id',
        'libelle',
        'code',
        'ordre',
        'actif',
        'created_by',
        'updated_by',
    ];

    protected static function newFactory(): FonctionDecisionnelleFactory
    {
        return FonctionDecisionnelleFactory::new();
    }

    /**
     * ARCHI-L1-ADDENDUM § standards.nature_de_cloisonnement_d_un_modele,
     * ADR-L1-11 point (5) — parametrage de filiale (C L M pour
     * admin_groupe), pas du contenu commercial.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Structure;
    }

    /**
     * ARCHI-L1-ADDENDUM — ecran 91 « Parametrage de la filiale › Fonctions
     * decisionnelles » : colonne « Utilisations » de la maquette, exposee
     * cote API sous components.schemas.FonctionDecisionnelle.nb_contacts.
     * COMPTE DERIVE, JAMAIS STOCKE : source de verite =
     * core_contact.fonction_decisionnelle_id
     * (Modules\Core\Models\Contact::fonctionDecisionnelle()). Chargee via
     * withCount('contacts') par ServiceRechercheReferentiel::liste(), jamais
     * par un acces direct a cette relation depuis un controleur.
     *
     * ATTENTION FRONTIERE DE MODULE (CLAUDE.md § 1) : ce compte NE PORTE PAS
     * sur suivi_spectre_decision / suivi_spectre_piste, bien que ces tables
     * referencent elles aussi fonction_decisionnelle_id. Modules\Core ne
     * peut declarer AUCUNE relation vers Modules\Suivi\Models\SpectreDecision
     * ou SpectrePiste : core doit rester fonctionnel dans une installation
     * « Pilocom seul » ou le schema suivi n'existe pas en base. Un futur
     * lecteur ne doit PAS « corriger » ce compte vers le spectre de decision
     * sans relire cette note : ce serait une regression architecturale, pas
     * une amelioration.
     *
     * @return HasMany<Contact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class, 'fonction_decisionnelle_id');
    }
}
