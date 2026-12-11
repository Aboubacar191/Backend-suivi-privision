<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ActivationModule;
use Modules\Core\Services\EmissionDevis;
use Modules\Core\Services\JournalAudit;
use Modules\Core\Services\PublicationEvenement;
use Modules\Core\Services\ServiceDevis;
use Modules\Core\Services\TransitionStatutDevis;
use Modules\Core\Services\TransitionStatutPiste;
use Modules\Core\Services\TransitionStatutTiers;
use Modules\Suivi\Models\LigneDevis as LigneDevisModele;

/**
 * ARCHI-L4 § conventions.services_imposes — Suivi\Services\VersionDevis
 * (RG-14, RG-33, ADR-L4-05). API-L4 POST /suivi/devis/{id}/version : SEULE
 * SORTIE d'un devis FIGE (valide/emis/accepte/refuse/expire). Cree un
 * NOUVEAU devis 'brouillon', version = version + 1, parent_id = source ;
 * COPIE PAR VALEURS (jamais par reference) toutes les lignes de la source ;
 * passe la source au statut 'remplace'. Le tout dans UNE transaction.
 *
 * ARCHI-L4-ADDENDUM § adr[0] ADR-L4-09 — L'EN-TETE DU DEVIS EST DESORMAIS
 * ECRIT PAR core (Modules\Core\Services\ServiceDevis::creerVersion(),
 * injecte par constructeur) : ce service N'INSERE PLUS de ligne core_devis
 * ni ne bascule lui-meme la source en 'remplace' (seuils_qualite.
 * points_d_insertion_de_core_devis = 1). Ce qui reste ICI : la garde
 * garantirVersionnable(), l'ouverture de LA transaction, et la COPIE DES
 * LIGNES (suivi_ligne_devis est une table de suivi, elle reste ecrite par
 * suivi).
 *
 * RG-30 — LA COPIE EST UNE COPIE DE VALEURS : les lignes de la nouvelle
 * version portent les designations, prix unitaires et taux de TVA DE LA
 * SOURCE, jamais ceux du catalogue d'aujourd'hui. Ce service NE LIT JAMAIS
 * suivi_article.
 *
 * RG-32 — AUCUNE ALLOCATION DE NUMERO ICI : une version n'est pas un nouveau
 * devis au regard de la sequence (ADR-L4-02 etape 2). numero reste NULL
 * jusqu'a la validation de la version, ou il heritera du numero de la
 * RACINE (Modules\Suivi\Services\NumerotationDevis, mission separee).
 */
class VersionDevis
{
    /**
     * ARCHI-L4-ADDENDUM § standards.forme_de_l_appel_inter_module —
     * injection de constructeur, jamais par facade ni resolution dynamique.
     * VALEUR PAR DEFAUT REQUISE : tests/Feature/Suivi/Services/
     * VersionDevisTest.php instancie ce service par `new VersionDevis`
     * (hors conteneur), et ce fichier de test reste inchange (ADR-L4-09).
     * Le conteneur Laravel resout normalement ServiceDevis par type-hint
     * pour tout appel passant par lui (VersionDevisController) ; la valeur
     * par defaut n'est evaluee que pour une instanciation directe.
     */
    public function __construct(
        private readonly ServiceDevis $serviceDevis = new ServiceDevis(
            new ActivationModule(new JournalAudit),
            new EmissionDevis(
                new TransitionStatutDevis,
                new TransitionStatutPiste(new PublicationEvenement, new TransitionStatutTiers),
                new PublicationEvenement,
            ),
        ),
    ) {}

    /**
     * @return Devis LA NOUVELLE VERSION (id different de $source)
     */
    public function creer(Devis $source, Utilisateur $auteur): Devis
    {
        $this->garantirVersionnable($source);

        return DB::transaction(function () use ($source, $auteur): Devis {
            $nouveau = $this->serviceDevis->creerVersion($source, $auteur);

            $lignesSource = LigneDevisModele::query()
                ->where('devis_id', $source->getKey())
                ->orderBy('ordre')
                ->orderBy('id')
                ->get();

            foreach ($lignesSource as $ligne) {
                LigneDevisModele::query()->create([
                    'filiale_id' => $nouveau->filiale_id,
                    'devis_id' => $nouveau->getKey(),
                    'article_id' => $ligne->article_id,
                    'section' => $ligne->section,
                    'designation' => $ligne->designation,
                    'quantite' => $ligne->quantite,
                    'prix_unitaire_ht' => $ligne->prix_unitaire_ht,
                    'remise_pct' => $ligne->remise_pct,
                    'taux_tva' => $ligne->taux_tva,
                    'total_ht' => $ligne->total_ht,
                    'ordre' => $ligne->ordre,
                    'created_by' => $auteur->getKey(),
                    'updated_by' => $auteur->getKey(),
                ]);
            }

            return $nouveau;
        });
    }

    /**
     * RG-33, RG-14 — DEUX CAUSES, MEME CODE 'devis_non_modifiable' (API-L4) :
     * (1) le devis source est deja 'remplace' — une version en existe deja ;
     * (2) le devis source est encore 'brouillon' ou 'en_validation' — il n'y
     * a rien a versionner puisqu'il est encore modifiable, on le corrige
     * par PUT des lignes, on ne le duplique pas.
     *
     * FIX-L4-11 — CETTE GARDE NE COUVRE PAS 'accepte'/'refuse'/'expire' (ex
     * AMB-L4-10), et ce N'EST PLUS UN TROU : la TROISIEME cause du meme code
     * 'devis_non_modifiable' est desormais rendue par Modules\Core\Services\
     * ServiceDevis::creerVersion(), qui consulte Modules\Core\Services\
     * TransitionStatutDevis (le gardien, seul et unique) avant de basculer
     * la source. Ne PAS dupliquer cette liste ici (ADR-L1-12).
     */
    private function garantirVersionnable(Devis $source): void
    {
        if ($source->statut === 'remplace') {
            throw new ConflitDonnees(
                'devis_non_modifiable',
                "Le devis #{$source->getKey()} a deja une version suivante : impossible d'en creer une seconde (RG-14)."
            );
        }

        if (in_array($source->statut, ['brouillon', 'en_validation'], true)) {
            throw new ConflitDonnees(
                'devis_non_modifiable',
                "Le devis #{$source->getKey()} est encore modifiable (statut '{$source->statut}') : il se corrige par PUT des lignes, il ne se versionne pas (RG-33)."
            );
        }
    }
}
