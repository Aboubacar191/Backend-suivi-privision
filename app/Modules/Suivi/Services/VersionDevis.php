<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\LigneDevis as LigneDevisModele;

/**
 * ARCHI-L4 § conventions.services_imposes — Suivi\Services\VersionDevis
 * (RG-14, RG-33, ADR-L4-05). API-L4 POST /suivi/devis/{id}/version : SEULE
 * SORTIE d'un devis FIGE (valide/emis/accepte/refuse/expire). Cree un
 * NOUVEAU devis 'brouillon', version = version + 1, parent_id = source ;
 * COPIE PAR VALEURS (jamais par reference) toutes les lignes de la source ;
 * passe la source au statut 'remplace'. Le tout dans UNE transaction.
 *
 * RG-30 — LA COPIE EST UNE COPIE DE VALEURS : les lignes de la nouvelle
 * version portent les designations, prix unitaires et taux de TVA DE LA
 * SOURCE, jamais ceux du catalogue d'aujourd'hui. Ce service NE LIT JAMAIS
 * suivi.article.
 *
 * RG-32 — AUCUNE ALLOCATION DE NUMERO ICI : une version n'est pas un nouveau
 * devis au regard de la sequence (ADR-L4-02 etape 2). numero reste NULL
 * jusqu'a la validation de la version, ou il heritera du numero de la
 * RACINE (Modules\Suivi\Services\NumerotationDevis, mission separee).
 */
class VersionDevis
{
    /**
     * @return Devis LA NOUVELLE VERSION (id different de $source)
     */
    public function creer(Devis $source, Utilisateur $auteur): Devis
    {
        $this->garantirVersionnable($source);

        return DB::transaction(function () use ($source, $auteur): Devis {
            $nouveau = Devis::query()->create([
                'filiale_id' => $source->filiale_id,
                'piste_id' => $source->piste_id,
                'version' => $source->version + 1,
                'parent_id' => $source->getKey(),
                'contact_destinataire_id' => $source->contact_destinataire_id,
                'statut' => 'brouillon',
                'total_ht' => $source->total_ht,
                'total_tva' => $source->total_tva,
                'total_ttc' => $source->total_ttc,
                'total_recurrent_mensuel_ht' => $source->total_recurrent_mensuel_ht,
                'duree_engagement_mois' => $source->duree_engagement_mois,
                'devise' => $source->devise,
                'remise_globale' => $source->remise_globale,
                'mode_remise' => $source->mode_remise,
                'externe' => $source->externe,
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);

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

            $source->statut = 'remplace';
            $source->updated_by = $auteur->getKey();
            $source->save();

            return $nouveau;
        });
    }

    /**
     * RG-33, RG-14 — DEUX CAUSES, MEME CODE 'devis_non_modifiable' (API-L4) :
     * (1) le devis source est deja 'remplace' — une version en existe deja ;
     * (2) le devis source est encore 'brouillon' ou 'en_validation' — il n'y
     * a rien a versionner puisqu'il est encore modifiable, on le corrige
     * par PUT des lignes, on ne le duplique pas.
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
