<?php

namespace Modules\Core\Models;

use Database\Factories\Core\OrigineContactFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Enums\NatureCloisonnement;

/**
 * ARCHI-L1 § modele_donnees « core_origine_contact » — EF-2.1, US-17.
 * Cible d'une FK de core_piste (L2).
 */
class OrigineContact extends Referentiel
{
    protected $table = 'core_origine_contact';

    protected static function newFactory(): OrigineContactFactory
    {
        return OrigineContactFactory::new();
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
     * ARCHI-L1-ADDENDUM — ecran 92 « Parametrage de la filiale › Origines de
     * contact » : colonne « Utilisations » de la maquette, exposee cote API
     * sous components.schemas.OrigineContact.nb_pistes. COMPTE DERIVE,
     * JAMAIS STOCKE : source de verite = core_piste.origine_contact_id
     * (Modules\Core\Models\Piste::origineContact()) — PAS core_contact,
     * malgre le nom de la table : « origine de contact » decrit comment le
     * PROSPECT a ete approche la premiere fois (EF-2.3), c'est la PISTE qui
     * porte cette colonne. Chargee via withCount('pistes') par
     * ServiceRechercheReferentiel::liste(), jamais par un acces direct a
     * cette relation depuis un controleur. Piste est dans Modules\Core, donc
     * aucune frontiere de module a surveiller ici (contrairement a
     * FonctionDecisionnelle::contacts()).
     *
     * @return HasMany<Piste, $this>
     */
    public function pistes(): HasMany
    {
        return $this->hasMany(Piste::class, 'origine_contact_id');
    }
}
