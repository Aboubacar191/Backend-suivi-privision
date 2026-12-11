<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Http\Requests\EcritureParametreFilialeRequest;
use Modules\Core\Http\Resources\ParametreFilialeResource;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\ParametreFiliale;

/**
 * Ecran s34 « Paramétrage de la filiale » — GET + PATCH
 * /filiales/{id}/parametres.
 *
 * AJOUTE HORS DU CONTRAT API-L1 D'ORIGINE, sous l'autorisation explicite
 * donnée à dev-frontend pour ce lot (« créer un nouvel endpoint / étendre
 * un service backend EXISTANT si la donnée existe déjà en base mais n'est
 * pas exposée ») : core_parametre_filiale est migrée depuis L4 (ADR-L6-08)
 * et lue par Modules\Core\Services\ParametresFilialeEnBase (liée dans
 * CoreServiceProvider), mais AUCUNE route HTTP ne l'exposait avant ce
 * commit. Ajouté au contrat (API-L1.json) dans le même geste — signalé au
 * tech-lead pour validation, comme toute extension de contrat.
 *
 * ECRITURE AJOUTEE le 2026-10-01 (decision utilisateur, introduction du
 * role administrateur_filiale, SUPPRIME le 14/10/2026 et REPORTE SUR
 * dg_filiale — voir FilialePolicy::gererParametres et RolesSeeder) :
 * type/module de chaque cle sont FIXES par la liste blanche
 * (docs/schema-donnees.md lignes 148-164), jamais choisis par le client —
 * ce controleur les reconstitue lui-meme, jamais depuis l'entree. UPSERT
 * PAR CLE (UNIQUE (filiale_id, cle)) : jamais d'INSERT brut qui
 * dupliquerait une ligne existante.
 *
 * EXTENSION (mission dev-backend, ecrans 95/96/97 « Parametrage ») : les
 * TREIZE cles de la liste blanche sont desormais exposees, et non plus
 * quatre — voir ParametreFilialeResource pour le detail de ce changement
 * de perimetre. BUG CORRIGE DANS LE MEME GESTE : update() ecrivait
 * `module => 'pilotage'` EN DUR pour TOUTE cle, ce qui etait faux pour les
 * neuf cles de module 'core' ou 'suivi' (une ecriture sur
 * 'delai_client_ancien_mois', par exemple, aurait pose module='pilotage'
 * en base pour une cle qui n'a jamais ete de ce module). Le module est
 * desormais DERIVE de la cle via MODULES ci-dessous, jamais une constante.
 *
 * Autorisation : lecture via FilialePolicy::view (ouverte a dg_filiale,
 * entre autres), ecriture via FilialePolicy::gererParametres (dg_filiale
 * seul, sur sa propre filiale, depuis le 14/10/2026).
 */
class ParametreFilialeController extends ControllerAbstrait
{
    /**
     * cle => type (liste blanche, docs/schema-donnees.md lignes 148-164).
     *
     * @var array<string, string>
     */
    private const TYPES = [
        'delai_modification_activite_heures' => 'entier',
        'delai_piste_dormante_jours' => 'entier',
        'delai_relance_avant_echeance_jours' => 'entier',
        'delai_client_ancien_mois' => 'entier',
        'validation_conversion_active' => 'booleen',
        'delai_compte_non_travaille_jours' => 'entier',
        'seuil_validation_devis_niveau_1' => 'montant',
        'seuil_validation_devis_niveau_2' => 'montant',
        'lignes_libres_autorisees' => 'booleen',
        'delai_score_perime_jours' => 'entier',
        'duree_comptabilisation_mois' => 'entier',
        'seuil_ecart_hypothese_pct' => 'decimal',
        'seuil_ecart_alerte_pct' => 'decimal',
    ];

    /**
     * cle => module (meme liste blanche, colonne 'module'). BUG CORRIGE :
     * cette table remplace la constante unique 'pilotage' que update()
     * appliquait a tort a toutes les cles.
     *
     * @var array<string, string>
     */
    private const MODULES = [
        'delai_modification_activite_heures' => 'core',
        'delai_piste_dormante_jours' => 'core',
        'delai_relance_avant_echeance_jours' => 'core',
        'delai_client_ancien_mois' => 'core',
        'validation_conversion_active' => 'core',
        'delai_compte_non_travaille_jours' => 'suivi',
        'seuil_validation_devis_niveau_1' => 'suivi',
        'seuil_validation_devis_niveau_2' => 'suivi',
        'lignes_libres_autorisees' => 'suivi',
        'delai_score_perime_jours' => 'pilotage',
        'duree_comptabilisation_mois' => 'pilotage',
        'seuil_ecart_hypothese_pct' => 'pilotage',
        'seuil_ecart_alerte_pct' => 'pilotage',
    ];

    public function __construct(private readonly ResolveurParametreFiliale $resolveur) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($id);

        $this->authorize('view', $filiale);

        return $this->reponse($filiale);
    }

    public function update(EcritureParametreFilialeRequest $request, int $id): JsonResponse
    {
        $filiale = Filiale::query()->findOrFail($id);

        $this->authorize('gererParametres', $filiale);

        $utilisateur = $this->utilisateurCourant($request);
        $donnees = $request->validated();

        foreach ($donnees as $cle => $valeur) {
            $type = self::TYPES[$cle];

            // BOOLEEN : (bool) cast est sans risque ici car la regle
            // Laravel 'boolean' n'accepte deja que {true, false, 1, 0,
            // '1', '0'} en entree (EcritureParametreFilialeRequest) — ces
            // six representations convertissent correctement par un simple
            // cast PHP, contrairement a (string) qui rendrait '' pour
            // false.
            $valeurTexte = $type === 'booleen'
                ? ((bool) $valeur ? '1' : '0')
                : (string) $valeur;

            ParametreFiliale::query()->updateOrCreate(
                ['filiale_id' => $filiale->getKey(), 'cle' => $cle],
                [
                    'valeur' => $valeurTexte,
                    'type' => $type,
                    'module' => self::MODULES[$cle],
                    'updated_by' => $utilisateur->getKey(),
                    'created_by' => $utilisateur->getKey(),
                ]
            );
        }

        // ResolveurParametreFiliale (Modules\Core\Services\ParametresFilialeEnBase)
        // memoise PAR INSTANCE pour la duree de la requete (ADR-L6-08) : la
        // meme instance a potentiellement deja mis en cache les anciennes
        // valeurs plus haut dans CETTE requete HTTP (improbable ici, mais le
        // service est un singleton applicatif) — $this->reponse() relit
        // volontairement la ligne EN BASE plutot que de reconstituer la
        // reponse depuis $donnees, pour rendre exactement ce qui est stocke.
        return $this->reponse($filiale);
    }

    private function reponse(Filiale $filiale): JsonResponse
    {
        $filialeId = $filiale->getKey();

        return (new ParametreFilialeResource([
            'filiale' => $filiale,
            'valeurs' => [
                'delai_modification_activite_heures' => $this->resolveur->delaiModificationActiviteHeures($filialeId),
                'delai_piste_dormante_jours' => $this->resolveur->delaiPisteDormanteJours($filialeId),
                'delai_relance_avant_echeance_jours' => $this->resolveur->delaiRelanceAvantEcheanceJours($filialeId),
                'delai_client_ancien_mois' => $this->resolveur->delaiClientAncienMois($filialeId),
                'validation_conversion_active' => $this->resolveur->validationConversionActive($filialeId),
                'delai_compte_non_travaille_jours' => $this->resolveur->delaiCompteNonTravailleJours($filialeId),
                // AUCUN FALLBACK FABRIQUE : null tel quel quand la filiale
                // n'a pas encore saisi ses seuils (RG-31, docs/schema-donnees.md
                // lignes 174-176).
                'seuil_validation_devis_niveau_1' => $this->resolveur->seuilValidationDevisNiveau1($filialeId),
                'seuil_validation_devis_niveau_2' => $this->resolveur->seuilValidationDevisNiveau2($filialeId),
                'lignes_libres_autorisees' => $this->resolveur->lignesLibresAutorisees($filialeId),
                'delai_score_perime_jours' => $this->resolveur->delaiScorePerimeJours($filialeId),
                'duree_comptabilisation_mois' => $this->resolveur->dureeComptabilisationMois($filialeId),
                'seuil_ecart_hypothese_pct' => $this->resolveur->seuilEcartHypothesePct($filialeId),
                'seuil_ecart_alerte_pct' => $this->resolveur->seuilEcartAlertePct($filialeId),
            ],
        ]))->response();
    }
}
