<?php

namespace Modules\Suivi\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\HistoriqueStatutTiers;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DeviseDeConsolidation;
use Modules\Core\Services\IndicateursCommerciaux;
use Modules\Core\Services\PerimetreDeConsolidation;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\AffectationCompte;

/**
 * ARCHI-L7 § structure_des_services_de_L7 (suivi), EF-12.3.
 *
 * SEULE METHODE LIVREE PAR CETTE MISSION : groupe(), pour
 * GET /suivi/tableaux-de-bord/groupe (ARCHI-L7-ADDENDUM, ADR-L7-11).
 * commercial() et equipe() (EF-12.1, EF-12.2) sont HORS PERIMETRE.
 *
 * CHAQUE AGREGAT PORTE UN whereIn('filiale_id', $perimetreEffectif)
 * EXPLICITE EN PLUS du Global Scope (ADR-L7-11 decision (5)) : core_filiale
 * est de nature ::Structure (Global Scope -> filialesAutorisees()), qui vaut
 * TOUTES les filiales du groupe pour un compte cumulant admin_groupe et
 * dirigeant_groupe — sans le whereIn explicite, une ligne « par filiale »
 * deborderait du perimetre de supervision (ADR-L1-11).
 *
 * NOMBRE DE REQUETES CONSTANT, QUEL QUE SOIT LE NOMBRE DE FILIALES DU
 * PERIMETRE (ET-P03 plafonne a 10) : chaque grandeur est UNE requete groupee
 * (GROUP BY filiale_id), jamais une requete par filiale.
 */
final class TableauDeBord
{
    /**
     * ARB-L7-12 — borne de mes_pistes_recentes, IDENTIQUE au nombre de
     * lignes de la maquette « Mon tableau de bord » (4-5 lignes). BORNE PAR
     * CONSTRUCTION, comme pistes_par_statut : paginer cet ensemble n'aurait
     * aucun sens pour une mini-liste de tableau de bord.
     *
     * ADDENDUM (mission BACKEND-suivi, ecart maquette « Tableau de bord de
     * l'equipe » identifie le 12/10/2026) : LA MEME BORNE EST REUTILISEE,
     * SANS TROISIEME CONSTANTE, pour pistes_dormantes.liste,
     * comptes_non_travailles_liste et conversions_en_attente — ce sont trois
     * AUTRES mini-listes de tableau de bord au sens de ce commentaire, pas
     * une nouvelle notion a nommer.
     */
    private const NOMBRE_PISTES_RECENTES = 5;

    /**
     * ADDENDUM (mission BI commercial, 14/10/2026, decision utilisateur
     * explicite, documentee docs/decisions.md) — borne de recherche de
     * regulariteSemaines() : AU PLUS 52 SEMAINES EN ARRIERE, pour eviter un
     * scan illimite sur un commercial ancien. Un commercial regulier depuis
     * plus d'un an rend 52, jamais davantage.
     */
    private const BORNE_SEMAINES_REGULARITE = 52;

    /**
     * ADDENDUM (ecran « Fiche commerciale », champ 'frequence_hebdomadaire',
     * decision utilisateur explicite, 14/10/2026, documentee
     * docs/decisions.md) — nombre de semaines ISO 8601 AFFICHEES par le
     * graphique « Frequence d'activite par semaine » (la semaine courante
     * INCLUSE), DU PLUS ANCIEN AU PLUS RECENT.
     */
    private const NOMBRE_SEMAINES_FREQUENCE_HEBDOMADAIRE = 10;

    /**
     * MEME ADDENDUM — fenetre TAMPON, en semaines, interrogee EN PLUS DES
     * self::NOMBRE_SEMAINES_FREQUENCE_HEBDOMADAIRE semaines affichees, pour
     * que la toute PREMIERE semaine affichee dispose EGALEMENT d'une
     * moyenne_glissante_4_semaines calculee sur de VRAIES donnees anterieures
     * (jamais null, jamais une donnee synthetique) : MEME DEFINITION DE
     * MOYENNE QUE evolutionActivitesHebdomadaire()/tendanceDepuis() ci-
     * dessous (moyenne des QUATRE semaines civiles PRECEDANT celle affichee),
     * GENERALISEE a chacun des self::NOMBRE_SEMAINES_FREQUENCE_HEBDOMADAIRE
     * points plutot qu'a la seule semaine courante.
     */
    private const NOMBRE_SEMAINES_TAMPON_MOYENNE = 4;

    public function __construct(
        private readonly PerimetreDeConsolidation $perimetreDeConsolidation,
        private readonly DeviseDeConsolidation $deviseDeConsolidation,
        private readonly IndicateursCommerciaux $indicateursCommerciaux,
        private readonly CouvertureDecisionnelle $couvertureDecisionnelle,
        private readonly ResolveurParametreFiliale $parametres,
        private readonly ChargePortefeuille $chargePortefeuille,
    ) {}

    /**
     * API-L7 operationId=tableauDeBordCommercialSuivi (EF-12.1). SOURCES
     * FERMEES : core_piste ET core_affectation_piste (pistes par statut),
     * suivi_action_suivi (les trois compteurs d'actions), core_activite
     * (activites de la semaine), core_devis (devis en cours). AUCUNE SOURCE
     * DE pilotage (ADR-L7-05).
     *
     * ADDENDUM (ARB-L7-11, ARB-L7-12) : comptes_non_travailles RAPPELLE
     * Modules\Suivi\Services\ChargePortefeuille (suivi_affectation_compte,
     * RG-28) et mes_pistes_recentes AJOUTE core_tiers A LA LISTE DES
     * SOURCES, tous deux STRICTEMENT SUR LE COMMERCIAL SUJET $sujet, jamais
     * sur un ensemble de pairs.
     *
     * @param  array{du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    public function commercial(Utilisateur $sujet, Filiale $filiale, array $filtres): array
    {
        $jourDeReference = Carbon::now();
        $lundi = $jourDeReference->copy()->startOfWeek(Carbon::MONDAY);
        $dimanche = $jourDeReference->copy()->startOfWeek(Carbon::MONDAY)->addDays(6)->endOfDay();

        $pistesParStatut = $this->pistesParStatutPourCommercial($sujet, $filiale, $filtres);
        $pistesTotal = array_sum(array_column($pistesParStatut, 'nombre'));

        $actions = $this->compteursActions($sujet, $filiale, $jourDeReference, $lundi, $dimanche);
        $activitesDeLaSemaine = $this->activitesDeLaSemaine($sujet, $filiale, $lundi, $dimanche, $filtres['type_activite_id']);
        $montantDevisEnCours = $this->montantDevisEnCoursPourCommercial($sujet, $filiale, $filtres);
        $comptesNonTravailles = $this->comptesNonTravaillesPourCommercial($sujet);
        $mesPistesRecentes = $this->mesPistesRecentes($sujet, $filiale);

        return [
            'commercial' => ['id' => $sujet->getKey(), 'nom' => $sujet->nom, 'prenom' => $sujet->prenom],
            'filiale' => $this->filialeResume($filiale),
            'periode' => [
                'du' => $filtres['du'],
                'au' => $filtres['au'],
                'jour_de_reference' => $jourDeReference->toDateString(),
            ],
            'pistes_par_statut' => $pistesParStatut,
            'pistes_total' => $pistesTotal,
            'actions' => $actions,
            'activites_de_la_semaine' => $activitesDeLaSemaine,
            'montant_devis_en_cours' => $montantDevisEnCours,
            'comptes_non_travailles' => $comptesNonTravailles,
            'mes_pistes_recentes' => $mesPistesRecentes,
        ];
    }

    /**
     * ADDENDUM (mission BI commercial, 14/10/2026, decision utilisateur
     * explicite — PAS une maquette) : API-L7 operationId=
     * frequenceActivitesCommercialSuivi, GET /suivi/tableaux-de-bord/
     * commercial/frequence-activites. Frequence d'activites d'UN commercial,
     * JOUR PAR JOUR, sur la SEMAINE ou le MOIS EN COURS (jamais une periode
     * choisie par dates libres : $periode vaut 'semaine' ou 'mois', toujours
     * resolue par rapport a Carbon::now()). COEXISTE AVEC
     * activitesDeLaSemaine() (EF-12.1, UN SEUL entier) SANS LE REMPLACER.
     *
     * 'semaine' : du lundi courant (startOfWeek(Carbon::MONDAY)) au dimanche
     * courant inclus — MEME CONVENTION que commercial() ci-dessus. 'mois' :
     * du premier au dernier jour du mois civil courant.
     *
     * UNE SEULE REQUETE GROUPEE (core_activite JOIN core_type_activite,
     * auteur_id = $sujet->getKey(), date_heure dans la fenetre), groupee par
     * jour civil (date(date_heure)) ET type_activite_id/libelle — AUCUN
     * whereIn('filiale_id', ...) EXPLICITE ICI : core_activite est de nature
     * Commerciale (Modules\Core\Models\Concerns\AppartientAFiliale), son
     * Global Scope restreint deja la lecture a perimetreCommercial() de
     * L'APPELANT AUTHENTIFIE (Auth::user(), pas $sujet) — exactement
     * l'ensemble que TableauDeBordPolicy::voirCommercial() vient de verifier
     * comme contenant la filiale de $sujet, qu'il s'agisse de l'appelant
     * lui-meme (role 'commercial') ou d'un sujet encadre (equipe, filiale, ou
     * perimetre de supervision pour dirigeant_groupe). Ajouter un whereIn
     * supplementaire sur une Filiale de CONTEXTE unique serait FAUX ici : un
     * dirigeant_groupe peut consulter un sujet d'une filiale differente de
     * celle de son X-Filiale-Id, le Global Scope est la SEULE borne correcte.
     *
     * ZERO-REMPLISSAGE EN PHP (meme discipline que Modules\Core\Services\
     * IndicateursCommerciaux::evolutionMensuelle()) : CHAQUE JOUR DE LA
     * PERIODE est present dans 'jours', meme sans aucune activite (total=0,
     * par_type=[]) — jamais un jour absent.
     *
     * @return array<string, mixed>
     */
    public function frequenceActivites(Utilisateur $sujet, string $periode): array
    {
        $jourDeReference = Carbon::now();

        if ($periode === 'semaine') {
            $debut = $jourDeReference->copy()->startOfWeek(Carbon::MONDAY);
            $fin = $jourDeReference->copy()->startOfWeek(Carbon::MONDAY)->addDays(6)->endOfDay();
        } else {
            $debut = $jourDeReference->copy()->startOfMonth();
            $fin = $jourDeReference->copy()->endOfMonth();
        }

        $lignes = Activite::query()
            ->where('core_activite.auteur_id', $sujet->getKey())
            ->whereBetween('core_activite.date_heure', [$debut, $fin])
            ->join('core_type_activite', 'core_type_activite.id', '=', 'core_activite.type_activite_id')
            ->selectRaw('date(core_activite.date_heure) as jour, core_activite.type_activite_id, core_type_activite.libelle, count(*) as nombre')
            ->groupBy('jour', 'core_activite.type_activite_id', 'core_type_activite.libelle')
            ->toBase()
            ->get();

        $parJour = $lignes->groupBy(fn ($ligne): string => Carbon::parse($ligne->jour)->toDateString());

        $jours = [];
        $totalPeriode = 0;
        $parTypePeriode = [];

        $curseur = $debut->copy()->startOfDay();
        $dernierJour = $fin->copy()->startOfDay();

        while ($curseur->lte($dernierJour)) {
            $dateDuJour = $curseur->toDateString();
            $lignesDuJour = $parJour->get($dateDuJour, collect());

            $parType = [];

            foreach ($lignesDuJour as $ligne) {
                $typeId = (int) $ligne->type_activite_id;
                $nombre = (int) $ligne->nombre;

                $parType[] = ['type_activite' => ['id' => $typeId, 'libelle' => $ligne->libelle], 'nombre' => $nombre];

                if (! isset($parTypePeriode[$typeId])) {
                    $parTypePeriode[$typeId] = ['type_activite' => ['id' => $typeId, 'libelle' => $ligne->libelle], 'nombre' => 0];
                }

                $parTypePeriode[$typeId]['nombre'] += $nombre;
            }

            $totalDuJour = (int) $lignesDuJour->sum('nombre');

            $jours[] = ['date' => $dateDuJour, 'total' => $totalDuJour, 'par_type' => $parType];
            $totalPeriode += $totalDuJour;

            $curseur->addDay();
        }

        ksort($parTypePeriode);

        return [
            'commercial' => ['id' => $sujet->getKey(), 'nom' => $sujet->nom, 'prenom' => $sujet->prenom],
            'periode' => ['type' => $periode, 'du' => $debut->toDateString(), 'au' => $fin->toDateString()],
            'jours' => $jours,
            'total_periode' => $totalPeriode,
            'par_type_periode' => array_values($parTypePeriode),
        ];
    }

    /**
     * ADDENDUM (mission BI commercial, 14/10/2026, decision utilisateur
     * explicite — capture d'ecran precise a reproduire, PAS une maquette
     * generique) — API-L7 operationId=ficheCommercialeSuivi, GET /suivi/
     * tableaux-de-bord/commercial/fiche. MEME RESOLUTION DE SUJET ET MEME
     * POLICY QUE commercial()/frequenceActivites() CI-DESSUS (ARB-L7-09,
     * TableauDeBordPolicy::voirCommercial(), REUTILISEE SANS SECONDE
     * DEFINITION, cote controleur).
     *
     * REUTILISATION MAXIMALE, AUCUN CALCUL N'EST RECALCULE DEUX FOIS :
     * - comptes_actifs ET kpis.actions_en_retard viennent d'UNE SEULE
     *   invocation de ChargePortefeuille::pourCommerciaux([sujet->id])
     *   (chargePourCommercial() ci-dessous), MEME DOCTRINE QU'ARB-L7-11 ;
     * - pistes_actives derive de LA MEME requete groupee que pistes_par_statut
     *   de commercial() (pistesParStatutPourCommercial(), REUTILISEE TELLE
     *   QUELLE, filtres vides) ;
     * - pistes_en_cours EST mesPistesRecentes() (ARB-L7-12), appele TEL QUEL ;
     * - couverture_decisionnelle_30j ET la ligne d'evolution « couverture
     *   decisionnelle » REUTILISENT Modules\Suivi\Services\
     *   CouvertureDecisionnelle::pourPistes(), ETENDUE d'un second parametre
     *   optionnel $dateLimiteActivite (voir son docblock) ;
     * - kpis.taux_transformation_30j ET les trois colonnes « Taux de
     *   transformation »/« Delai 1er contact -> offre »/« Remise moyenne
     *   consentie » de evolution_30_jours REUTILISENT Modules\Core\Services\
     *   IndicateursCommerciaux::calculer()/parPorteur(), DEJA LIVRES,
     *   JAMAIS REECRITS ;
     * - transformation_6_mois ET devis_emis_par_mois REUTILISENT
     *   IndicateursCommerciaux::evolutionMensuelle(), ETENDUE D'UN TROISIEME
     *   CHAMP ADDITIF devis_emis_montant (voir son docblock) — le taux de
     *   transformation mensuel est une PURE DERIVATION des deux compteurs
     *   DEJA RENDUS (IndicateursCommerciaux::tauxDepuisCompteurs(), relais
     *   etroit de la formule privee indicateurTaux(), AUCUN second calcul).
     *
     * regularite_semaines ET tendance SONT DES DECISIONS DE CETTE MISSION,
     * AUCUNE RG NE LES NOMME : documentees dans docs/decisions.md,
     * 14/10/2026. tendance ET kpis.activites_semaine PARTAGENT LA MEME
     * AGREGATION (evolutionActivitesHebdomadaire() ci-dessous, DEUX COUNT()
     * sur core_activite) : AUCUN DES DEUX N'EST RECALCULE SEPAREMENT.
     *
     * ADDENDUM (ecart ecran « Fiche commerciale », graphique « Frequence
     * d'activite par semaine », decision utilisateur explicite, 14/10/2026,
     * documentee docs/decisions.md) — frequence_hebdomadaire EST UN CHAMP
     * ADDITIF DISTINCT de frequenceActivites() (jour par jour, semaine OU
     * mois EN COURS) : ICI, DIX SEMAINES CIVILES ISO 8601 GLISSANTES
     * (semaine courante incluse), BARRES PAR TYPE D'ACTIVITE PLUS UNE
     * MOYENNE GLISSANTE SUR QUATRE SEMAINES PAR POINT (frequenceHebdomadaire()
     * ci-dessous, UNE SEULE REQUETE GROUPEE PAR SEMAINE ET PAR TYPE SUR UNE
     * FENETRE DE self::NOMBRE_SEMAINES_FREQUENCE_HEBDOMADAIRE +
     * self::NOMBRE_SEMAINES_TAMPON_MOYENNE SEMAINES, jamais une requete par
     * semaine). CETTE REQUETE N'EST PAS FUSIONNEE DE FORCE AVEC
     * regulariteSemaines() (fenetre de 52 semaines, AUCUNE ventilation par
     * type) NI AVEC evolutionActivitesHebdomadaire() (DEUX COUNT() simples,
     * AUCUN GROUP BY) : leurs fenetres et leurs formes de resultat divergent
     * trop pour qu'une fusion reste lisible — TROIS REQUETES DISTINCTES,
     * CHACUNE CORRECTEMENT DIMENSIONNEE POUR SON USAGE, PLUTOT QU'UNE FUSION
     * ARTIFICIELLE.
     *
     * NOMBRE DE REQUETES BORNE ET INDEPENDANT DU VOLUME DE DONNEES DU
     * COMMERCIAL : chaque grandeur est un agregat sur CE SEUL commercial
     * (jamais une boucle sur un ensemble de pairs, jamais une requete par
     * mois/semaine — regularite_semaines, frequence_hebdomadaire et les
     * series mensuelles restent UNE requete groupee chacune).
     *
     * ADDENDUM D1 (audit du 2026-12-06, docs decisions d'architecture
     * partagee) — $filtres (du/au) EST ADDITIF ET OPTIONNEL : par defaut
     * (['du' => null, 'au' => null], valeur par defaut du parametre),
     * TOUT LE RESTE DE CETTE METHODE EST INCHANGE AU BIT PRES, fenetre de
     * 30 jours glissants historique comprise (AUCUNE rupture de
     * compatibilite). Quand $filtres est fourni, SEUL LE NOUVEAU CHAMP
     * racine 'devis_emis' (forme {nombre, montant_total_ht}, MEME FORME que
     * equipe()/classementCommerciaux()) l'utilise, via
     * IndicateursCommerciaux::devisEmisAgregat() — DEJA LE POINT DE CALCUL
     * PARTAGE, AUCUNE REQUETE REECRITE. Objectif : permettre un test de
     * reconciliation cross-grain (meme fenetre explicite, meme commercial,
     * meme valeur devis_emis entre fiche()/equipe()/classement-
     * commerciaux()) — voir tests/Feature/Suivi/DevisEmisReconciliationTest.php.
     *
     * @param  array{du: string|null, au: string|null}  $filtres
     * @return array<string, mixed>
     */
    public function ficheCommerciale(Utilisateur $sujet, Filiale $filiale, array $filtres = ['du' => null, 'au' => null]): array
    {
        $jourDeReference = Carbon::now();

        $enTete = $this->equipeEtResponsable($sujet);
        $charge = $this->chargePourCommercial($sujet);
        $pistesParStatut = $this->pistesParStatutPourCommercial($sujet, $filiale, [
            'du' => null, 'au' => null, 'type_activite_id' => null, 'categorie_solution_id' => null,
        ]);

        $regulariteSemaines = $this->regulariteSemaines($sujet, $filiale, $jourDeReference);
        $evolutionHebdomadaire = $this->evolutionActivitesHebdomadaire($sujet, $filiale, $jourDeReference);
        $frequenceHebdomadaire = $this->frequenceHebdomadaire($sujet, $filiale, $jourDeReference);

        $fenetreCourante = [
            'du' => $jourDeReference->copy()->subDays(29)->toDateString(),
            'au' => $jourDeReference->toDateString(),
        ];
        $fenetrePrecedente = [
            'du' => $jourDeReference->copy()->subDays(59)->toDateString(),
            'au' => $jourDeReference->copy()->subDays(30)->toDateString(),
        ];
        $filtresCourante = ['equipe_id' => null, 'commercial_id' => $sujet->getKey(), 'du' => $fenetreCourante['du'], 'au' => $fenetreCourante['au']];
        $filtresPrecedente = ['equipe_id' => null, 'commercial_id' => $sujet->getKey(), 'du' => $fenetrePrecedente['du'], 'au' => $fenetrePrecedente['au']];

        $devisCourant = $this->indicateursCommerciaux->devisEmisAgregat([$filiale->getKey()], $filtresCourante);
        $devisPrecedent = $this->indicateursCommerciaux->devisEmisAgregat([$filiale->getKey()], $filtresPrecedente);
        $devisEmisEvolution = $this->evolutionComparee($devisCourant['montant_total_ht'], $devisPrecedent['montant_total_ht']);

        // D1 — champ racine ADDITIF, voir docblock ci-dessus. $filtres['du']/
        // ['au'] NULS (defaut) -> MEME fenetre que $devisCourant ci-dessus
        // (30j glissants), AUCUN second calcul : on reutilise $devisCourant
        // tel quel plutot que de rappeler devisEmisAgregat() une seconde
        // fois avec une fenetre identique.
        $devisEmisExplicite = ($filtres['du'] === null && $filtres['au'] === null)
            ? $devisCourant
            : $this->indicateursCommerciaux->devisEmisAgregat([$filiale->getKey()], [
                'equipe_id' => null,
                'commercial_id' => $sujet->getKey(),
                'du' => $filtres['du'],
                'au' => $filtres['au'],
            ]);

        $activitesEnregistrees = $this->evolutionComparee(
            $this->compterActivitesFenetre($sujet, $filiale, $fenetreCourante['du'], $fenetreCourante['au'], false),
            $this->compterActivitesFenetre($sujet, $filiale, $fenetrePrecedente['du'], $fenetrePrecedente['au'], false),
        );
        $visitesDemonstrations = $this->evolutionComparee(
            $this->compterActivitesFenetre($sujet, $filiale, $fenetreCourante['du'], $fenetreCourante['au'], true),
            $this->compterActivitesFenetre($sujet, $filiale, $fenetrePrecedente['du'], $fenetrePrecedente['au'], true),
        );

        $parPorteurCourante = $this->indicateursCommerciaux->parPorteur([$filiale->getKey()], $filtresCourante, [$sujet->getKey()]);
        $parPorteurPrecedente = $this->indicateursCommerciaux->parPorteur([$filiale->getKey()], $filtresPrecedente, [$sujet->getKey()]);
        $tauxCourant = $parPorteurCourante[$sujet->getKey()]['taux_transformation'];
        $tauxPrecedent = $parPorteurPrecedente[$sujet->getKey()]['taux_transformation'];
        $delaiCourant = $parPorteurCourante[$sujet->getKey()]['delai_moyen_premier_contact_offre_jours'];
        $delaiPrecedent = $parPorteurPrecedente[$sujet->getKey()]['delai_moyen_premier_contact_offre_jours'];
        $remiseCourant = $parPorteurCourante[$sujet->getKey()]['remise_moyenne_consentie_taux'];
        $remisePrecedent = $parPorteurPrecedente[$sujet->getKey()]['remise_moyenne_consentie_taux'];

        $tauxFilialeMoyenne = $this->indicateursCommerciaux->calculer([$filiale->getKey()], [
            'equipe_id' => null, 'commercial_id' => null, 'du' => $fenetreCourante['du'], 'au' => $fenetreCourante['au'],
        ])['taux_transformation'];

        $couvertureInstant = $this->couverturePourCommercial($sujet, $filiale, null);
        $couvertureFinPrecedente = $this->couverturePourCommercial($sujet, $filiale, $jourDeReference->copy()->subDays(30));

        $serieMensuelle = $this->indicateursCommerciaux->evolutionMensuelle([$filiale->getKey()], [
            'equipe_id' => null, 'commercial_id' => $sujet->getKey(), 'du' => null, 'au' => null,
        ], 6);

        return [
            'commercial' => ['id' => $sujet->getKey(), 'nom' => $sujet->nom, 'prenom' => $sujet->prenom],
            'equipe' => $enTete['equipe'],
            'filiale' => $this->filialeResume($filiale),
            'responsable' => $enTete['responsable'],
            'comptes_actifs' => $charge['comptes_actifs'],
            'pistes_actives' => $this->pistesActives($pistesParStatut),
            // D1 — voir docblock de cette methode : MEME FORME que
            // equipe()/classementCommerciaux(), fenetre explicite si
            // fournie sinon 30j glissants (compatibilite).
            'devis_emis' => $devisEmisExplicite,
            'regularite_semaines' => $regulariteSemaines,
            'tendance' => $evolutionHebdomadaire['tendance'],
            'frequence_hebdomadaire' => $frequenceHebdomadaire,
            'kpis' => [
                'activites_semaine' => $evolutionHebdomadaire['kpi'],
                'devis_emis_30j' => $devisEmisEvolution,
                'taux_transformation_30j' => ['commercial' => $tauxCourant, 'moyenne_filiale' => $tauxFilialeMoyenne],
                'actions_en_retard' => ['nombre' => $charge['actions_en_retard']],
                'couverture_decisionnelle_30j' => $couvertureInstant,
            ],
            'evolution_30_jours' => [
                'activites_enregistrees' => $activitesEnregistrees,
                'visites_demonstrations' => $visitesDemonstrations,
                'devis_emis' => $devisEmisEvolution,
                'taux_transformation' => [
                    'periode_courante' => $tauxCourant,
                    'periode_precedente' => $tauxPrecedent,
                    'evolution_points' => $this->evolutionPoints($tauxCourant, $tauxPrecedent),
                ],
                'delai_premier_contact_offre' => [
                    'periode_courante' => $delaiCourant,
                    'periode_precedente' => $delaiPrecedent,
                    'evolution_jours' => $this->evolutionJours($delaiCourant, $delaiPrecedent),
                ],
                'remise_moyenne_consentie' => [
                    'periode_courante' => $remiseCourant,
                    'periode_precedente' => $remisePrecedent,
                    'evolution_points' => $this->evolutionPoints($remiseCourant, $remisePrecedent),
                ],
                'couverture_decisionnelle' => [
                    'periode_courante' => $couvertureInstant,
                    'periode_precedente' => $couvertureFinPrecedente,
                    'evolution_points' => $this->evolutionPoints($couvertureInstant, $couvertureFinPrecedente),
                ],
            ],
            'transformation_6_mois' => array_map(fn (array $mois): array => [
                'mois' => $mois['mois'],
                'taux_transformation' => $this->indicateursCommerciaux->tauxDepuisCompteurs($mois['devis_acceptes'], $mois['devis_emis']),
            ], $serieMensuelle),
            'devis_emis_par_mois' => array_map(fn (array $mois): array => [
                'mois' => $mois['mois'],
                'nombre' => $mois['devis_emis'],
                'montant_total_ht' => $mois['devis_emis_montant'],
            ], $serieMensuelle),
            'dernieres_activites' => $this->dernieresActivites($sujet, $filiale),
            'pistes_en_cours' => $this->mesPistesRecentes($sujet, $filiale),
        ];
    }

    /**
     * @return array{equipe: array{id: int, libelle: string}|null, responsable: array{id: int, nom: string, prenom: string}|null}
     */
    private function equipeEtResponsable(Utilisateur $sujet): array
    {
        if ($sujet->equipe_id === null) {
            return ['equipe' => null, 'responsable' => null];
        }

        $equipe = Equipe::query()->find($sujet->equipe_id);

        if ($equipe === null) {
            return ['equipe' => null, 'responsable' => null];
        }

        $responsable = Utilisateur::query()
            ->where('equipe_id', $equipe->getKey())
            ->whereHas('roles', fn ($requete) => $requete->where('name', 'responsable_commercial'))
            ->orderBy('id')
            ->first(['id', 'nom', 'prenom']);

        return [
            'equipe' => ['id' => $equipe->getKey(), 'libelle' => $equipe->libelle],
            'responsable' => $responsable === null ? null : ['id' => $responsable->getKey(), 'nom' => $responsable->nom, 'prenom' => $responsable->prenom],
        ];
    }

    /**
     * ARB-L7-11 — MEME INVOCATION UNIQUE de ChargePortefeuille::
     * pourCommerciaux([sujet->id]) QUE comptesNonTravaillesPourCommercial()
     * (reutilisee pour commercial()) : cette methode en lit comptes_actifs
     * ET actions_en_retard, DEUX CHAMPS DE LA MEME LIGNE, JAMAIS UN SECOND
     * APPEL AU SERVICE.
     *
     * @return array{comptes_actifs: int, actions_en_retard: int}
     */
    private function chargePourCommercial(Utilisateur $sujet): array
    {
        $resultats = $this->chargePortefeuille->pourCommerciaux([$sujet->getKey()]);
        $ligne = $resultats[$sujet->getKey()] ?? null;

        return [
            'comptes_actifs' => $ligne['comptes_actifs'] ?? 0,
            'actions_en_retard' => $ligne['actions_en_retard'] ?? 0,
        ];
    }

    /**
     * @param  list<array{statut: string, nombre: int}>  $pistesParStatut
     */
    private function pistesActives(array $pistesParStatut): int
    {
        $statutsFermes = ['gagnee', 'perdue', 'abandonnee'];

        return array_sum(array_map(
            fn (array $ligne): int => in_array($ligne['statut'], $statutsFermes, true) ? 0 : $ligne['nombre'],
            $pistesParStatut
        ));
    }

    /**
     * DECISION (mission BI commercial, 14/10/2026, documentee
     * docs/decisions.md) — nombre de semaines ISO 8601 CONSECUTIVES, en
     * remontant depuis la semaine courante, ou core_activite du commercial
     * sujet compte AU MOINS UNE ligne. La semaine courante NE COMPTE QUE SI
     * elle porte DEJA au moins une activite A L'INSTANT DU CALCUL (sinon on
     * part de la derniere semaine civile COMPLETE) ; la PREMIERE semaine
     * sans aucune activite ARRETE le decompte. BORNE DE RECHERCHE : 52
     * semaines en arriere (self::BORNE_SEMAINES_REGULARITE), pour eviter un
     * scan illimite — un commercial regulier depuis plus d'un an rend 52,
     * jamais davantage.
     *
     * UNE SEULE REQUETE SQL, GROUPEE PAR SEMAINE (date_trunc('week', ...),
     * convention PostgreSQL qui tombe sur le LUNDI — meme convention ISO
     * 8601 que Carbon::MONDAY utilise partout ailleurs dans ce service) :
     * jamais une requete par semaine. La marche arriere (au plus 52
     * iterations) est faite EN PHP, sur un tableau DEJA EN MEMOIRE.
     */
    private function regulariteSemaines(Utilisateur $sujet, Filiale $filiale, Carbon $jourDeReference): int
    {
        $lundiCourant = $jourDeReference->copy()->startOfWeek(Carbon::MONDAY);
        $debutFenetre = $lundiCourant->copy()->subWeeks(self::BORNE_SEMAINES_REGULARITE);

        $lignes = Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->where('auteur_id', $sujet->getKey())
            ->where('date_heure', '>=', $debutFenetre)
            ->selectRaw('DATE_SUB(DATE(date_heure), INTERVAL WEEKDAY(date_heure) DAY) as semaine, count(*) as nombre')
            ->groupByRaw('DATE_SUB(DATE(date_heure), INTERVAL WEEKDAY(date_heure) DAY)')
            ->toBase()
            ->get();

        $parSemaine = $lignes->mapWithKeys(fn ($ligne): array => [
            Carbon::parse($ligne->semaine)->toDateString() => (int) $ligne->nombre,
        ]);

        $curseur = $lundiCourant->copy();

        if (($parSemaine[$curseur->toDateString()] ?? 0) === 0) {
            $curseur->subWeek();
        }

        $compte = 0;

        for ($i = 0; $i < self::BORNE_SEMAINES_REGULARITE; $i++) {
            if (($parSemaine[$curseur->toDateString()] ?? 0) === 0) {
                break;
            }

            $compte++;
            $curseur->subWeek();
        }

        return $compte;
    }

    /**
     * DECISION (mission BI commercial, 14/10/2026, documentee
     * docs/decisions.md) — badge 'tendance' ET kpis.activites_semaine
     * PARTAGENT CETTE MEME AGREGATION (DEUX count() sur core_activite,
     * JAMAIS une troisieme requete) : le total de la semaine CIVILE en
     * cours (lundi a dimanche, ISO 8601) compare a la SOMME des quatre
     * semaines CIVILES precedentes.
     *
     * @return array{kpi: array{periode_courante: int, periode_precedente: int, variation: array{valeur: string|null, actuel: int, reference: int}}, tendance: string}
     */
    private function evolutionActivitesHebdomadaire(Utilisateur $sujet, Filiale $filiale, Carbon $jourDeReference): array
    {
        $lundiCourant = $jourDeReference->copy()->startOfWeek(Carbon::MONDAY);
        $dimancheCourant = $lundiCourant->copy()->addDays(6)->endOfDay();
        $debut4Semaines = $lundiCourant->copy()->subWeeks(4);
        $finPeriodePrecedente = $lundiCourant->copy()->subSecond();

        $actuel = (int) Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->where('auteur_id', $sujet->getKey())
            ->whereBetween('date_heure', [$lundiCourant, $dimancheCourant])
            ->count();

        $somme4Semaines = (int) Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->where('auteur_id', $sujet->getKey())
            ->whereBetween('date_heure', [$debut4Semaines, $finPeriodePrecedente])
            ->count();

        $moyenneArrondie = $this->moyenneEntiere($somme4Semaines, 4);

        return [
            'kpi' => [
                'periode_courante' => $actuel,
                'periode_precedente' => $moyenneArrondie,
                'variation' => $this->variationVsMoyenneHebdomadaire($actuel, $somme4Semaines, $moyenneArrondie),
            ],
            'tendance' => $this->tendanceDepuis($actuel, $somme4Semaines),
        ];
    }

    /**
     * ADDENDUM (ecran « Fiche commerciale », champ 'frequence_hebdomadaire',
     * decision utilisateur explicite, 14/10/2026, documentee
     * docs/decisions.md) — les self::NOMBRE_SEMAINES_FREQUENCE_HEBDOMADAIRE
     * (10) semaines civiles ISO 8601 GLISSANTES, DE LA PLUS ANCIENNE A LA
     * PLUS RECENTE (semaine courante INCLUSE), ventilees PAR TYPE D'ACTIVITE,
     * chacune portant sa propre moyenne_glissante_4_semaines — MEME
     * DEFINITION DE MOYENNE QUE evolutionActivitesHebdomadaire()/
     * tendanceDepuis() ci-dessus (moyenne entiere des QUATRE semaines
     * civiles PRECEDANT celle consideree), GENERALISEE ICI A CHACUN DES DIX
     * POINTS plutot qu'a la seule semaine courante.
     *
     * UNE SEULE REQUETE SQL, GROUPEE PAR SEMAINE ET PAR TYPE D'ACTIVITE
     * (date_trunc('week', date_heure), MEME CONVENTION POSTGRESQL QUE
     * regulariteSemaines() — tombe sur le LUNDI, coherent avec Carbon::MONDAY
     * partout ailleurs), SUR UNE FENETRE DE self::
     * NOMBRE_SEMAINES_FREQUENCE_HEBDOMADAIRE + self::
     * NOMBRE_SEMAINES_TAMPON_MOYENNE (10 + 4 = 14) SEMAINES EN ARRIERE DEPUIS
     * LA SEMAINE COURANTE INCLUSE : LES QUATRE SEMAINES SUPPLEMENTAIRES NE
     * SONT JAMAIS AFFICHEES, elles ne servent qu'a donner a LA TOUTE PREMIERE
     * semaine affichee une moyenne_glissante_4_semaines calculee sur de
     * VRAIES donnees anterieures — jamais null, jamais 0 par defaut de
     * fenetre insuffisante. Le zero-remplissage (semaine sans activite ->
     * total=0, par_type=[]) et la marche en avant sur les positions sont
     * faits EN PHP, sur un tableau DEJA EN MEMOIRE (MEME DISCIPLINE QUE
     * frequenceActivites() ci-dessus).
     *
     * CETTE REQUETE N'EST VOLONTAIREMENT PAS FUSIONNEE avec celle de
     * regulariteSemaines() (fenetre de 52 semaines, AUCUNE ventilation par
     * type necessaire) ni avec evolutionActivitesHebdomadaire() (DEUX
     * COUNT() simples, sans GROUP BY) : leurs besoins divergent trop pour
     * qu'une fusion reste lisible (voir le docblock de ficheCommerciale()).
     *
     * @return list<array{semaine: array{du: string, au: string}, total: int, par_type: list<array{type_activite: array{id: int, libelle: string}, nombre: int}>, moyenne_glissante_4_semaines: int}>
     */
    private function frequenceHebdomadaire(Utilisateur $sujet, Filiale $filiale, Carbon $jourDeReference): array
    {
        $nombreSemainesFenetre = self::NOMBRE_SEMAINES_FREQUENCE_HEBDOMADAIRE + self::NOMBRE_SEMAINES_TAMPON_MOYENNE;

        $lundiCourant = $jourDeReference->copy()->startOfWeek(Carbon::MONDAY);
        $debutFenetre = $lundiCourant->copy()->subWeeks($nombreSemainesFenetre - 1);
        $finFenetre = $lundiCourant->copy()->addDays(6)->endOfDay();

        $lignes = Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->where('core_activite.auteur_id', $sujet->getKey())
            ->whereBetween('core_activite.date_heure', [$debutFenetre, $finFenetre])
            ->join('core_type_activite', 'core_type_activite.id', '=', 'core_activite.type_activite_id')
            ->selectRaw(
                'DATE_SUB(DATE(core_activite.date_heure), INTERVAL WEEKDAY(core_activite.date_heure) DAY) as semaine, core_activite.type_activite_id, core_type_activite.libelle, count(*) as nombre'
            )
            ->groupByRaw('DATE_SUB(DATE(core_activite.date_heure), INTERVAL WEEKDAY(core_activite.date_heure) DAY), core_activite.type_activite_id, core_type_activite.libelle')
            ->toBase()
            ->get();

        $parSemaine = $lignes->groupBy(fn ($ligne): string => Carbon::parse($ligne->semaine)->toDateString());

        // Position 0 = $debutFenetre (la plus ancienne semaine de la
        // fenetre TAMPON incluse), position $nombreSemainesFenetre-1 =
        // $lundiCourant. Les totaux de TOUTES les positions (y compris les
        // self::NOMBRE_SEMAINES_TAMPON_MOYENNE premieres, jamais affichees)
        // sont calcules d'abord, pour que la moyenne glissante du premier
        // point affiche puisse s'appuyer dessus.
        $totauxParPosition = [];
        $curseurTotal = $debutFenetre->copy();

        for ($position = 0; $position < $nombreSemainesFenetre; $position++) {
            $totauxParPosition[$position] = (int) $parSemaine->get($curseurTotal->toDateString(), collect())->sum('nombre');
            $curseurTotal->addWeek();
        }

        $resultat = [];
        $curseurAffiche = $debutFenetre->copy()->addWeeks(self::NOMBRE_SEMAINES_TAMPON_MOYENNE);

        for ($position = self::NOMBRE_SEMAINES_TAMPON_MOYENNE; $position < $nombreSemainesFenetre; $position++) {
            $debutSemaine = $curseurAffiche->toDateString();
            $lignesSemaine = $parSemaine->get($debutSemaine, collect());

            $parType = $lignesSemaine
                ->map(fn ($ligne): array => [
                    'type_activite' => ['id' => (int) $ligne->type_activite_id, 'libelle' => $ligne->libelle],
                    'nombre' => (int) $ligne->nombre,
                ])
                ->sortBy(fn (array $ligne): int => $ligne['type_activite']['id'])
                ->values()
                ->all();

            $sommeQuatreSemainesPrecedentes = array_sum(array_slice(
                $totauxParPosition,
                $position - self::NOMBRE_SEMAINES_TAMPON_MOYENNE,
                self::NOMBRE_SEMAINES_TAMPON_MOYENNE
            ));

            $resultat[] = [
                'semaine' => ['du' => $debutSemaine, 'au' => $curseurAffiche->copy()->addDays(6)->toDateString()],
                'total' => $totauxParPosition[$position],
                'par_type' => $parType,
                'moyenne_glissante_4_semaines' => $this->moyenneEntiere($sommeQuatreSemainesPrecedentes, self::NOMBRE_SEMAINES_TAMPON_MOYENNE),
            ];

            $curseurAffiche->addWeek();
        }

        return $resultat;
    }

    /**
     * DECISION (mission BI commercial, 14/10/2026, documentee
     * docs/decisions.md) — seuils +-15 %, ARITHMETIQUE ENTIERE PAR
     * COMPARAISON CROISEE (ADR-L7-09, AUCUNE DIVISION) : actuel vs
     * moyenne*1.15 <=> actuel*400 vs somme*115 ; actuel vs moyenne*0.85 <=>
     * actuel*400 vs somme*85 (moyenne = somme / 4). CETTE MEME INEGALITE
     * GERE NATURELLEMENT LE CAS somme=0 SANS BRANCHE SEPAREE : « moyenne
     * nulle ET semaine courante > 0 -> en_progression » (regle ecrite dans
     * la demande) EN EST UNE CONSEQUENCE DIRECTE (actuel*400 > 0 des que
     * actuel > 0), PAS UN CAS SPECIAL CODE A PART.
     */
    private function tendanceDepuis(int $actuel, int $somme4SemainesPrecedentes): string
    {
        if ($actuel * 400 > $somme4SemainesPrecedentes * 115) {
            return 'en_progression';
        }

        if ($actuel * 400 < $somme4SemainesPrecedentes * 85) {
            return 'en_baisse';
        }

        return 'stable';
    }

    /**
     * Ratio SIGNE (actuel - moyenne) / moyenne, CALCULE SUR LA SOMME BRUTE
     * des quatre semaines (jamais sur la moyenne DEJA ARRONDIE) : le seuil
     * de tendanceDepuis() et ce ratio affiche partagent la MEME PRECISION,
     * sans perte d'arrondi intermediaire. null SI ET SEULEMENT SI la somme
     * precedente vaut 0 (ratio indefini — « je ne sais pas », jamais
     * '0.0000').
     *
     * @return array{valeur: string|null, actuel: int, reference: int}
     */
    private function variationVsMoyenneHebdomadaire(int $actuel, int $sommePrecedente, int $moyenneArrondie): array
    {
        if ($sommePrecedente === 0) {
            return ['valeur' => null, 'actuel' => $actuel, 'reference' => $moyenneArrondie];
        }

        $diff = 4 * $actuel - $sommePrecedente;
        $signe = $diff < 0 ? '-' : '';
        $diffAbs = abs($diff);
        $dixMillemes = intdiv(2 * $diffAbs * 10000 + $sommePrecedente, 2 * $sommePrecedente);

        return [
            'valeur' => $signe.sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000),
            'actuel' => $actuel,
            'reference' => $moyenneArrondie,
        ];
    }

    private function moyenneEntiere(int $somme, int $diviseur): int
    {
        return intdiv(2 * $somme + $diviseur, 2 * $diviseur);
    }

    /**
     * Comparaison PERIODE COURANTE / PERIODE PRECEDENTE generique (devis
     * emis, activites enregistrees, visites) : ratio SIGNE (actuel -
     * reference) / reference, ARITHMETIQUE ENTIERE, null SI ET SEULEMENT SI
     * reference vaut 0 (meme doctrine IndicateurTaux : « je ne sais pas »,
     * jamais '0.0000').
     *
     * @return array{periode_courante: int, periode_precedente: int, variation: array{valeur: string|null, actuel: int, reference: int}}
     */
    private function evolutionComparee(int $actuel, int $precedent): array
    {
        return [
            'periode_courante' => $actuel,
            'periode_precedente' => $precedent,
            'variation' => $this->variationEntiere($actuel, $precedent),
        ];
    }

    /**
     * @return array{valeur: string|null, actuel: int, reference: int}
     */
    private function variationEntiere(int $actuel, int $reference): array
    {
        if ($reference === 0) {
            return ['valeur' => null, 'actuel' => $actuel, 'reference' => $reference];
        }

        $diff = $actuel - $reference;
        $signe = $diff < 0 ? '-' : '';
        $diffAbs = abs($diff);
        $dixMillemes = intdiv(2 * $diffAbs * 10000 + $reference, 2 * $reference);

        return [
            'valeur' => $signe.sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000),
            'actuel' => $actuel,
            'reference' => $reference,
        ];
    }

    /**
     * Difference signee, en points de dix-milliemes, entre deux
     * IndicateurTaux DEJA CALCULES (jamais un second appel de service) :
     * null des que l'UNE des deux valeurs est null (indefinissable, meme
     * doctrine que le reste du contrat).
     *
     * @param  array{valeur: string|null, numerateur: int, denominateur: int}  $courant
     * @param  array{valeur: string|null, numerateur: int, denominateur: int}  $precedent
     */
    private function evolutionPoints(array $courant, array $precedent): ?string
    {
        if ($courant['valeur'] === null || $precedent['valeur'] === null) {
            return null;
        }

        $courantE4 = $this->dixMilliemesDepuisChaine($courant['valeur']);
        $precedentE4 = $this->dixMilliemesDepuisChaine($precedent['valeur']);
        $diff = $courantE4 - $precedentE4;
        $signe = $diff < 0 ? '-' : '';
        $diffAbs = abs($diff);

        return $signe.sprintf('%d.%04d', intdiv($diffAbs, 10000), $diffAbs % 10000);
    }

    private function dixMilliemesDepuisChaine(string $valeur): int
    {
        [$entier, $decimales] = explode('.', $valeur);

        return ((int) $entier) * 10000 + (int) $decimales;
    }

    /**
     * Difference signee, en jours, entre deux IndicateurDelai DEJA CALCULES.
     * null des que l'UNE des deux valeurs est null.
     *
     * @param  array{valeur: int|null, numerateur: int, denominateur: int}  $courant
     * @param  array{valeur: int|null, numerateur: int, denominateur: int}  $precedent
     */
    private function evolutionJours(array $courant, array $precedent): ?int
    {
        if ($courant['valeur'] === null || $precedent['valeur'] === null) {
            return null;
        }

        return $courant['valeur'] - $precedent['valeur'];
    }

    /**
     * core_activite du commercial sujet, bornee a une fenetre [$du, $au]
     * (dates nues). $compteRduSeulement JOINT core_type_activite et
     * restreint a compte_rdv = true (RG-P12, booleen EXISTANT, AUCUN
     * filtre par libelle invente) : « visites et demonstrations ».
     */
    private function compterActivitesFenetre(Utilisateur $sujet, Filiale $filiale, string $du, string $au, bool $compteRduSeulement): int
    {
        $requete = Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->where('core_activite.auteur_id', $sujet->getKey())
            ->whereDate('core_activite.date_heure', '>=', $du)
            ->whereDate('core_activite.date_heure', '<=', $au);

        if ($compteRduSeulement) {
            $requete->join('core_type_activite', 'core_type_activite.id', '=', 'core_activite.type_activite_id')
                ->where('core_type_activite.compte_rdv', true);
        }

        return (int) $requete->count();
    }

    /**
     * ARB-L7-11, meme doctrine — pistes NON ARCHIVEES du commercial sujet
     * (porteur OU co-commercial actif, MEME PREDICAT que
     * contraintePorteurOuCoCommercial() ci-dessous, REUTILISE SANS SECONDE
     * DEFINITION), restreintes a $dateLimiteActivite quand elle est fournie
     * (voir le docblock de CouvertureDecisionnelle::pourPistes()). UN SEUL
     * APPEL au service PAR INVOCATION DE CETTE METHODE, sur TOUTES les
     * pistes a la fois — jamais une piste a la fois.
     *
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function couverturePourCommercial(Utilisateur $sujet, Filiale $filiale, ?Carbon $dateLimiteActivite): array
    {
        $pisteIds = Piste::query()
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->where('archive', false)
            ->where(fn ($requete) => $this->contraintePorteurOuCoCommercial($requete, $sujet->getKey()))
            ->pluck('id')
            ->all();

        if ($pisteIds === []) {
            return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
        }

        $ratios = $this->couvertureDecisionnelle->pourPistes($pisteIds, $dateLimiteActivite);

        if ($ratios === []) {
            return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
        }

        $sommeE4 = 0;

        foreach ($ratios as $ratio) {
            if (preg_match('/^(\d)\.(\d{4})$/', $ratio, $correspondances) !== 1) {
                continue;
            }

            $sommeE4 += ((int) $correspondances[1]) * 10000 + (int) $correspondances[2];
        }

        return $this->depuisSommeE4($sommeE4, count($ratios));
    }

    /**
     * Les CINQ activites les plus RECENTES (date_heure DESC, id DESC en
     * depart d'egalite) du commercial sujet, BORNEES PAR CONSTRUCTION a
     * self::NOMBRE_PISTES_RECENTES — MEME BORNE REUTILISEE, SANS TROISIEME
     * CONSTANTE (meme doctrine qu'ARB-L7-12). UNE SEULE REQUETE (jointures
     * sur core_type_activite, core_piste EN LEFT JOIN — piste_id est
     * NULLABLE, prospection amont EF-5.7 — et core_tiers, tiers_id etant
     * NOT NULL) : AUCUN N+1. 'rattachement' DESIGNE LA PISTE QUAND ELLE
     * EXISTE, SINON LE TIERS (DECISION, 14/10/2026, voir docs/decisions.md) :
     * core_activite.tiers_id n'est jamais nul, mais la piste, elle, l'est
     * en prospection amont — la piste prime quand elle existe parce que
     * c'est l'unite de travail du commercial sur cet ecran.
     *
     * @return list<array{date_heure: string, type_activite: array{id: int, libelle: string}, rattachement: array{type: string, id: int, libelle: string}, commentaire: string}>
     */
    private function dernieresActivites(Utilisateur $sujet, Filiale $filiale): array
    {
        $lignes = Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->where('core_activite.auteur_id', $sujet->getKey())
            ->join('core_type_activite', 'core_type_activite.id', '=', 'core_activite.type_activite_id')
            ->leftJoin('core_piste', 'core_piste.id', '=', 'core_activite.piste_id')
            ->join('core_tiers', 'core_tiers.id', '=', 'core_activite.tiers_id')
            ->orderByDesc('core_activite.date_heure')
            ->orderByDesc('core_activite.id')
            ->limit(self::NOMBRE_PISTES_RECENTES)
            ->selectRaw(
                'core_activite.date_heure, core_activite.objet, core_activite.type_activite_id, '.
                'core_type_activite.libelle as type_libelle, '.
                'core_piste.id as piste_id, core_piste.intitule as piste_intitule, '.
                'core_tiers.id as tiers_id, core_tiers.raison_sociale as tiers_raison_sociale'
            )
            ->toBase()
            ->get();

        return $lignes->map(function ($ligne): array {
            $rattachement = $ligne->piste_id !== null
                ? ['type' => 'piste', 'id' => (int) $ligne->piste_id, 'libelle' => $ligne->piste_intitule]
                : ['type' => 'tiers', 'id' => (int) $ligne->tiers_id, 'libelle' => $ligne->tiers_raison_sociale];

            return [
                'date_heure' => Carbon::parse($ligne->date_heure)->toIso8601String(),
                'type_activite' => ['id' => (int) $ligne->type_activite_id, 'libelle' => $ligne->type_libelle],
                'rattachement' => $rattachement,
                'commentaire' => $ligne->objet,
            ];
        })->values()->all();
    }

    /**
     * API-L7 operationId=tableauDeBordEquipeSuivi (EF-12.2). PORTEE : soit
     * UNE equipe (?equipe_id ou l'equipe du responsable_commercial), soit
     * TOUTE LA FILIALE (dg_filiale/dirigeant_groupe sans ?equipe_id — auquel
     * cas 'equipe' est null dans la reponse). ?equipe_id HORS PERIMETRE
     * (une autre filiale) rend un ENSEMBLE VIDE, jamais une erreur : filtre
     * sur equipe_id AND filiale_id ensemble suffit a l'exclure sans y
     * penser plus.
     *
     * ADDENDUM (mission BACKEND-suivi, ecart maquette « Tableau de bord de
     * l'equipe » identifie le 12/10/2026) : SIX CHAMPS AJOUTES,
     * ADDITIVEMENT, SUR LE MEME PERIMETRE $membreIds QUE L'EXISTANT —
     * pistes_par_statut, actions_en_retard, comptes_non_travailles,
     * comptes_non_travailles_liste, conversions_en_attente, et QUATRE
     * grandeurs supplementaires PAR COMMERCIAL dans activites_par_commercial
     * (portefeuille, actions_en_retard, pistes_actives, devis_emis).
     * pistes_dormantes GAGNE UN TROISIEME CHAMP, 'liste' : le compteur et le
     * seuil restent TELS QUELS (ARB-L7-04 n'est pas annule, il est
     * COMPLETE — voir le docblock de PistesDormantesResume dans API-L7 pour
     * la nuance). AUCUN appel a ChargePortefeuille ni a ActionSuivi ni a
     * HistoriqueStatutTiers n'est fait PAR COMMERCIAL : chaque grandeur est
     * UNE requete groupee sur $membreIds (ADR-L3-03, anti-N+1), jamais une
     * requete par membre.
     *
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    public function equipe(Utilisateur $utilisateur, Filiale $filiale, array $filtres): array
    {
        $jourDeReference = Carbon::now();

        $equipe = $this->resoudreEquipeCible($utilisateur, $filiale, $filtres['equipe_id']);

        $membres = Utilisateur::query()
            ->where('core_utilisateur.filiale_id', $filiale->getKey())
            // BUG-L7-02 (retour utilisateur, 15/10/2026) : cette requete ne
            // portait AUCUN filtre de role, si bien qu'un dg_filiale ou un
            // responsable_commercial de la filiale/equipe (filiale_id et
            // equipe_id leur sont aussi renseignes) apparaissait a tort dans
            // « Commerciaux de la filiale ». Restreint desormais aux porteurs
            // REELS du role 'commercial' (RolesCumules precedent : un
            // utilisateur peut cumuler plusieurs roles, whereHas le capture
            // quel que soit l'ordre ou le nombre de roles portes).
            ->whereHas('roles', fn ($requete) => $requete->where('name', 'commercial'))
            ->when($equipe !== null, fn ($requete) => $requete->where('equipe_id', $equipe->getKey()))
            ->when($equipe === null && $filtres['equipe_id'] !== null, fn ($requete) => $requete->whereRaw('1 = 0'))
            ->when($filtres['commercial_id'] !== null, fn ($requete) => $requete->where('id', $filtres['commercial_id']))
            ->orderBy('id')
            // Audit du 2026-12-07 (enrichissement composition, demande
            // utilisateur) — equipe_id AJOUTE au SELECT (colonne deja
            // existante sur core_utilisateur, deja utilisee plus haut dans
            // le WHERE, simplement jamais retournee) : necessaire pour
            // rattacher chaque commercial a son equipe dans
            // activitesParCommercial(), SANS requete supplementaire.
            ->get(['id', 'nom', 'prenom', 'email', 'equipe_id']);

        $membreIds = $membres->pluck('id')->all();

        // CHACUNE DES QUATRE LIGNES SUIVANTES EST UNE SEULE REQUETE GROUPEE
        // SUR TOUT $membreIds, jamais une requete par membre (ADR-L3-03).
        $chargeParCommercial = $this->chargePortefeuille->pourCommerciaux($membreIds);
        $devisEmis = $this->devisEmisPourMembres($membreIds, $filiale, $filtres);
        $pistesParStatutEtActives = $this->pistesParStatutEtActivesParMembres($membreIds, $filiale, $filtres);
        $actionsEnRetardParMembre = $this->actionsEnRetardParMembres($membreIds, $filiale, $jourDeReference);

        // ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
        // utilisateur explicite, docs/decisions.md) — deux SOURCES
        // SUPPLEMENTAIRES par membre (dynamique, taux_transformation),
        // CHACUNE UNE SEULE requete groupee sur TOUT $membreIds.
        $dynamiqueParMembre = $this->dynamiqueParMembres($membreIds, $filiale, $jourDeReference);
        $tauxTransformationParMembre = $membreIds === [] ? [] : array_map(
            fn (array $ligne): array => $ligne['taux_transformation'],
            $this->indicateursCommerciaux->parPorteur(
                [$filiale->getKey()],
                ['equipe_id' => null, 'commercial_id' => null, 'du' => $filtres['du'], 'au' => $filtres['au']],
                $membreIds,
            )
        );

        // ADDENDUM (2026-12-07, composition) — equipes AVANT
        // activitesParCommercial() : chaque ligne de ce dernier a besoin de
        // $equipesParId pour rattacher son equipe (id => {id, libelle}).
        $equipes = Equipe::query()->where('filiale_id', $filiale->getKey())->where('actif', true)
            ->with('responsable')->orderBy('libelle')->get();
        $equipesParId = $equipes->keyBy('id')->map(fn (Equipe $e): array => ['id' => $e->getKey(), 'libelle' => $e->libelle])->all();

        $activitesParCommercial = $this->activitesParCommercial(
            $membres,
            $filiale,
            $filtres,
            $chargeParCommercial,
            $devisEmis['par_membre'],
            $pistesParStatutEtActives['actives_par_membre'],
            $actionsEnRetardParMembre,
            $dynamiqueParMembre,
            $tauxTransformationParMembre,
            $equipesParId,
        );
        $activitesTotal = array_sum(array_map(fn (array $l): int => $l['total'], $activitesParCommercial));

        $pistesDormantes = $this->pistesDormantesPourMembres($membreIds, $filiale);
        $comptesNonTravaillesListe = $this->comptesNonTravaillesListePourMembres($membreIds, $filiale);
        $conversionsEnAttente = $this->conversionsEnAttentePourMembres($membreIds, $filiale);

        // ADDENDUM (14/10/2026) — nombre_equipes : INDEPENDANT de $membreIds
        // (toujours la filiale entiere, meme quand la reponse porte sur une
        // equipe). DERIVE de $equipes (ADDENDUM 2026-12-07, calculee plus
        // haut pour $equipesParId) : MEME ENSEMBLE, PAS un second COUNT.
        $nombreEquipes = $equipes->count();
        $pipelineEtFortEnjeu = $this->pipelineEtPistesFortEnjeuParMembres($membreIds, $filiale);
        $actionsEnRetardSemainePrecedente = array_sum(
            $this->actionsEnRetardParMembres($membreIds, $filiale, $jourDeReference->copy()->subDays(7))
        );

        return [
            'equipe' => $equipe === null ? null : ['id' => $equipe->getKey(), 'libelle' => $equipe->libelle],
            'filiale' => $this->filialeResume($filiale),
            'periode' => [
                'du' => $filtres['du'],
                'au' => $filtres['au'],
                'jour_de_reference' => $jourDeReference->toDateString(),
            ],
            'activites_par_commercial' => $activitesParCommercial,
            'activites_total' => $activitesTotal,
            'devis_emis' => $devisEmis['total'],
            'pistes_dormantes' => $pistesDormantes,
            'pistes_par_statut' => $pistesParStatutEtActives['par_statut'],
            'actions_en_retard' => array_sum($actionsEnRetardParMembre),
            'comptes_non_travailles' => array_sum(array_column($chargeParCommercial, 'comptes_non_travailles')),
            'comptes_non_travailles_liste' => $comptesNonTravaillesListe,
            'conversions_en_attente' => $conversionsEnAttente,
            'nombre_equipes' => $nombreEquipes,
            // ADDENDUM (2026-12-07, composition) — liste des equipes
            // ACTIVES de la filiale entiere (meme perimetre que
            // nombre_equipes, INDEPENDANT de $membreIds) : id, libelle,
            // responsable (nullable, cf. Equipe::responsable() docblock).
            'equipes' => $equipes->map(fn (Equipe $e): array => [
                'id' => $e->getKey(),
                'libelle' => $e->libelle,
                'responsable' => $e->responsable === null ? null : [
                    'id' => $e->responsable->getKey(),
                    'nom' => $e->responsable->nom,
                    'prenom' => $e->responsable->prenom,
                ],
            ])->values()->all(),
            'pipeline_par_statut' => $pipelineEtFortEnjeu['pipeline_par_statut'],
            'pistes_a_fort_enjeu' => $pipelineEtFortEnjeu['pistes_a_fort_enjeu'],
            'actions_en_retard_semaine_precedente' => $actionsEnRetardSemainePrecedente,
        ];
    }

    /**
     * API-L7 operationId=consulterIndicateursCommerciaux (EF-12.4, Should).
     * COMPOSE Modules\Core\Services\IndicateursCommerciaux (cinq
     * indicateurs, core seul) et Modules\Suivi\Services\
     * CouvertureDecisionnelle (le sixieme, suivi_spectre_piste) — DEUX
     * SERVICES, JAMAIS une importation de Suivi par Core.
     *
     * ADDENDUM (mission BACKEND-suivi, Ecart 2 « Par commercial », 12/10/2026)
     * — 'par_commercial' EST ADDITIF ET OPTIONNEL : il n'apparait QUE SI une
     * CIBLE se resout (resoudreCibleParCommercial(), TROIS BRANCHES DANS
     * L'ORDRE : ?equipe_id FOURNI ET VALIDE DANS LE PERIMETRE, SINON
     * responsable_commercial SANS ?equipe_id SUR SA PROPRE equipe, SINON
     * ?filiale_id FOURNI ET RESOLVANT EXACTEMENT UNE FILIALE DU PERIMETRE
     * EFFECTIF — voir l'ADDENDUM ci-dessous et docs/decisions.md,
     * 15/10/2026). AUCUNE DES SIX GRANDEURS RACINE N'EST RECALCULEE NI
     * RESTREINTE PAR CET AJOUT : $cinq et $couverture restent EXACTEMENT les
     * memes appels qu'avant cette mission.
     *
     * ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
     * utilisateur explicite, docs/decisions.md) — TROISIEME BRANCHE DE
     * RESOLUTION, GENERALISATION DE parCommercial() a UNE FILIALE ENTIERE
     * (toutes equipes confondues, TOUS les commerciaux au sens du role
     * 'commercial' de cette filiale) : reproduit la capture d'ecran
     * « filtre Burkina Faso », qui affiche un tableau « Par commercial »
     * scope a UNE FILIALE et non a une equipe nommee.
     *
     * CORRECTIF (BUG-L7-03, retour utilisateur, 15/10/2026, voir
     * docs/decisions.md) — $filialeIdDemande EST LA LISTE BRUTE DE
     * ?filiale_id[] TELLE QUE RECUE DANS LA REQUETE HTTP (resolue par le
     * controleur, AVANT intersection avec le perimetre), PAS UN SIMPLE
     * BOOLEEN comme avant ce correctif : count($perimetreEffectif) === 1
     * NE SUFFIT TOUJOURS PAS SEUL A DECLENCHER CETTE BRANCHE (meme motif
     * qu'avant, voir test_indicateurs_sans_equipe_resolue_ne_contient_pas_par_commercial),
     * ET LE SEUL BOOLEEN « ?filiale_id etait present » NE SUFFISAIT PAS NON
     * PLUS : pour un dirigeant_groupe accedant a cette route SOUS
     * 'module:suivi' (PAS 'module.consolide:suivi'), X-Filiale-Id est
     * OBLIGATOIRE (Modules\Core\Http\Middleware\ModuleActif, un
     * dirigeant_groupe pur n'a pas de filiale_id propre) et ce MEME en-tete
     * RETRECIT DEJA perimetreCommercial() a UNE SEULE filiale AVANT que le
     * controleur n'intersecte avec ?filiale_id[] (Modules\Core\Http\
     * Middleware\ContexteFiliale, regle 5, ADR-L1-03) : un appelant
     * demandant EXPLICITEMENT DEUX filiales (?filiale_id[]=A&filiale_id[]=B)
     * tout en portant X-Filiale-Id=A voyait $perimetreEffectif retombre a
     * [A] (count 1) et cette branche se declenchait A TORT, alors que la
     * demande portait sur DEUX filiales. count($filialeIdDemande) === 1 (LE
     * NOMBRE DE VALEURS BRUTES DEMANDEES, PAS LE RESULTAT DE
     * L'INTERSECTION) EST DESORMAIS EXIGE EN PLUS DE count($perimetreEffectif)
     * === 1 : une filiale demandee hors perimetre (perimetreEffectif vide)
     * reste ignoree SANS ERREUR (meme doctrine), et deux filiales demandees
     * ne declenchent plus jamais cette branche, quel que soit l'etat de
     * narrowing deja applique par X-Filiale-Id.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @param  list<int>|null  $filialeIdDemande  valeurs BRUTES de ?filiale_id[], null si le parametre etait absent de la requete
     * @return array<string, mixed>
     */
    public function indicateurs(Utilisateur $utilisateur, array $perimetreEffectif, array $filtres, ?array $filialeIdDemande): array
    {
        $cinq = $this->indicateursCommerciaux->calculer($perimetreEffectif, $filtres);
        $couverture = $this->couvertureMoyenne($perimetreEffectif, $filtres);

        $reponse = [
            'periode' => [
                'du' => $filtres['du'],
                'au' => $filtres['au'],
                'jour_de_reference' => Carbon::now()->toDateString(),
            ],
            'filiales_retenues' => count($perimetreEffectif),
            ...$cinq,
            'couverture_decisionnelle_moyenne' => $couverture,
        ];

        $cible = $this->resoudreCibleParCommercial($utilisateur, $perimetreEffectif, $filtres['equipe_id'], $filialeIdDemande);

        if ($cible !== null) {
            $reponse['par_commercial'] = $this->parCommercial($cible, $perimetreEffectif, $filtres);
        }

        return $reponse;
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, Ecart 1 « Devis emis et acceptes par
     * mois », 12/10/2026) — API-L7 operationId=
     * consulterEvolutionMensuelleIndicateurs, GET /suivi/indicateurs/
     * evolution-mensuelle (EF-12.4 ADDENDUM). PROXY DIRECT vers Modules\
     * Core\Services\IndicateursCommerciaux::evolutionMensuelle() : CETTE
     * SERIE NE DERIVE QUE DE core_devis (date_emission/date_acceptation),
     * AUCUNE source de suivi_spectre_piste n'y contribue (contrairement a
     * indicateurs(), qui compose un sixieme indicateur de Suivi) —
     * delegation integrale, pas de second calcul.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array<string, mixed>
     */
    public function evolutionMensuelleIndicateurs(array $perimetreEffectif, array $filtres): array
    {
        return [
            'jour_de_reference' => Carbon::now()->toDateString(),
            'filiales_retenues' => count($perimetreEffectif),
            'mois' => $this->indicateursCommerciaux->evolutionMensuelle($perimetreEffectif, $filtres),
        ];
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, Ecart 2, 12/10/2026) — resolution
     * d'equipe GENERALISEE AU PERIMETRE MULTI-FILIALE de GET /suivi/
     * indicateurs, la OU resoudreEquipeCible() (reutilisee TELLE QUELLE par
     * /equipe et /commercial, INCHANGEE) suppose une Filiale de CONTEXTE
     * UNIQUE (ADR-L1-11). GET /suivi/indicateurs porte un PERIMETRE
     * ($perimetreEffectif), pas une Filiale unique : dirigeant_groupe et
     * dg_filiale en supervision peuvent y voir PLUSIEURS filiales.
     *
     * ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
     * utilisateur explicite, docs/decisions.md) — GENERALISEE A UNE
     * TROISIEME BRANCHE (le nom de cette methode etait resoudreEquipePour
     * Indicateurs() AVANT cette mission, RENOMMEE parce qu'elle ne resout
     * plus EXCLUSIVEMENT une Equipe) :
     * - ?equipe_id FOURNI -> l'equipe DESIGNEE, SEULEMENT SI elle appartient
     *   a une filiale du perimetre effectif (sinon null -> 'par_commercial'
     *   absent de la reponse, jamais un 403 : meme doctrine que ?equipe_id
     *   sur /equipe) ; CETTE BRANCHE RESTE PRIORITAIRE, INCHANGEE ;
     * - ?equipe_id ABSENT, responsable_commercial avec equipe_id -> SA
     *   PROPRE equipe, INCHANGEE (branche qui N'UTILISE DEJA PAS $filiale) ;
     * - ?equipe_id ABSENT, CE N'EST PAS UN responsable_commercial AVEC
     *   EQUIPE, ET $filialeIdDemande CONTIENT EXACTEMENT UNE VALEUR BRUTE
     *   (CORRECTIF BUG-L7-03, 15/10/2026 : compter les valeurs BRUTES de
     *   ?filiale_id[] plutot que $perimetreEffectif APRES intersection,
     *   voir le docblock de indicateurs() ci-dessus — $perimetreEffectif
     *   PEUT DEJA AVOIR ETE RETRECI A UNE SEULE FILIALE PAR X-Filiale-Id,
     *   independamment du nombre de filiales REELLEMENT demandees) ET
     *   $perimetreEffectif NE COMPTE LUI AUSSI QU'UNE SEULE filiale (la
     *   filiale demandee doit EN PLUS se resoudre dans le perimetre, MEME
     *   DOCTRINE QUE LE RESTE DU PARAMETRE PARTAGE FilialeIdFiltre : hors
     *   perimetre -> filiale ignoree, pas d'erreur) -> CETTE FILIALE
     *   ENTIERE (TOUS les commerciaux au sens du role 'commercial', toutes
     *   equipes confondues — reproduit le tableau « Par commercial » de la
     *   capture « filtre Burkina Faso », qui N'EST PAS une equipe nommee) ;
     * - sinon (?filiale_id absent, OU plusieurs valeurs demandees, OU la
     *   valeur demandee ne se resout a aucune filiale du perimetre effectif)
     *   -> null, COMPORTEMENT STRICTEMENT INCHANGE DES DEUX PREMIERES
     *   BRANCHES.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  list<int>|null  $filialeIdDemande  valeurs BRUTES de ?filiale_id[], null si le parametre etait absent de la requete
     */
    private function resoudreCibleParCommercial(Utilisateur $utilisateur, array $perimetreEffectif, ?int $equipeIdFiltre, ?array $filialeIdDemande): Equipe|Filiale|null
    {
        if ($equipeIdFiltre !== null) {
            return Equipe::query()->whereIn('core_equipe.filiale_id', $perimetreEffectif)->find($equipeIdFiltre);
        }

        if ($utilisateur->hasRole('responsable_commercial') && $utilisateur->equipe_id !== null) {
            return Equipe::query()->find($utilisateur->equipe_id);
        }

        if ($filialeIdDemande !== null && count($filialeIdDemande) === 1 && count($perimetreEffectif) === 1) {
            return Filiale::query()->find($perimetreEffectif[0]);
        }

        return null;
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, Ecart 2, 12/10/2026) — UNE LIGNE PAR
     * MEMBRE DE LA CIBLE RESOLUE, QUATRE COLONNES SEULEMENT (maquette
     * « Ecran 14 », PAS les six indicateurs) : taux_transformation,
     * delai_moyen_premier_contact_offre_jours, remise_moyenne_consentie_taux
     * (Modules\Core\Services\IndicateursCommerciaux::parPorteur(), TROIS
     * REQUETES groupees par porteur_id) et couverture_decisionnelle_moyenne
     * (couvertureMoyenneParPorteur() ci-dessous, UNE requete + UN appel a
     * CouvertureDecisionnelle::pourPistes()). QUATRE REQUETES AU TOTAL,
     * CONSTANT quel que soit l'effectif (ADR-L3-03). UN MEMBRE SANS AUCUNE
     * DONNEE REND UNE LIGNE A valeur:null/numerateur:0/denominateur:0 PAR
     * INDICATEUR, JAMAIS UNE LIGNE ABSENTE (meme philosophie que
     * ChargePortefeuille::pourCommerciaux()).
     *
     * ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
     * utilisateur explicite, docs/decisions.md) — GENERALISEE POUR ACCEPTER
     * $cible: Equipe|Filiale (AVANT CETTE MISSION : Equipe SEULE) : la
     * BRANCHE Equipe reste EXACTEMENT celle d'avant (membres = equipe_id,
     * TOUS LES ROLES, y compris le responsable, INCHANGE) ; la BRANCHE
     * Filiale est NOUVELLE — membres = UTILISATEURS DE CETTE FILIALE qui
     * PORTENT LE ROLE 'commercial' (ET SEULEMENT CE ROLE : un
     * responsable_commercial/dg_filiale n'est PAS un commercial au sens de
     * ce tableau), TOUTES EQUIPES CONFONDUES.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return list<array{commercial: array{id: int, nom: string, prenom: string}, taux_transformation: array{valeur: string|null, numerateur: int, denominateur: int}, delai_moyen_premier_contact_offre_jours: array{valeur: int|null, numerateur: int, denominateur: int}, remise_moyenne_consentie_taux: array{valeur: string|null, numerateur: int, denominateur: int}, couverture_decisionnelle_moyenne: array{valeur: string|null, numerateur: int, denominateur: int}}>
     */
    private function parCommercial(Equipe|Filiale $cible, array $perimetreEffectif, array $filtres): array
    {
        $requeteMembres = $cible instanceof Equipe
            ? Utilisateur::query()->whereIn('filiale_id', $perimetreEffectif)->where('equipe_id', $cible->getKey())
            : Utilisateur::query()->where('filiale_id', $cible->getKey())
                ->whereHas('roles', fn ($requete) => $requete->where('name', 'commercial'));

        $membres = $requeteMembres
            ->when($filtres['commercial_id'] !== null, fn ($requete) => $requete->where('id', $filtres['commercial_id']))
            ->orderBy('id')
            ->get(['id', 'nom', 'prenom']);

        $porteurIds = $membres->pluck('id')->all();

        if ($porteurIds === []) {
            return [];
        }

        $troisPremiers = $this->indicateursCommerciaux->parPorteur($perimetreEffectif, $filtres, $porteurIds);
        $couvertureParPorteur = $this->couvertureMoyenneParPorteur($perimetreEffectif, $filtres, $porteurIds);
        $vide = ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];

        return $membres->map(function (Utilisateur $membre) use ($troisPremiers, $couvertureParPorteur, $vide): array {
            $id = $membre->getKey();
            $ligne = $troisPremiers[$id] ?? null;

            return [
                'commercial' => ['id' => $id, 'nom' => $membre->nom, 'prenom' => $membre->prenom],
                'taux_transformation' => $ligne['taux_transformation'] ?? $vide,
                'delai_moyen_premier_contact_offre_jours' => $ligne['delai_moyen_premier_contact_offre_jours'] ?? $vide,
                'remise_moyenne_consentie_taux' => $ligne['remise_moyenne_consentie_taux'] ?? $vide,
                'couverture_decisionnelle_moyenne' => $couvertureParPorteur[$id] ?? $vide,
            ];
        })->values()->all();
    }

    /**
     * DECISION, ECRITE ICI POUR NE PAS ETRE DEVINEE : la moyenne des ratios
     * PAR PISTE rendus par Modules\Suivi\Services\CouvertureDecisionnelle::
     * pourPistes() (deja livre, jamais reecrit), sur les pistes NON
     * ARCHIVEES du perimetre/des filtres. AUCUN PISTE SANS SPECTRE DEFINI
     * N'ENTRE NI AU NUMERATEUR NI AU DENOMINATEUR (le service source les
     * omet deja, RG-09).
     *
     * INCHANGEE PAR L'ADDENDUM DU 12/10/2026 (Ecart 2) : couvertureMoyenne()
     * EST L'AGREGAT ROOT, 'couverture_decisionnelle_moyenne' de indicateurs().
     * couvertureMoyenneParPorteur() ci-dessous est un calcul DISTINCT, appele
     * en plus quand 'par_commercial' est demande — PAS UNE GENERALISATION DE
     * CETTE METHODE : la restreindre a un sous-ensemble de porteurs changerait
     * la valeur du champ racine deja publie, ce qu'un ajout additif
     * s'interdit. Les deux methodes PARTAGENT la meme forme de calcul
     * (depuisSommeE4()) mais CHACUNE appelle CouvertureDecisionnelle::
     * pourPistes() UNE SEULE FOIS, jamais une fois par porteur.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function couvertureMoyenne(array $perimetreEffectif, array $filtres): array
    {
        if ($perimetreEffectif === []) {
            return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
        }

        $pisteIds = Piste::query()
            ->whereIn('core_piste.filiale_id', $perimetreEffectif)
            ->where('archive', false)
            ->when($filtres['commercial_id'] !== null, fn ($requete) => $requete->where('porteur_id', $filtres['commercial_id']))
            ->when($filtres['equipe_id'] !== null, fn ($requete) => $requete->whereHas(
                'porteur',
                fn ($sous) => $sous->where('equipe_id', $filtres['equipe_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('created_at', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('created_at', '<=', $filtres['au']))
            ->pluck('id')
            ->all();

        if ($pisteIds === []) {
            return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
        }

        $ratios = $this->couvertureDecisionnelle->pourPistes($pisteIds);

        if ($ratios === []) {
            return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
        }

        $sommeE4 = 0;

        foreach ($ratios as $ratio) {
            if (preg_match('/^(\d)\.(\d{4})$/', $ratio, $correspondances) !== 1) {
                continue;
            }

            $sommeE4 += ((int) $correspondances[1]) * 10000 + (int) $correspondances[2];
        }

        return $this->depuisSommeE4($sommeE4, count($ratios));
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, Ecart 2, 12/10/2026) — MOYENNE DE
     * COUVERTURE DECISIONNELLE PAR PORTEUR, sur l'ensemble EXACT de
     * $porteurIds (les membres de l'equipe resolue par parCommercial()).
     * UNE SEULE REQUETE (core_piste, id + porteur_id) PUIS UN SEUL APPEL A
     * CouvertureDecisionnelle::pourPistes() SUR TOUTES LES PISTES DE TOUS
     * LES PORTEURS A LA FOIS — jamais un appel par porteur. Les ratios
     * rendus (cle = piste_id, RG-09) sont ENSUITE repartis vers leur
     * porteur, PAS RECALCULES : N moyennes a partir d'UN SEUL jeu de ratios.
     * UN PORTEUR SANS AUCUNE PISTE NI AUCUN RATIO DEFINI REND {valeur: null,
     * numerateur: 0, denominateur: 0}, JAMAIS UNE CLE ABSENTE (complete par
     * parCommercial(), qui applique le meme defaut que pour les trois
     * premieres colonnes).
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @param  list<int>  $porteurIds
     * @return array<int, array{valeur: string|null, numerateur: int, denominateur: int}>
     */
    private function couvertureMoyenneParPorteur(array $perimetreEffectif, array $filtres, array $porteurIds): array
    {
        if ($perimetreEffectif === [] || $porteurIds === []) {
            return [];
        }

        $pistes = Piste::query()
            ->whereIn('core_piste.filiale_id', $perimetreEffectif)
            ->where('core_piste.archive', false)
            ->whereIn('core_piste.porteur_id', $porteurIds)
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('core_piste.created_at', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('core_piste.created_at', '<=', $filtres['au']))
            ->get(['id', 'porteur_id']);

        if ($pistes->isEmpty()) {
            return [];
        }

        $pisteIds = $pistes->pluck('id')->all();
        $porteurParPiste = $pistes->pluck('porteur_id', 'id')->all();

        // UN SEUL APPEL, sur TOUTES les pistes de TOUS les porteurs a la fois.
        $ratios = $this->couvertureDecisionnelle->pourPistes($pisteIds);

        $sommesParPorteur = [];
        $comptesParPorteur = [];

        foreach ($ratios as $pisteId => $ratio) {
            if (preg_match('/^(\d)\.(\d{4})$/', $ratio, $correspondances) !== 1) {
                continue;
            }

            $porteurId = $porteurParPiste[$pisteId] ?? null;

            if ($porteurId === null) {
                continue;
            }

            $e4 = ((int) $correspondances[1]) * 10000 + (int) $correspondances[2];
            $sommesParPorteur[$porteurId] = ($sommesParPorteur[$porteurId] ?? 0) + $e4;
            $comptesParPorteur[$porteurId] = ($comptesParPorteur[$porteurId] ?? 0) + 1;
        }

        $resultats = [];

        foreach ($comptesParPorteur as $porteurId => $compte) {
            $resultats[$porteurId] = $this->depuisSommeE4($sommesParPorteur[$porteurId], $compte);
        }

        return $resultats;
    }

    /**
     * RG-09 — ratio de couverture en chaine decimale a quatre decimales,
     * depuis une SOMME de ratios DEJA mis a l'echelle (dix-milliemes) et un
     * COMPTE : FORMULE PARTAGEE par couvertureMoyenne() (compte = nombre de
     * pistes) et couvertureMoyenneParPorteur() (compte = nombre de pistes DE
     * CE PORTEUR), ECRITE UNE SEULE FOIS.
     *
     * @return array{valeur: string, numerateur: int, denominateur: int}
     */
    private function depuisSommeE4(int $sommeE4, int $compte): array
    {
        $dixMillemes = intdiv(2 * $sommeE4 + $compte, 2 * $compte);

        return ['valeur' => sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000), 'numerateur' => $sommeE4, 'denominateur' => $compte];
    }

    /**
     * @return array{id: int, code: string, raison_sociale: string, devise: string}
     */
    private function filialeResume(Filiale $filiale): array
    {
        return ['id' => $filiale->getKey(), 'code' => $filiale->code, 'raison_sociale' => $filiale->raison_sociale, 'devise' => $filiale->devise];
    }

    /**
     * ?equipe_id ABSENT : l'equipe du responsable_commercial appelant (API-
     * L7 EquipeIdFiltre) ; dg_filiale/dirigeant_groupe sans ?equipe_id ->
     * null (« toutes »). ?equipe_id PRESENT : l'equipe DESIGNEE, SEULEMENT
     * SI elle appartient a la filiale de contexte (sinon null, ce qui
     * produit un ensemble vide dans equipe() — jamais un 403, RG-06 le
     * reserve a X-Filiale-Id).
     */
    private function resoudreEquipeCible(Utilisateur $utilisateur, Filiale $filiale, ?int $equipeIdFiltre): ?Equipe
    {
        if ($equipeIdFiltre !== null) {
            return Equipe::query()->where('core_equipe.filiale_id', $filiale->getKey())->find($equipeIdFiltre);
        }

        if ($utilisateur->hasRole('responsable_commercial') && $utilisateur->equipe_id !== null) {
            return Equipe::query()->find($utilisateur->equipe_id);
        }

        return null;
    }

    /**
     * @param  array{du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return list<array{statut: string, nombre: int}>
     */
    private function pistesParStatutPourCommercial(Utilisateur $sujet, Filiale $filiale, array $filtres): array
    {
        $lignes = Piste::query()
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->where('archive', false)
            ->where(fn ($requete) => $this->contraintePorteurOuCoCommercial($requete, $sujet->getKey()))
            ->when($filtres['categorie_solution_id'] !== null, fn ($requete) => $requete->whereHas(
                'categoriesSolution',
                fn ($sous) => $sous->where('categorie_solution_id', $filtres['categorie_solution_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('created_at', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('created_at', '<=', $filtres['au']))
            ->selectRaw('statut, count(*) as nombre')
            ->groupBy('statut')
            ->toBase()
            ->get();

        return $lignes->map(fn ($ligne): array => ['statut' => $ligne->statut, 'nombre' => (int) $ligne->nombre])->values()->all();
    }

    /**
     * @return array{en_retard: int, du_jour: int, de_la_semaine: int}
     */
    private function compteursActions(Utilisateur $sujet, Filiale $filiale, Carbon $jourDeReference, Carbon $lundi, Carbon $dimanche): array
    {
        $ligne = ActionSuivi::query()
            ->where('suivi_action_suivi.filiale_id', $filiale->getKey())
            ->where('responsable_id', $sujet->getKey())
            ->whereIn('statut', ActionSuivi::STATUTS_OUVERTS)
            ->selectRaw(
                'coalesce(sum(case when echeance < ? then 1 else 0 end), 0) as en_retard, coalesce(sum(case when echeance = ? then 1 else 0 end), 0) as du_jour, coalesce(sum(case when echeance between ? and ? then 1 else 0 end), 0) as de_la_semaine',
                [$jourDeReference->toDateString(), $jourDeReference->toDateString(), $lundi->toDateString(), $dimanche->toDateString()]
            )
            ->toBase()
            ->first();

        return [
            'en_retard' => (int) ($ligne->en_retard ?? 0),
            'du_jour' => (int) ($ligne->du_jour ?? 0),
            'de_la_semaine' => (int) ($ligne->de_la_semaine ?? 0),
        ];
    }

    private function activitesDeLaSemaine(Utilisateur $sujet, Filiale $filiale, Carbon $lundi, Carbon $dimanche, ?int $typeActiviteId): int
    {
        return (int) Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->where('auteur_id', $sujet->getKey())
            ->whereBetween('date_heure', [$lundi, $dimanche])
            ->when($typeActiviteId !== null, fn ($requete) => $requete->where('type_activite_id', $typeActiviteId))
            ->count();
    }

    /**
     * @param  array{du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     */
    private function montantDevisEnCoursPourCommercial(Utilisateur $sujet, Filiale $filiale, array $filtres): int
    {
        return (int) Devis::query()
            ->where('core_devis.filiale_id', $filiale->getKey())
            ->whereIn('statut', ['en_validation', 'valide', 'emis'])
            ->whereHas('piste', fn ($requete) => $requete->where(fn ($sous) => $this->contraintePorteurOuCoCommercial($sous, $sujet->getKey())))
            ->when($filtres['categorie_solution_id'] !== null, fn ($requete) => $requete->whereHas(
                'piste.categoriesSolution',
                fn ($sous) => $sous->where('categorie_solution_id', $filtres['categorie_solution_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('date_emission', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('date_emission', '<=', $filtres['au']))
            ->sum('total_ht');
    }

    /**
     * ARB-L7-11 (RG-28, EF-13.4, EF-5.8) — SELF-SCOPE STRICT : le SERVICE
     * DEJA LIVRE Modules\Suivi\Services\ChargePortefeuille (ARB-L3-03) n'est
     * PAS REECRIT, il est rappele pour LE SEUL commercial sujet de cette
     * reponse. Aucune Policy d'encadrement n'est franchie : ChargePortefeuille
     * est un calcul pur (N identifiants -> N lignes), invoque ici APRES
     * l'autorisation DEJA POSEE par TableauDeBordPolicy::voirCommercial()
     * sur ce meme sujet pour toutes les autres grandeurs de cette reponse.
     * GET /suivi/portefeuilles/charge et ChargePortefeuillePolicy restent
     * INCHANGES : cet appel ne les traverse jamais.
     */
    private function comptesNonTravaillesPourCommercial(Utilisateur $sujet): int
    {
        $resultats = $this->chargePortefeuille->pourCommerciaux([$sujet->getKey()]);

        return $resultats[$sujet->getKey()]['comptes_non_travailles'] ?? 0;
    }

    /**
     * ARB-L7-12 — mes_pistes_recentes. ANTI-N+1 (ADR-L3-03) : UNE SEULE
     * requete groupee donne le classement des pistes (jointure sur une
     * sous-requete MAX(date_heure) GROUP BY piste_id), BORNEE A
     * self::NOMBRE_PISTES_RECENTES par un LIMIT SQL — jamais un tri PHP
     * suivi d'un array_slice sur l'ensemble complet du portefeuille.
     *
     * @return list<array{id: int, intitule: string, tiers: array{id: int, raison_sociale: string}, statut: string, montant_devis_courant: int|null, derniere_activite_le: string|null}>
     */
    private function mesPistesRecentes(Utilisateur $sujet, Filiale $filiale): array
    {
        $derniereActiviteParPiste = DB::table('core_activite')
            ->selectRaw('piste_id, MAX(date_heure) as derniere_activite')
            ->whereNotNull('piste_id')
            ->groupBy('piste_id');

        $lignes = Piste::query()
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->where('archive', false)
            ->where(fn ($requete) => $this->contraintePorteurOuCoCommercial($requete, $sujet->getKey()))
            ->join('core_tiers', 'core_tiers.id', '=', 'core_piste.tiers_id')
            ->leftJoinSub($derniereActiviteParPiste, 'derniere_activite_piste', 'derniere_activite_piste.piste_id', '=', 'core_piste.id')
            ->selectRaw('core_piste.id, core_piste.intitule, core_piste.statut, core_tiers.id as tiers_id, core_tiers.raison_sociale, derniere_activite_piste.derniere_activite, core_piste.created_at')
            ->orderByRaw('derniere_activite_piste.derniere_activite DESC, core_piste.created_at DESC, core_piste.id DESC')
            ->limit(self::NOMBRE_PISTES_RECENTES)
            ->toBase()
            ->get();

        if ($lignes->isEmpty()) {
            return [];
        }

        $pisteIds = $lignes->map(fn ($ligne): int => (int) $ligne->id)->all();
        $montantsParPiste = $this->montantsDevisCourantParPiste($pisteIds, $filiale);

        return $lignes->map(function ($ligne) use ($montantsParPiste): array {
            $pisteId = (int) $ligne->id;

            return [
                'id' => $pisteId,
                'intitule' => $ligne->intitule,
                'tiers' => ['id' => (int) $ligne->tiers_id, 'raison_sociale' => $ligne->raison_sociale],
                'statut' => $ligne->statut,
                'montant_devis_courant' => $montantsParPiste[$pisteId] ?? null,
                'derniere_activite_le' => $ligne->derniere_activite !== null ? Carbon::parse($ligne->derniere_activite)->toDateString() : null,
            ];
        })->values()->all();
    }

    /**
     * ARB-L7-12 — « devis courant » d'une piste : le devis NON BROUILLON le
     * plus RECEMMENT CREE (created_at DESC, id DESC), PAS necessairement
     * celui dont date_emission est la plus recente (date_emission reste
     * NULL avant l'emission effective, Core\Services\EmissionDevis). UNE
     * SEULE requete DISTINCT ON (piste_id), PostgreSQL, sur les (au plus
     * self::NOMBRE_PISTES_RECENTES) identifiants deja retenus — jamais une
     * requete de devis par piste.
     *
     * @param  list<int>  $pisteIds
     * @return array<int, int>
     */
    private function montantsDevisCourantParPiste(array $pisteIds, Filiale $filiale): array
    {
        $lignes = Devis::query()
            ->where('core_devis.filiale_id', $filiale->getKey())
            ->whereIn('piste_id', $pisteIds)
            ->where('statut', '<>', 'brouillon')
            ->select(['piste_id', 'total_ht'])
            ->orderByRaw('piste_id, created_at DESC, id DESC')
            ->toBase()
            ->get();

        $parPiste = [];
        foreach ($lignes as $ligne) {
            $pisteId = (int) $ligne->piste_id;
            $parPiste[$pisteId] ??= (int) $ligne->total_ht;
        }

        return $parPiste;
    }

    /**
     * RG-02, EF-7.2 — UNION porteur_id (colonne denormalisee) et
     * co-commercial ACTIF (core_affectation_piste, role='co_commercial',
     * date_fin NULL) : MEME PREDICAT que Modules\Core\Models\Piste::
     * estCoCommercial(), applique EN SQL plutot qu'en memoire pour rester
     * en UNE requete groupee.
     */
    /**
     * @param  Builder<Piste>  $requete
     * @return Builder<Piste>
     */
    private function contraintePorteurOuCoCommercial(Builder $requete, int $sujetId): Builder
    {
        return $requete->where('porteur_id', $sujetId)
            ->orWhereExists(function ($sous) use ($sujetId): void {
                $sous->selectRaw('1')
                    ->from('core_affectation_piste')
                    ->whereColumn('core_affectation_piste.piste_id', 'core_piste.id')
                    ->where('core_affectation_piste.utilisateur_id', $sujetId)
                    ->where('core_affectation_piste.role', 'co_commercial')
                    ->whereNull('core_affectation_piste.date_fin');
            });
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, 12/10/2026) : QUATRE PARAMETRES
     * SUPPLEMENTAIRES, chacun deja le resultat d'UNE requete groupee sur
     * $membres calculee UNE SEULE FOIS par equipe() — cette methode ne fait
     * QUE DE LA LECTURE DE TABLEAU PHP pour ces quatre champs, AUCUNE
     * requete SQL de plus n'y est ajoutee.
     *
     * @param  Collection<int, Utilisateur>  $membres
     * @param  array{du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     * @param  array<int, array{comptes_actifs: int, montant_potentiel_total: int, comptes_non_travailles: int, actions_en_retard: int}>  $chargeParCommercial
     * @param  array<int, array{nombre: int, montant_total_ht: int}>  $devisEmisParMembre
     * @param  array<int, int>  $pistesActivesParMembre
     * @param  array<int, int>  $actionsEnRetardParMembre
     * @param  array<int, string>  $dynamiqueParMembre
     * @param  array<int, array{valeur: string|null, numerateur: int, denominateur: int}>  $tauxTransformationParMembre
     * @return list<array{commercial: array{id: int, nom: string, prenom: string}, total: int, par_type: list<array{type_activite: array{id: int, libelle: string}, nombre: int}>, portefeuille: int, actions_en_retard: int, pistes_actives: int, devis_emis: array{nombre: int, montant_total_ht: int}, dynamique: string, taux_transformation: array{valeur: string|null, numerateur: int, denominateur: int}}>
     */
    private function activitesParCommercial(
        Collection $membres,
        Filiale $filiale,
        array $filtres,
        array $chargeParCommercial = [],
        array $devisEmisParMembre = [],
        array $pistesActivesParMembre = [],
        array $actionsEnRetardParMembre = [],
        array $dynamiqueParMembre = [],
        array $tauxTransformationParMembre = [],
        array $equipesParId = [],
    ): array {
        $membreIds = $membres->pluck('id')->all();

        if ($membreIds === []) {
            return [];
        }

        $lignes = Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->whereIn('auteur_id', $membreIds)
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('date_heure', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('date_heure', '<=', $filtres['au']))
            ->when($filtres['type_activite_id'] !== null, fn ($requete) => $requete->where('type_activite_id', $filtres['type_activite_id']))
            ->join('core_type_activite', 'core_type_activite.id', '=', 'core_activite.type_activite_id')
            ->selectRaw('core_activite.auteur_id, core_activite.type_activite_id, core_type_activite.libelle, count(*) as nombre')
            ->groupBy('core_activite.auteur_id', 'core_activite.type_activite_id', 'core_type_activite.libelle')
            ->get();

        $parAuteur = $lignes->groupBy('auteur_id');
        $tauxVide = ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];

        return $membres->map(function (Utilisateur $membre) use (
            $parAuteur,
            $chargeParCommercial,
            $devisEmisParMembre,
            $pistesActivesParMembre,
            $actionsEnRetardParMembre,
            $dynamiqueParMembre,
            $tauxTransformationParMembre,
            $tauxVide,
            $equipesParId,
        ): array {
            $id = $membre->getKey();
            $lignesDuMembre = $parAuteur->get($id, collect());

            $parType = $lignesDuMembre->map(fn ($ligne): array => [
                'type_activite' => ['id' => (int) $ligne->type_activite_id, 'libelle' => $ligne->libelle],
                'nombre' => (int) $ligne->nombre,
            ])->values()->all();

            return [
                // Audit du 2026-12-03 (page équipe) — email ajouté : la
                // colonne "E-mail" de l'écran équipe n'avait aucune source
                // réelle (ni ici ni dans le ->get() de equipe() ci-dessus).
                'commercial' => ['id' => $id, 'nom' => $membre->nom, 'prenom' => $membre->prenom, 'email' => $membre->email],
                'total' => (int) $lignesDuMembre->sum('nombre'),
                'par_type' => $parType,
                'portefeuille' => $chargeParCommercial[$id]['comptes_actifs'] ?? 0,
                'actions_en_retard' => $actionsEnRetardParMembre[$id] ?? 0,
                'pistes_actives' => $pistesActivesParMembre[$id] ?? 0,
                'devis_emis' => $devisEmisParMembre[$id] ?? ['nombre' => 0, 'montant_total_ht' => 0],
                // ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
                // utilisateur explicite, docs/decisions.md).
                'dynamique' => $dynamiqueParMembre[$id] ?? 'stable',
                'taux_transformation' => $tauxTransformationParMembre[$id] ?? $tauxVide,
                // ADDENDUM (2026-12-07, composition) — null si le commercial
                // n'est rattache a aucune equipe (equipe_id nullable sur
                // core_utilisateur) OU si son equipe_id pointe vers une
                // equipe inactive (absente de $equipesParId, filtre actif=true).
                'equipe' => $equipesParId[$membre->equipe_id] ?? null,
            ];
        })->values()->all();
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, 12/10/2026) : LE TOTAL EQUIPE EST
     * INCHANGE (meme ensemble, meme valeur qu'avant cette mission), mais il
     * est desormais derive d'UNE SEULE requete groupee PAR porteur_id (via
     * une jointure sur core_piste, remplacant le whereHas precedent qui ne
     * pouvait pas exposer porteur_id au SELECT/GROUP BY) plutot que d'un
     * agregat non groupe : 'total' est la SOMME des lignes groupees, jamais
     * un deuxieme calcul independant (meme doctrine que
     * TotauxConsolidationSuivi). AUCUNE requete supplementaire n'est ajoutee
     * pour obtenir la ventilation par commercial.
     *
     * @param  list<int>  $membreIds
     * @param  array{du: string|null, au: string|null}  $filtres
     * @return array{total: array{nombre: int, montant_total_ht: int}, par_membre: array<int, array{nombre: int, montant_total_ht: int}>}
     */
    private function devisEmisPourMembres(array $membreIds, Filiale $filiale, array $filtres): array
    {
        if ($membreIds === []) {
            return ['total' => ['nombre' => 0, 'montant_total_ht' => 0], 'par_membre' => []];
        }

        $lignes = Devis::query()
            ->where('core_devis.filiale_id', $filiale->getKey())
            ->whereNotNull('date_emission')
            ->join('core_piste', 'core_piste.id', '=', 'core_devis.piste_id')
            ->whereIn('core_piste.porteur_id', $membreIds)
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('date_emission', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('date_emission', '<=', $filtres['au']))
            ->selectRaw('core_piste.porteur_id, count(*) as nombre, coalesce(sum(core_devis.total_ht), 0) as montant_total_ht')
            ->groupBy('core_piste.porteur_id')
            ->toBase()
            ->get();

        $parMembre = [];
        $totalNombre = 0;
        $totalMontant = 0;

        foreach ($lignes as $ligne) {
            $nombre = (int) $ligne->nombre;
            $montant = (int) $ligne->montant_total_ht;

            $parMembre[(int) $ligne->porteur_id] = ['nombre' => $nombre, 'montant_total_ht' => $montant];
            $totalNombre += $nombre;
            $totalMontant += $montant;
        }

        return [
            'total' => ['nombre' => $totalNombre, 'montant_total_ht' => $totalMontant],
            'par_membre' => $parMembre,
        ];
    }

    /**
     * RG-17, EF-13.4 — LE COMPTEUR RESTE LA SEULE VERITE POUR QUI NE VEUT
     * QUE LE TOTAL (ARB-L7-04, decision NON ANNULEE). Piste NON ARCHIVEE de
     * statut 'qualification', 'en_cours', 'offre_emise' ou 'negociation'
     * dont la derniere activite est anterieure de plus de seuil_jours au
     * jour de reference, OU qui n'a aucune activite et dont la creation
     * l'est.
     *
     * ADDENDUM (mission BACKEND-suivi, 12/10/2026) : 'liste' COMPLETE
     * ARB-L7-04, ELLE NE L'ANNULE PAS. ARB-L7-04 refusait une liste NON
     * BORNEE (potentiellement des centaines de lignes) ; celle-ci EST
     * BORNEE PAR CONSTRUCTION a self::NOMBRE_PISTES_RECENTES, exactement
     * comme mes_pistes_recentes (ARB-L7-12). DEUX requetes au lieu d'une
     * (le compte total, puis au plus cinq lignes), TOUTES DEUX bornees par
     * $membreIds et non par le volume de pistes dormantes : le nombre de
     * requetes reste CONSTANT quel que soit l'effectif de l'equipe ou le
     * nombre de pistes dormantes.
     *
     * @param  list<int>  $membreIds
     * @return array{nombre: int, seuil_jours: int, liste: list<array{id: int, intitule: string, tiers: array{id: int, raison_sociale: string}, commercial: array{id: int, nom: string, prenom: string}, derniere_activite_le: string|null}>}
     */
    private function pistesDormantesPourMembres(array $membreIds, Filiale $filiale): array
    {
        $seuilJours = $this->parametres->delaiPisteDormanteJours($filiale->getKey());
        $limite = Carbon::now()->subDays($seuilJours);

        if ($membreIds === []) {
            return ['nombre' => 0, 'seuil_jours' => $seuilJours, 'liste' => []];
        }

        $requeteDormantes = fn (): Builder => Piste::query()
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->where('core_piste.archive', false)
            ->whereIn('core_piste.porteur_id', $membreIds)
            ->whereIn('core_piste.statut', ['qualification', 'en_cours', 'offre_emise', 'negociation'])
            ->where(function ($requete) use ($limite): void {
                $requete->where(function ($sous) use ($limite): void {
                    $sous->whereNotExists(function ($activites): void {
                        $activites->selectRaw('1')->from('core_activite')->whereColumn('core_activite.piste_id', 'core_piste.id');
                    })->where('core_piste.created_at', '<', $limite);
                })->orWhereExists(function ($activites) use ($limite): void {
                    $activites->selectRaw('1')
                        ->from('core_activite')
                        ->whereColumn('core_activite.piste_id', 'core_piste.id')
                        ->havingRaw('max(core_activite.date_heure) < ?', [$limite])
                        ->groupBy('core_activite.piste_id');
                });
            });

        $nombre = $requeteDormantes()->count();

        $derniereActiviteParPiste = DB::table('core_activite')
            ->selectRaw('piste_id, MAX(date_heure) as derniere_activite')
            ->whereNotNull('piste_id')
            ->groupBy('piste_id');

        $lignes = $requeteDormantes()
            ->join('core_tiers', 'core_tiers.id', '=', 'core_piste.tiers_id')
            ->join('core_utilisateur', 'core_utilisateur.id', '=', 'core_piste.porteur_id')
            ->leftJoinSub($derniereActiviteParPiste, 'derniere_activite_piste', 'derniere_activite_piste.piste_id', '=', 'core_piste.id')
            ->selectRaw('core_piste.id, core_piste.intitule, core_tiers.id as tiers_id, core_tiers.raison_sociale, core_utilisateur.id as commercial_id, core_utilisateur.nom, core_utilisateur.prenom, derniere_activite_piste.derniere_activite')
            // LES PLUS DORMANTES D'ABORD : une piste SANS AUCUNE activite
            // (derniere_activite NULL) est AU MOINS AUSSI dormante qu'une
            // piste dont la derniere activite est ancienne — NULLS FIRST,
            // departagee par la date de creation la plus ancienne.
            ->orderByRaw('derniere_activite_piste.derniere_activite ASC, core_piste.created_at ASC, core_piste.id ASC')
            ->limit(self::NOMBRE_PISTES_RECENTES)
            ->toBase()
            ->get();

        $liste = $lignes->map(fn ($ligne): array => [
            'id' => (int) $ligne->id,
            'intitule' => $ligne->intitule,
            'tiers' => ['id' => (int) $ligne->tiers_id, 'raison_sociale' => $ligne->raison_sociale],
            'commercial' => ['id' => (int) $ligne->commercial_id, 'nom' => $ligne->nom, 'prenom' => $ligne->prenom],
            'derniere_activite_le' => $ligne->derniere_activite !== null ? Carbon::parse($ligne->derniere_activite)->toDateString() : null,
        ])->values()->all();

        return ['nombre' => $nombre, 'seuil_jours' => $seuilJours, 'liste' => $liste];
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, 12/10/2026) — pistes_par_statut
     * (EQUIPE) et pistes_actives (PAR COMMERCIAL) d'activites_par_commercial
     * DERIVENT DE LA MEME REQUETE groupee PAR porteur_id ET PAR statut : le
     * cumul par statut (toutes lignes confondues) donne pistes_par_statut,
     * et la somme des statuts NON TERMINAUX (hors 'gagnee', 'perdue',
     * 'abandonnee') par porteur_id donne pistes_actives. GENERALISE
     * pistesParStatutPourCommercial() a une LISTE de commerciaux plutot qu'a
     * un seul $sujet — MEME PERIMETRE que l'EF-12.2 : PORTEUR SEUL
     * (porteur_id), contrairement a contraintePorteurOuCoCommercial()
     * utilisee par commercial(), qui inclut aussi le co-commercial actif —
     * CE N'EST PAS LE MEME PERIMETRE ET CE N'EST PAS UN OUBLI : EF-12.2 ne
     * demande que le porteur.
     *
     * @param  list<int>  $membreIds
     * @param  array{du: string|null, au: string|null, type_activite_id: int|null, categorie_solution_id: int|null}  $filtres
     * @return array{par_statut: list<array{statut: string, nombre: int}>, actives_par_membre: array<int, int>}
     */
    private function pistesParStatutEtActivesParMembres(array $membreIds, Filiale $filiale, array $filtres): array
    {
        if ($membreIds === []) {
            return ['par_statut' => [], 'actives_par_membre' => []];
        }

        $statutsTerminaux = ['gagnee', 'perdue', 'abandonnee'];

        $lignes = Piste::query()
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->where('archive', false)
            ->whereIn('porteur_id', $membreIds)
            ->when($filtres['categorie_solution_id'] !== null, fn ($requete) => $requete->whereHas(
                'categoriesSolution',
                fn ($sous) => $sous->where('categorie_solution_id', $filtres['categorie_solution_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('created_at', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('created_at', '<=', $filtres['au']))
            ->selectRaw('porteur_id, statut, count(*) as nombre')
            ->groupBy('porteur_id', 'statut')
            ->toBase()
            ->get();

        $parStatutCumule = [];
        $activesParMembre = [];

        foreach ($lignes as $ligne) {
            $statut = $ligne->statut;
            $nombre = (int) $ligne->nombre;
            $porteurId = (int) $ligne->porteur_id;

            $parStatutCumule[$statut] = ($parStatutCumule[$statut] ?? 0) + $nombre;

            if (! in_array($statut, $statutsTerminaux, true)) {
                $activesParMembre[$porteurId] = ($activesParMembre[$porteurId] ?? 0) + $nombre;
            }
        }

        $parStatut = [];

        foreach ($parStatutCumule as $statut => $nombre) {
            $parStatut[] = ['statut' => $statut, 'nombre' => $nombre];
        }

        return ['par_statut' => $parStatut, 'actives_par_membre' => $activesParMembre];
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, 12/10/2026) — meme definition que
     * RG-12 (ActionSuivi::STATUTS_OUVERTS, Suivi\Services\ChargePortefeuille
     * ::agregerActionsEnRetard()), MAIS GROUPEE PAR responsable_id sur TOUT
     * $membreIds EN UNE SEULE REQUETE : ChargePortefeuille::pourCommerciaux()
     * N'EST PAS REUTILISE ICI parce qu'il recalculerait aussi
     * comptes_actifs/montant_potentiel_total/comptes_non_travailles par une
     * DEUXIEME requete sur suivi_affectation_compte deja faite par ailleurs
     * dans equipe() — ce serait deux requetes la ou une seule, ciblee sur la
     * seule grandeur manquante, suffit.
     *
     * @param  list<int>  $membreIds
     * @return array<int, int>
     */
    private function actionsEnRetardParMembres(array $membreIds, Filiale $filiale, Carbon $jourDeReference): array
    {
        if ($membreIds === []) {
            return [];
        }

        $lignes = ActionSuivi::query()
            ->where('suivi_action_suivi.filiale_id', $filiale->getKey())
            ->whereIn('responsable_id', $membreIds)
            ->whereIn('statut', ActionSuivi::STATUTS_OUVERTS)
            ->where('echeance', '<', $jourDeReference->toDateString())
            ->selectRaw('responsable_id, count(*) as nombre')
            ->groupBy('responsable_id')
            ->toBase()
            ->get();

        $parMembre = [];

        foreach ($lignes as $ligne) {
            $parMembre[(int) $ligne->responsable_id] = (int) $ligne->nombre;
        }

        return $parMembre;
    }

    /**
     * ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
     * utilisateur explicite, docs/decisions.md) —
     * ActivitesParCommercial.dynamique : GENERALISE EXACTEMENT
     * tendanceDepuis() (MEME SEUILS +-15 %, MEME comparaison croisee
     * entiere, AUCUNE DEUXIEME FORMULE DE TENDANCE) a une LISTE de
     * commerciaux plutot qu'au seul sujet d'une fiche individuelle : UNE
     * SEULE requete groupee PAR auteur_id (semaine civile courante vs somme
     * des quatre semaines civiles PRECEDENTES, deux COUNT() FILTER dans la
     * MEME requete), jamais une requete par membre.
     *
     * @param  list<int>  $membreIds
     * @return array<int, string>
     */
    private function dynamiqueParMembres(array $membreIds, Filiale $filiale, Carbon $jourDeReference): array
    {
        if ($membreIds === []) {
            return [];
        }

        $lundiCourant = $jourDeReference->copy()->startOfWeek(Carbon::MONDAY);
        $dimancheCourant = $lundiCourant->copy()->addDays(6)->endOfDay();
        $debut4Semaines = $lundiCourant->copy()->subWeeks(4);
        $finPeriodePrecedente = $lundiCourant->copy()->subSecond();

        $lignes = Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->whereIn('core_activite.auteur_id', $membreIds)
            ->whereBetween('core_activite.date_heure', [$debut4Semaines, $dimancheCourant])
            ->selectRaw(
                'core_activite.auteur_id, '.
                'coalesce(sum(case when core_activite.date_heure between ? and ? then 1 else 0 end), 0) as actuel, '.
                'coalesce(sum(case when core_activite.date_heure between ? and ? then 1 else 0 end), 0) as precedent',
                [$lundiCourant, $dimancheCourant, $debut4Semaines, $finPeriodePrecedente]
            )
            ->groupBy('core_activite.auteur_id')
            ->toBase()
            ->get();

        $resultat = [];

        foreach ($lignes as $ligne) {
            $resultat[(int) $ligne->auteur_id] = $this->tendanceDepuis((int) $ligne->actuel, (int) $ligne->precedent);
        }

        // Membre SANS AUCUNE activite sur ces deux fenetres : actuel=0,
        // precedent=0 -> tendanceDepuis(0, 0) = 'stable', JAMAIS une cle
        // absente (meme philosophie que ChargePortefeuille::pourCommerciaux()).
        foreach ($membreIds as $membreId) {
            $resultat[$membreId] ??= $this->tendanceDepuis(0, 0);
        }

        return $resultat;
    }

    /**
     * ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
     * utilisateur explicite, docs/decisions.md) —
     * TableauBordEquipeSuivi.pipeline_par_statut ET .pistes_a_fort_enjeu :
     * scopes au MEME $membreIds QUE pistes_par_statut (porteur_id SEUL, PAS
     * le co-commercial — meme perimetre strict qu'EF-12.2). PARTAGENT LA
     * MEME sous-requete devisCourantParPiste (ARB-L7-02 : DISTINCT ON
     * (piste_id) ORDER BY created_at DESC, id DESC, statut <> 'brouillon',
     * MEME DEFINITION QUE montantsDevisCourantParPiste() ci-dessus) : TROIS
     * requetes au total (le montant par statut groupee, le TOP 5 trie par
     * montant, la derniere activite des cinq pistes retenues), AUCUNE
     * requete independante par piste.
     *
     * @param  list<int>  $membreIds
     * @return array{pipeline_par_statut: list<array{statut: string, nombre: int, montant_devis_actif: int}>, pistes_a_fort_enjeu: list<array{id: int, intitule: string, tiers: array{id: int, raison_sociale: string}, statut: string, montant_devis_courant: int|null, derniere_activite_le: string|null}>}
     */
    private function pipelineEtPistesFortEnjeuParMembres(array $membreIds, Filiale $filiale): array
    {
        if ($membreIds === []) {
            return ['pipeline_par_statut' => [], 'pistes_a_fort_enjeu' => []];
        }

        $devisCourantParPiste = fn () => DB::query()
            ->fromSub(
                Devis::query()
                    ->where('core_devis.filiale_id', $filiale->getKey())
                    ->where('statut', '<>', 'brouillon')
                    ->selectRaw('piste_id, total_ht, ROW_NUMBER() OVER (PARTITION BY piste_id ORDER BY created_at DESC, id DESC) as rn'),
                'devis_classes'
            )
            ->where('rn', 1)
            ->select(['piste_id', 'total_ht']);

        $lignesPipeline = Piste::query()
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->where('core_piste.archive', false)
            ->whereIn('core_piste.porteur_id', $membreIds)
            ->leftJoinSub($devisCourantParPiste(), 'devis_courant_piste', 'devis_courant_piste.piste_id', '=', 'core_piste.id')
            ->selectRaw('core_piste.statut, count(*) as nombre, coalesce(sum(devis_courant_piste.total_ht), 0) as montant')
            ->groupBy('core_piste.statut')
            ->toBase()
            ->get();

        $pipelineParStatut = $lignesPipeline->map(fn ($ligne): array => [
            'statut' => $ligne->statut,
            'nombre' => (int) $ligne->nombre,
            'montant_devis_actif' => (int) $ligne->montant,
        ])->values()->all();

        $lignesFortEnjeu = Piste::query()
            ->where('core_piste.filiale_id', $filiale->getKey())
            ->where('core_piste.archive', false)
            ->whereIn('core_piste.porteur_id', $membreIds)
            ->join('core_tiers', 'core_tiers.id', '=', 'core_piste.tiers_id')
            ->leftJoinSub($devisCourantParPiste(), 'devis_courant_piste', 'devis_courant_piste.piste_id', '=', 'core_piste.id')
            ->selectRaw(
                'core_piste.id, core_piste.intitule, core_piste.statut, core_tiers.id as tiers_id, core_tiers.raison_sociale, '.
                'devis_courant_piste.total_ht as montant_devis_courant'
            )
            ->orderByRaw('devis_courant_piste.total_ht DESC, core_piste.id DESC')
            ->limit(self::NOMBRE_PISTES_RECENTES)
            ->toBase()
            ->get();

        $pisteIds = $lignesFortEnjeu->map(fn ($ligne): int => (int) $ligne->id)->all();

        $derniereActiviteParPiste = $pisteIds === [] ? collect() : DB::table('core_activite')
            ->selectRaw('piste_id, MAX(date_heure) as derniere_activite')
            ->whereIn('piste_id', $pisteIds)
            ->groupBy('piste_id')
            ->get()
            ->keyBy('piste_id');

        $pistesFortEnjeu = $lignesFortEnjeu->map(function ($ligne) use ($derniereActiviteParPiste): array {
            $derniereActivite = $derniereActiviteParPiste->get((int) $ligne->id);

            return [
                'id' => (int) $ligne->id,
                'intitule' => $ligne->intitule,
                'tiers' => ['id' => (int) $ligne->tiers_id, 'raison_sociale' => $ligne->raison_sociale],
                'statut' => $ligne->statut,
                'montant_devis_courant' => $ligne->montant_devis_courant !== null ? (int) $ligne->montant_devis_courant : null,
                'derniere_activite_le' => $derniereActivite !== null ? Carbon::parse($derniereActivite->derniere_activite)->toDateString() : null,
            ];
        })->values()->all();

        return ['pipeline_par_statut' => $pipelineParStatut, 'pistes_a_fort_enjeu' => $pistesFortEnjeu];
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, 12/10/2026) — RG-28, EF-5.8. Au plus
     * self::NOMBRE_PISTES_RECENTES comptes de suivi_affectation_compte
     * ACTIFS des $membreIds dont le tiers n'a enregistre AUCUNE
     * core_activite depuis le seuil PARAMETRE PAR FILIALE : LA MEME
     * EXPRESSION DE SEUIL QUE Suivi\Services\ChargePortefeuille
     * ::expressionSeuilNonTravaille() EST REUTILISEE (visibilite elargie a
     * public sur ce SEUL service DEJA LIVRE, AUCUNE logique n'y est
     * dupliquee), jamais une constante codee en dur. TRIEE PAR DATE
     * D'AFFECTATION (created_at) LA PLUS ANCIENNE D'ABORD : les comptes non
     * travailles depuis le plus longtemps en tete.
     *
     * @param  list<int>  $membreIds
     * @return list<array{affectation_id: int, tiers: array{id: int, raison_sociale: string}, commercial: array{id: int, nom: string, prenom: string}, affecte_depuis_le: string}>
     */
    private function comptesNonTravaillesListePourMembres(array $membreIds, Filiale $filiale): array
    {
        if ($membreIds === []) {
            return [];
        }

        [$expressionSeuil, $bindingsSeuil] = $this->chargePortefeuille->expressionSeuilNonTravaille([$filiale->getKey()]);

        $lignes = AffectationCompte::query()
            ->where('suivi_affectation_compte.filiale_id', $filiale->getKey())
            // PAS scopeActives() ICI : whereIn('statut', ...) sans
            // qualification devient AMBIGU des que la requete joint
            // core_tiers/core.utilisateur (qui portent eux aussi une
            // colonne statut) — meme regle (ADR-L3-05/07, STATUTS_ACTIFS),
            // qualifiee pour rester correcte apres les deux JOIN ci-dessous.
            ->whereIn('suivi_affectation_compte.statut', AffectationCompte::STATUTS_ACTIFS)
            ->whereIn('suivi_affectation_compte.commercial_id', $membreIds)
            ->join('core_tiers', 'core_tiers.id', '=', 'suivi_affectation_compte.tiers_id')
            ->join('core_utilisateur', 'core_utilisateur.id', '=', 'suivi_affectation_compte.commercial_id')
            ->whereRaw(
                "NOT EXISTS (
                    SELECT 1 FROM core_activite act
                    WHERE act.tiers_id = suivi_affectation_compte.tiers_id
                      AND act.date_heure >= {$expressionSeuil}
                )",
                $bindingsSeuil
            )
            ->selectRaw(
                'suivi_affectation_compte.id as affectation_id, suivi_affectation_compte.created_at as affecte_depuis_le, '.
                'core_tiers.id as tiers_id, core_tiers.raison_sociale, '.
                'core_utilisateur.id as commercial_id, core_utilisateur.nom, core_utilisateur.prenom'
            )
            ->orderBy('suivi_affectation_compte.created_at')
            ->limit(self::NOMBRE_PISTES_RECENTES)
            ->toBase()
            ->get();

        return $lignes->map(fn ($ligne): array => [
            'affectation_id' => (int) $ligne->affectation_id,
            'tiers' => ['id' => (int) $ligne->tiers_id, 'raison_sociale' => $ligne->raison_sociale],
            'commercial' => ['id' => (int) $ligne->commercial_id, 'nom' => $ligne->nom, 'prenom' => $ligne->prenom],
            'affecte_depuis_le' => Carbon::parse($ligne->affecte_depuis_le)->toDateString(),
        ])->values()->all();
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, 12/10/2026) — RG-25, ADR-L2-04
     * (AMB-L2-03), Core\Services\ConversionTiers. UNE DEMANDE de conversion
     * EN ATTENTE est une ligne core_historique_statut_tiers a nouveau_statut
     * = 'client' ET valide_par NULL (lecture pure, AUCUNE nouvelle regle de
     * conversion n'est inventee ici).
     *
     * PERIMETRE EQUIPE : created_by DE LA LIGNE D'HISTORIQUE DANS
     * $membreIds — C'EST LE COMMERCIAL QUI A FAIT LA DEMANDE
     * (ConversionTiers::demander() ecrit created_by = auteur->getKey()),
     * PAS tiers.titulaire_id. DECISION PRISE ICI ET DOCUMENTEE PLUTOT QUE
     * DEVINEE : les deux colonnes peuvent diverger en theorie (un commercial
     * pourrait demander la conversion d'un tiers dont il n'est pas le
     * titulaire actif), et c'est LE DEMANDEUR, pas le detenteur du
     * portefeuille, que « conversions a valider par l'equipe » designe dans
     * la maquette — meme logique que actions_en_retard, groupe par
     * responsable_id et non par le portefeuille du compte.
     *
     * Au plus self::NOMBRE_PISTES_RECENTES lignes, TRIEES PAR DATE DE
     * DEMANDE (date) LA PLUS ANCIENNE D'ABORD.
     *
     * @param  list<int>  $membreIds
     * @return list<array{historique_id: int, tiers: array{id: int, raison_sociale: string}, demande_le: string, demande_par: array{id: int, nom: string, prenom: string}}>
     */
    private function conversionsEnAttentePourMembres(array $membreIds, Filiale $filiale): array
    {
        if ($membreIds === []) {
            return [];
        }

        $lignes = HistoriqueStatutTiers::query()
            ->where('core_historique_statut_tiers.filiale_id', $filiale->getKey())
            ->where('core_historique_statut_tiers.nouveau_statut', 'client')
            ->whereNull('core_historique_statut_tiers.valide_par')
            ->whereIn('core_historique_statut_tiers.created_by', $membreIds)
            ->join('core_tiers', 'core_tiers.id', '=', 'core_historique_statut_tiers.tiers_id')
            ->join('core_utilisateur', 'core_utilisateur.id', '=', 'core_historique_statut_tiers.created_by')
            ->selectRaw(
                'core_historique_statut_tiers.id as historique_id, core_historique_statut_tiers.date as demande_le, '.
                'core_tiers.id as tiers_id, core_tiers.raison_sociale, '.
                'core_utilisateur.id as demandeur_id, core_utilisateur.nom, core_utilisateur.prenom'
            )
            ->orderBy('core_historique_statut_tiers.date')
            ->limit(self::NOMBRE_PISTES_RECENTES)
            ->toBase()
            ->get();

        return $lignes->map(fn ($ligne): array => [
            'historique_id' => (int) $ligne->historique_id,
            'tiers' => ['id' => (int) $ligne->tiers_id, 'raison_sociale' => $ligne->raison_sociale],
            'demande_le' => Carbon::parse($ligne->demande_le)->toDateString(),
            'demande_par' => ['id' => (int) $ligne->demandeur_id, 'nom' => $ligne->nom, 'prenom' => $ligne->prenom],
        ])->values()->all();
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, 13/10/2026, ecran groupe) —
     * 'evolution_mensuelle' AJOUTE AU NIVEAU RACINE : PROXY DIRECT vers
     * Modules\Core\Services\IndicateursCommerciaux::evolutionMensuelle(),
     * exactement comme evolutionMensuelleIndicateurs() ci-dessus — MEME
     * SOURCE (core_devis seul), AUCUN second calcul. Le resultat est expose
     * TEL QUEL : une LISTE de MoisEvolutionDevis (API-L7, schema deja
     * existant, REUTILISE SANS DUPLICATION), PAS enveloppe dans le schema
     * EvolutionMensuelleIndicateurs — celui-ci redoublerait jour_de_reference
     * et filiales_retenues, deja publies a la racine de CETTE reponse
     * (TableauBordGroupeSuivi). Equipe/commercial ne sont JAMAIS filtres ici
     * (null, null) : cette serie porte sur tout le perimetre effectif de la
     * consolidation groupe, pas sur une equipe.
     *
     * QUATRE CHAMPS AJOUTES PAR FILIALE (donc a ligne()/ligneVide()/totaux(),
     * API-L7 LigneConsolidationSuivi) : commerciaux, portefeuille,
     * actions_en_retard, nouveaux_clients — voir donneesBrutesParFiliale()
     * et les quatre requetes groupees qu'elle appelle desormais.
     *
     * @param  array{filiale_id: list<int>|null, du: string|null, au: string|null, type_activite_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    /**
     * ADDENDUM (mission BI dirigeant_groupe, 13/10/2026, decision
     * utilisateur explicite — PAS une maquette) — API-L7 operationId=
     * classementCommerciauxSuivi, GET /suivi/tableaux-de-bord/
     * classement-commerciaux. Nouveau perimetre du role dirigeant_groupe,
     * repense pour superviser le FLUX FINANCIER et la PERFORMANCE
     * COMMERCIALE plutot que le detail operationnel (pistes/activites
     * individuelles) : « qui travaille le mieux, qui fait gagner le plus au
     * groupe », sur TOUT le perimetre de supervision (plusieurs filiales).
     *
     * MEME RESOLUTION DE PERIMETRE QUE groupe() (ARCHI-L7-ADDENDUM, ADR-L7-11,
     * MODELE REPRIS A LA LETTRE) : perimetreDeConsolidation->resoudre()
     * (perimetre de supervision INTERSECTE filialesActives(module='suivi')),
     * puis Filiale::query()->whereIn('id', $perimetreEffectif) EXPLICITE —
     * core_filiale est de nature ::Structure, son Global Scope
     * (filialesAutorisees()) serait TROP LARGE pour un compte cumule.
     *
     * TOUTES LES GRANDEURS SONT DES REQUETES GROUPEES SUR $commerciauxIds,
     * JAMAIS UNE REQUETE PAR COMMERCIAL (ADR-L3-03) : ChargePortefeuille::
     * pourCommerciaux() et Modules\Core\Services\IndicateursCommerciaux::
     * parPorteur() SONT REUTILISEES TELLES QUELLES (deja livrees et
     * testees). devisEmisParCommerciaux() et
     * montantDevisAccepteParCommerciaux() GENERALISENT devisEmisPourMembers()
     * (ci-dessus, bati pour UNE SEULE Filiale de contexte) AU PERIMETRE
     * MULTI-FILIALE de cette consolidation : whereIn('filiale_id',
     * $perimetreEffectif) remplace le where() sur une Filiale unique, reste
     * de la requete INCHANGE. montant_devis_accepte EST NOUVEAU (PAS encore
     * calcule ailleurs a ce niveau) : SOMME de core_devis.total_ht ou
     * statut = 'accepte', groupee par porteur_id — DOCUMENTE COMME TEL AU
     * CONTRAT (API-L7, LigneClassementCommercial.montant_devis_accepte), MAIS
     * NE PILOTE PLUS L'ORDRE DE 'classement' DEPUIS LE 14/10/2026 (voir
     * ADDENDUM ci-dessous).
     *
     * UN COMMERCIAL SANS AUCUNE DONNEE APPARAIT A ZERO PARTOUT, JAMAIS UNE
     * LIGNE ABSENTE (meme philosophie que ChargePortefeuille::
     * pourCommerciaux() : « un commercial sans portefeuille est
     * l'information cherchee »).
     *
     * DEUX DIVERGENCES SIGNALEES AU RAPPORT DE LIVRAISON, NI L'UNE NI
     * L'AUTRE TRANCHEE SEULE ICI : (1) parPorteur() calcule TROIS
     * indicateurs par appel (meme batch, aucun cout supplementaire), mais
     * SEUL taux_transformation est expose dans la ligne rendue —
     * remise_moyenne_consentie_taux n'apparait PAS dans l'objet demande par
     * cette mission, bien que son calcul soit mentionne au meme endroit ;
     * (2) couverture_decisionnelle_moyenne (suivi_spectre_piste) N'EST PAS
     * INCLUSE ICI, absente des huit champs explicitement nommes par cette
     * mission.
     *
     * ADDENDUM (14/10/2026, decision utilisateur explicite — reproduction
     * fidele de capture_groupe_classement_commerciaux.png, docs/
     * decisions.md, REMPLACE LA DECISION DU 13/10/2026 CI-DESSUS SUR LE TRI,
     * voir x-ruptures-de-compatibilite d'API-L7.json version 2.0.0) :
     * - score_global EST CALCULE PAR scoreGlobalParCommercial() CI-DESSOUS
     *   (formule publiee par la legende de la capture, VERIFIEE
     *   ARITHMETIQUEMENT SUR LES TREIZE LIGNES CHIFFREES) ET PILOTE
     *   DESORMAIS LE TRI DE 'classement', DECROISSANT (remplace
     *   montant_devis_accepte, qui reste un champ disponible mais ne trie
     *   plus rien) ;
     * - evolution_rang EST CALCULE PAR evolutionRangParCommercial()
     *   CI-DESSOUS, SUR LA FENETRE DE 30 JOURS GLISSANTS PRECEDENTE,
     *   CONTIGUE A LA FENETRE COURANTE (meme discipline que
     *   ficheCommerciale().evolution_30_jours) ;
     * - ?filiale_id (FilialeIdFiltre, meme composant partage que groupe())
     *   INTERSECTE DESORMAIS $perimetreEffectif, EXACTEMENT COMME groupe() —
     *   ABSENT auparavant (« AUCUN ?filiale_id ne vient l'intersecter »,
     *   CHANGE ICI).
     *
     * @param  array{filiale_id: list<int>|null, du: string|null, au: string|null}  $filtres
     * @return array<string, mixed>
     */
    public function classementCommerciaux(Utilisateur $utilisateur, array $filtres): array
    {
        $perimetre = $this->perimetreDeConsolidation->resoudre($utilisateur, 'suivi');

        // INTERSECTION, JAMAIS UN ELARGISSEMENT (ADDENDUM 14/10/2026, MEME
        // DOCTRINE QUE groupe()) : un ?filiale_id hors perimetre ne rend PAS
        // 403, il retrecit simplement $perimetreEffectif, eventuellement
        // jusqu'a [].
        $perimetreEffectif = $filtres['filiale_id'] === null
            ? $perimetre
            : array_values(array_intersect($perimetre, $filtres['filiale_id']));

        $jourDeReference = Carbon::now();

        $periode = ['du' => $filtres['du'], 'au' => $filtres['au'], 'jour_de_reference' => $jourDeReference->toDateString()];

        if ($perimetreEffectif === []) {
            return ['periode' => $periode, 'filiales_retenues' => 0, 'classement' => []];
        }

        // whereIn EXPLICITE, MEME RAISON QUE groupe() : core_filiale est de
        // nature ::Structure (Global Scope -> filialesAutorisees(), TROP
        // LARGE pour un compte cumulant admin_groupe et dirigeant_groupe).
        $filiales = Filiale::query()->whereIn('id', $perimetreEffectif)->get()->keyBy('id');

        // core_utilisateur N'A PAS de Global Scope de filiale (ADR-L1-04,
        // filiale_id nullable pour les comptes groupe) : le whereIn est donc
        // ICI LA SEULE restriction, pas un doublon d'un Global Scope deja
        // pose (meme remarque que comptesCommerciauxParFiliale() ci-dessus).
        // 'created_at' AJOUTE A LA SELECTION (ADDENDUM 14/10/2026) :
        // evolutionRangParCommercial() EN A BESOIN POUR DECIDER evolution_rang
        // = null (compte trop recent pour avoir existe dans la fenetre
        // precedente).
        $commerciaux = Utilisateur::query()
            ->whereIn('core_utilisateur.filiale_id', $perimetreEffectif)
            ->whereHas('roles', fn ($requete) => $requete->where('name', 'commercial'))
            ->orderBy('id')
            ->get(['id', 'nom', 'prenom', 'filiale_id', 'created_at']);

        $commerciauxIds = $commerciaux->pluck('id')->all();

        if ($commerciauxIds === []) {
            return ['periode' => $periode, 'filiales_retenues' => count($perimetreEffectif), 'classement' => []];
        }

        $filtresIndicateurs = ['equipe_id' => null, 'commercial_id' => null, 'du' => $filtres['du'], 'au' => $filtres['au']];

        // CINQ REQUETES GROUPEES AU TOTAL (pourCommerciaux : deux requetes
        // internes ; parPorteur : trois requetes internes ; plus les deux
        // ci-dessous), JAMAIS une requete par commercial.
        $chargeParCommercial = $this->chargePortefeuille->pourCommerciaux($commerciauxIds);
        $indicateursParPorteur = $this->indicateursCommerciaux->parPorteur($perimetreEffectif, $filtresIndicateurs, $commerciauxIds);
        $activitesTotalParAuteur = $this->activitesTotalParCommerciaux($commerciauxIds, $perimetreEffectif, $filtres);
        $devisEmisParPorteur = $this->devisEmisParCommerciaux($commerciauxIds, $perimetreEffectif, $filtres);
        $montantDevisAccepteParPorteur = $this->montantDevisAccepteParCommerciaux($commerciauxIds, $perimetreEffectif, $filtres);

        $scoreGlobalParCommercial = $this->scoreGlobalParCommercial($commerciauxIds, $devisEmisParPorteur, $indicateursParPorteur, $activitesTotalParAuteur);

        $tauxVide = ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];

        $lignes = $commerciaux->map(function (Utilisateur $commercial) use (
            $filiales,
            $chargeParCommercial,
            $indicateursParPorteur,
            $activitesTotalParAuteur,
            $devisEmisParPorteur,
            $montantDevisAccepteParPorteur,
            $scoreGlobalParCommercial,
            $tauxVide,
        ): array {
            $id = $commercial->getKey();
            $filiale = $filiales->get($commercial->filiale_id);

            return [
                'commercial' => ['id' => $id, 'nom' => $commercial->nom, 'prenom' => $commercial->prenom],
                'filiale' => $filiale === null ? null : ['id' => $filiale->getKey(), 'raison_sociale' => $filiale->raison_sociale],
                'score_global' => $scoreGlobalParCommercial[$id],
                'montant_devis_accepte' => $montantDevisAccepteParPorteur[$id] ?? 0,
                'devis_emis' => $devisEmisParPorteur[$id] ?? ['nombre' => 0, 'montant_total_ht' => 0],
                'taux_transformation' => $indicateursParPorteur[$id]['taux_transformation'] ?? $tauxVide,
                'portefeuille' => $chargeParCommercial[$id]['comptes_actifs'] ?? 0,
                'actions_en_retard' => $chargeParCommercial[$id]['actions_en_retard'] ?? 0,
                'comptes_non_travailles' => $chargeParCommercial[$id]['comptes_non_travailles'] ?? 0,
                'activites_total' => $activitesTotalParAuteur[$id] ?? 0,
            ];
        })->values()->all();

        // ADDENDUM 14/10/2026 : TRI PAR score_global DECROISSANT, REMPLACE
        // montant_devis_accepte DECROISSANT (x-ruptures-de-compatibilite
        // version 2.0.0). usort() EST STABLE DEPUIS PHP 8.0 : A SCORE EGAL,
        // L'ORDRE DE DEPART (id croissant, $commerciaux->orderBy('id'))
        // SERT DE DEPARTAGE DETERMINISTE.
        usort($lignes, static fn (array $a, array $b): int => $b['score_global'] <=> $a['score_global']);

        $rangActuelParCommercial = [];
        foreach ($lignes as $index => $ligne) {
            $rangActuelParCommercial[$ligne['commercial']['id']] = $index + 1;
        }

        // core_utilisateur.created_at EST NOT NULL EN BASE (CLAUDE.md : toute
        // table metier porte created_at/updated_at) : LE REPLI ?? $jourDeReference
        // EST UNE SECURITE STATIQUE POUR LARASTAN (Eloquent type la colonne
        // nullable), JAMAIS ATTEINTE EN PRATIQUE — SI ELLE L'ETAIT, TRAITER LE
        // COMPTE COMME « CREE A L'INSTANT » EST LE REPLI LE PLUS SUR (evolution_rang
        // rendra null plutot qu'un delta invente).
        $creeLeParCommercial = [];
        foreach ($commerciaux as $commercial) {
            $creeLeParCommercial[$commercial->getKey()] = $commercial->created_at ?? $jourDeReference;
        }

        $evolutionRangParCommercial = $this->evolutionRangParCommercial(
            $commerciauxIds,
            $perimetreEffectif,
            $filtres,
            $jourDeReference,
            $creeLeParCommercial,
            $rangActuelParCommercial,
        );

        foreach ($lignes as &$ligne) {
            $ligne['evolution_rang'] = $evolutionRangParCommercial[$ligne['commercial']['id']];
        }

        unset($ligne);

        return ['periode' => $periode, 'filiales_retenues' => count($perimetreEffectif), 'classement' => $lignes];
    }

    /**
     * ADDENDUM (14/10/2026, decision utilisateur explicite — reproduction
     * fidele de capture_groupe_classement_commerciaux.png, docs/
     * decisions.md) — score_global de classementCommerciaux() ET de
     * evolutionRangParCommercial() CI-DESSOUS (MEME FORMULE REUTILISEE,
     * AUCUNE SECONDE DEFINITION). FORMULE PUBLIEE PAR LA LEGENDE AFFICHEE EN
     * BAS DE LA CAPTURE ELLE-MEME ET VERIFIEE ARITHMETIQUEMENT SUR LES
     * TREIZE LIGNES CHIFFREES DE LA CAPTURE (pas seulement les trois mises
     * en avant) : score = 35 % devis_emis.montant_total_ht + 35 % taux_
     * transformation + 30 % activites_total, CHAQUE CRITERE RAPPORTE AU
     * MEILLEUR RESULTAT DU PERIMETRE CONSIDERE ($commerciauxIds, PAS UN
     * MAXIMUM THEORIQUE).
     *
     * ARITHMETIQUE ENTIERE DE BOUT EN BOUT (ADR-L7-09), AUCUN FLOTTANT PHP,
     * AUCUN round()/floor()/ceil() : chaque ratio est TRONQUE en dix-
     * milliemes (intdiv(valeur * 10000, max)), les poids 35/35/30 sont
     * appliques SUR CETTE BASE ENTIERE, et l'arrondi (DEMI SUPERIEUR, MEME
     * FORMULE GENERALE QUE Modules\Core\Services\IndicateursCommerciaux::
     * indicateurTaux(), intdiv(2n + d, 2d)) N'INTERVIENT QU'UNE SEULE FOIS,
     * A LA FIN — jamais un arrondi intermediaire sur chaque ratio.
     *
     * taux_transformation.valeur EST DEJA UN DIX-MILLIEME ARRONDI (chaine a
     * quatre decimales produite par indicateurTaux()) : PLUTOT QUE DE LA
     * REPARSER, ce calcul RECONSTRUIT LE MEME dix-millieme DIRECTEMENT
     * DEPUIS numerateur/denominateur AVEC LA MEME FORMULE EXACTE (aucune
     * conversion string -> float, aucun second arrondi divergent).
     *
     * UN COMMERCIAL SANS DEVIS EMIS (taux_transformation.denominateur = 0,
     * valeur null) RESTE CLASSE, SON RATIO DE TRANSFORMATION VAUT 0 (PAS
     * EXCLU DU CALCUL) : « un commercial sans devis emis reste classe, avec
     * un score reduit » (texte de la capture). SI LE MAXIMUM D'UN CRITERE
     * VAUT 0 SUR TOUT LE PERIMETRE CONSIDERE (aucun commercial n'a de devis
     * emis, par exemple), LE RATIO DE CE CRITERE VAUT 0 POUR TOUT LE MONDE —
     * DIVISION PAR ZERO EVITEE, JAMAIS UNE EXCEPTION, JAMAIS UN DEFAUT
     * ARBITRAIRE.
     *
     * @param  list<int>  $commerciauxIds
     * @param  array<int, array{nombre: int, montant_total_ht: int}>  $devisEmisParPorteur
     * @param  array<int, array{taux_transformation: array{valeur: string|null, numerateur: int, denominateur: int}}>  $indicateursParPorteur
     * @param  array<int, int>  $activitesTotalParAuteur
     * @return array<int, int>
     */
    private function scoreGlobalParCommercial(
        array $commerciauxIds,
        array $devisEmisParPorteur,
        array $indicateursParPorteur,
        array $activitesTotalParAuteur,
    ): array {
        $maxMontant = 0;
        $maxTauxE4 = 0;
        $maxActivites = 0;
        $tauxE4ParCommercial = [];

        foreach ($commerciauxIds as $id) {
            $montant = $devisEmisParPorteur[$id]['montant_total_ht'] ?? 0;
            $maxMontant = max($maxMontant, $montant);

            $taux = $indicateursParPorteur[$id]['taux_transformation'] ?? null;
            $numerateur = $taux['numerateur'] ?? 0;
            $denominateur = $taux['denominateur'] ?? 0;
            $tauxE4 = $denominateur === 0 ? 0 : intdiv(2 * $numerateur * 10000 + $denominateur, 2 * $denominateur);
            $tauxE4ParCommercial[$id] = $tauxE4;
            $maxTauxE4 = max($maxTauxE4, $tauxE4);

            $activites = $activitesTotalParAuteur[$id] ?? 0;
            $maxActivites = max($maxActivites, $activites);
        }

        $scores = [];

        foreach ($commerciauxIds as $id) {
            $montant = $devisEmisParPorteur[$id]['montant_total_ht'] ?? 0;
            $ratioDevisE4 = $maxMontant === 0 ? 0 : intdiv($montant * 10000, $maxMontant);
            $ratioTransfoE4 = $maxTauxE4 === 0 ? 0 : intdiv($tauxE4ParCommercial[$id] * 10000, $maxTauxE4);
            $activites = $activitesTotalParAuteur[$id] ?? 0;
            $ratioActiviteE4 = $maxActivites === 0 ? 0 : intdiv($activites * 10000, $maxActivites);

            // scoreE4 EST L'EQUIVALENT ENTIER DE (score_global x 10000) :
            // les poids 35/35/30 totalisent 100, et chaque ratio_e4 est deja
            // une fraction x 10000 — leur somme ponderee EST DONC score x
            // 10000, SANS AUCUN FACTEUR SUPPLEMENTAIRE A APPLIQUER.
            $scoreE4 = 35 * $ratioDevisE4 + 35 * $ratioTransfoE4 + 30 * $ratioActiviteE4;
            $scores[$id] = intdiv(2 * $scoreE4 + 10000, 2 * 10000);
        }

        return $scores;
    }

    /**
     * ADDENDUM (14/10/2026, decision utilisateur explicite — reproduction
     * fidele de capture_groupe_classement_commerciaux.png, colonne 'Evol.'
     * et encart 'Plus fortes progressions', docs/decisions.md) —
     * evolution_rang de classementCommerciaux(). Recalcule LE MEME
     * CLASSEMENT (MEME FORMULE scoreGlobalParCommercial(), MEMES
     * COMMERCIAUX $commerciauxIds, MEME PERIMETRE $perimetreEffectif) SUR LA
     * FENETRE DE 30 JOURS GLISSANTS PRECEDANT IMMEDIATEMENT LA FENETRE
     * COURANTE (CONTIGUE, MEME DISCIPLINE QUE ficheCommerciale().
     * evolution_30_jours : fenetreCourante.du - 1 jour = fenetrePrecedente.
     * au, fenetrePrecedente dure egalement 30 jours).
     *
     * FENETRE COURANTE DE REFERENCE (pour calculer OU COMMENCE la fenetre
     * precedente) : $filtres['du']/['au'] SI LES DEUX SONT FOURNIS PAR
     * L'APPELANT (cas normal : le frontend envoie toujours le selecteur
     * « 30 derniers jours » de la capture), SINON LES 30 DERNIERS JOURS
     * GLISSANTS PAR DEFAUT (meme convention que ficheCommerciale(),
     * jourDeReference - 29 jours a jourDeReference) — REPLI DECIDE ICI ET
     * DOCUMENTE (docs/decisions.md, 14/10/2026), AUCUNE RG NE LE NOMME.
     *
     * TROIS REQUETES GROUPEES SUPPLEMENTAIRES SEULEMENT (devisEmisParCommerciaux,
     * indicateursCommerciaux->parPorteur, activitesTotalParCommerciaux),
     * JAMAIS UNE REQUETE PAR COMMERCIAL : montant_devis_accepte,
     * portefeuille, actions_en_retard et comptes_non_travailles NE SONT PAS
     * RECALCULES POUR LA FENETRE PRECEDENTE, SCORE_GLOBAL N'EN DEPENDANT
     * PAS.
     *
     * null SI LE COMPTE N'EXISTAIT PAS ENCORE AU DEBUT DE LA FENETRE
     * PRECEDENTE (created_at POSTERIEUR AU PREMIER JOUR DE CETTE FENETRE,
     * COMPARAISON DE DATES CIVILES, PAS D'HORODATAGE) : PAS DE DELTA
     * INVENTE POUR UN COMMERCIAL NOUVELLEMENT ARRIVE — LE FRONTEND AFFICHE
     * UN BADGE « Nouveau » DANS CE CAS. delta = rang_precedent -
     * rang_actuel (positif = progression, '▲n' sur la capture ; negatif =
     * recul, '▼n' ; 0 = rang inchange, '=', DISTINCT de null).
     *
     * @param  list<int>  $commerciauxIds
     * @param  list<int>  $perimetreEffectif
     * @param  array{du: string|null, au: string|null}  $filtres
     * @param  array<int, \Carbon\Carbon>  $creeLeParCommercial  TYPE DE BASE
     *                                                           Carbon\Carbon, PAS Illuminate\Support\Carbon (le ?? de l'appelant
     *                                                           UNIFIE created_at ET $jourDeReference VERS LE TYPE COMMUN QUE
     *                                                           LARASTAN INFERE POUR UNE COLONNE ELOQUENT), TOUJOURS COMPATIBLE :
     *                                                           Illuminate\Support\Carbon ETEND Carbon\Carbon, ->toDateString()
     *                                                           EST DISPONIBLE DANS LES DEUX CAS.
     * @param  array<int, int>  $rangActuelParCommercial
     * @return array<int, array{rang_precedent: int, delta: int}|null>
     */
    private function evolutionRangParCommercial(
        array $commerciauxIds,
        array $perimetreEffectif,
        array $filtres,
        Carbon $jourDeReference,
        array $creeLeParCommercial,
        array $rangActuelParCommercial,
    ): array {
        $auCourante = $filtres['au'] ?? $jourDeReference->toDateString();
        $duCourante = $filtres['du'] ?? Carbon::parse($auCourante)->subDays(29)->toDateString();

        $auPrecedente = Carbon::parse($duCourante)->subDay();
        $duPrecedente = $auPrecedente->copy()->subDays(29);

        $filtresPrecedente = ['du' => $duPrecedente->toDateString(), 'au' => $auPrecedente->toDateString()];
        $filtresIndicateursPrecedente = ['equipe_id' => null, 'commercial_id' => null, 'du' => $filtresPrecedente['du'], 'au' => $filtresPrecedente['au']];

        $devisEmisPrecedent = $this->devisEmisParCommerciaux($commerciauxIds, $perimetreEffectif, $filtresPrecedente);
        $indicateursPrecedent = $this->indicateursCommerciaux->parPorteur($perimetreEffectif, $filtresIndicateursPrecedente, $commerciauxIds);
        $activitesPrecedent = $this->activitesTotalParCommerciaux($commerciauxIds, $perimetreEffectif, $filtresPrecedente);

        $scoresPrecedents = $this->scoreGlobalParCommercial($commerciauxIds, $devisEmisPrecedent, $indicateursPrecedent, $activitesPrecedent);

        $entrees = [];
        foreach ($commerciauxIds as $id) {
            $entrees[] = ['id' => $id, 'score' => $scoresPrecedents[$id]];
        }

        // MEME DISCIPLINE DE DEPARTAGE QUE LE CLASSEMENT COURANT : usort()
        // STABLE DEPUIS PHP 8.0, $entrees CONSTRUITE DANS L'ORDRE DE
        // $commerciauxIds (id croissant) — A SCORE EGAL, LE PLUS ANCIEN id
        // L'EMPORTE, DE MANIERE DETERMINISTE ET REPRODUCTIBLE.
        usort($entrees, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        $rangPrecedentParCommercial = [];
        foreach ($entrees as $index => $entree) {
            $rangPrecedentParCommercial[$entree['id']] = $index + 1;
        }

        $dateDebutPrecedente = $duPrecedente->toDateString();

        $resultats = [];
        foreach ($commerciauxIds as $id) {
            if ($creeLeParCommercial[$id]->toDateString() > $dateDebutPrecedente) {
                $resultats[$id] = null;

                continue;
            }

            $rangPrecedent = $rangPrecedentParCommercial[$id];
            $resultats[$id] = ['rang_precedent' => $rangPrecedent, 'delta' => $rangPrecedent - $rangActuelParCommercial[$id]];
        }

        return $resultats;
    }

    /**
     * ADDENDUM (mission BI dirigeant_groupe, 13/10/2026) — activites_total de
     * classementCommerciaux(). MEME DEFINITION que le compteur de
     * core_activite partout ailleurs dans ce fichier (auteur_id, fenetre
     * du/au sur date_heure), GENERALISEE A UN PERIMETRE MULTI-FILIALE :
     * whereIn('filiale_id', $perimetreEffectif) remplace le where() sur une
     * Filiale unique de contexte. UNE SEULE requete groupee par auteur_id.
     *
     * @param  list<int>  $commerciauxIds
     * @param  list<int>  $perimetreEffectif
     * @param  array{du: string|null, au: string|null}  $filtres
     * @return array<int, int>
     */
    private function activitesTotalParCommerciaux(array $commerciauxIds, array $perimetreEffectif, array $filtres): array
    {
        $lignes = Activite::query()
            ->whereIn('core_activite.filiale_id', $perimetreEffectif)
            ->whereIn('core_activite.auteur_id', $commerciauxIds)
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('core_activite.date_heure', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('core_activite.date_heure', '<=', $filtres['au']))
            ->selectRaw('core_activite.auteur_id, count(*) as nombre')
            ->groupBy('core_activite.auteur_id')
            ->toBase()
            ->get();

        $parAuteur = [];

        foreach ($lignes as $ligne) {
            $parAuteur[(int) $ligne->auteur_id] = (int) $ligne->nombre;
        }

        return $parAuteur;
    }

    /**
     * ADDENDUM (mission BI dirigeant_groupe, 13/10/2026) — devis_emis de
     * classementCommerciaux(). GENERALISATION DE devisEmisPourMembers()
     * (ci-dessus, bati pour UNE SEULE Filiale de contexte, consommee par
     * equipe()) AU PERIMETRE MULTI-FILIALE de cette consolidation : MEME
     * REQUETE EXACTE (JOIN core_piste pour exposer porteur_id, fenetre sur
     * date_emission, groupee par porteur_id), SEULE LA CONTRAINTE DE FILIALE
     * CHANGE — whereIn($perimetreEffectif) au lieu de where($filiale->
     * getKey()). REECRITE PLUTOT QUE PARAMETREE EN PLUS DE L'EXISTANTE : la
     * methode existante est deja consommee par equipe() avec sa signature
     * actuelle (Filiale $filiale typee), que cette mission ne modifie pas
     * (ADR-L3-03, non-regression).
     *
     * @param  list<int>  $commerciauxIds
     * @param  list<int>  $perimetreEffectif
     * @param  array{du: string|null, au: string|null}  $filtres
     * @return array<int, array{nombre: int, montant_total_ht: int}>
     */
    private function devisEmisParCommerciaux(array $commerciauxIds, array $perimetreEffectif, array $filtres): array
    {
        $lignes = Devis::query()
            ->whereIn('core_devis.filiale_id', $perimetreEffectif)
            ->whereNotNull('core_devis.date_emission')
            ->join('core_piste', 'core_piste.id', '=', 'core_devis.piste_id')
            ->whereIn('core_piste.porteur_id', $commerciauxIds)
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('core_devis.date_emission', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('core_devis.date_emission', '<=', $filtres['au']))
            ->selectRaw('core_piste.porteur_id, count(*) as nombre, coalesce(sum(core_devis.total_ht), 0) as montant_total_ht')
            ->groupBy('core_piste.porteur_id')
            ->toBase()
            ->get();

        $parPorteur = [];

        foreach ($lignes as $ligne) {
            $parPorteur[(int) $ligne->porteur_id] = ['nombre' => (int) $ligne->nombre, 'montant_total_ht' => (int) $ligne->montant_total_ht];
        }

        return $parPorteur;
    }

    /**
     * ADDENDUM (mission BI dirigeant_groupe, 13/10/2026) — montant_devis_
     * accepte de classementCommerciaux(), NOUVEAU (pas encore calcule
     * ailleurs a ce niveau). C'EST LA COLONNE QUI REPOND DIRECTEMENT A « qui
     * fait gagner le plus au groupe » (API-L7, LigneClassementCommercial).
     * SOMME de core_devis.total_ht (ENTIER FCFA, CLAUDE.md article 6) ou
     * statut = 'accepte', piste dont porteur_id est dans $commerciauxIds,
     * fenetre SUR date_acceptation (et non date_emission : c'est la date a
     * laquelle le gain est acquis, pas celle a laquelle l'offre a ete
     * envoyee). MEME JOINTURE QUALIFIEE que devisEmisParCommerciaux() : core.
     * devis.statut et core_devis.filiale_id existent AUSSI sur core_piste
     * apres JOIN (piege SQLSTATE 42702 deja rencontre deux fois sur ce
     * projet), chaque colonne reste donc explicitement qualifiee.
     *
     * @param  list<int>  $commerciauxIds
     * @param  list<int>  $perimetreEffectif
     * @param  array{du: string|null, au: string|null}  $filtres
     * @return array<int, int>
     */
    private function montantDevisAccepteParCommerciaux(array $commerciauxIds, array $perimetreEffectif, array $filtres): array
    {
        $lignes = Devis::query()
            ->whereIn('core_devis.filiale_id', $perimetreEffectif)
            ->where('core_devis.statut', 'accepte')
            ->join('core_piste', 'core_piste.id', '=', 'core_devis.piste_id')
            ->whereIn('core_piste.porteur_id', $commerciauxIds)
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('core_devis.date_acceptation', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('core_devis.date_acceptation', '<=', $filtres['au']))
            ->selectRaw('core_piste.porteur_id, coalesce(sum(core_devis.total_ht), 0) as montant')
            ->groupBy('core_piste.porteur_id')
            ->toBase()
            ->get();

        $parPorteur = [];

        foreach ($lignes as $ligne) {
            $parPorteur[(int) $ligne->porteur_id] = (int) $ligne->montant;
        }

        return $parPorteur;
    }

    /**
     * API-L7 operationId=tableauDeBordGroupeSuivi (EF-12.3). PROXY DIRECT
     * vers Modules\Core\Services\IndicateursCommerciaux::evolutionMensuelle(),
     * exactement comme evolutionMensuelleIndicateurs() ci-dessus — MEME
     * SOURCE (core_devis seul), AUCUN second calcul. Le resultat est expose
     * TEL QUEL : une LISTE de MoisEvolutionDevis (API-L7, schema deja
     * existant, REUTILISE SANS DUPLICATION), PAS enveloppe dans le schema
     * EvolutionMensuelleIndicateurs — celui-ci redoublerait jour_de_reference
     * et filiales_retenues, deja publies a la racine de CETTE reponse
     * (TableauBordGroupeSuivi). Equipe/commercial ne sont JAMAIS filtres ici
     * (null, null) : cette serie porte sur tout le perimetre effectif de la
     * consolidation groupe, pas sur une equipe.
     *
     * QUATRE CHAMPS AJOUTES PAR FILIALE (donc a ligne()/ligneVide()/totaux(),
     * API-L7 LigneConsolidationSuivi) : commerciaux, portefeuille,
     * actions_en_retard, nouveaux_clients — voir donneesBrutesParFiliale()
     * et les quatre requetes groupees qu'elle appelle desormais.
     *
     * ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
     * utilisateur explicite, docs/decisions.md) — CHAMP RACINE
     * SUPPLEMENTAIRE pistes_a_fort_enjeu (voir pistesAFortEnjeuGroupe()) :
     * GENERALISATION au PERIMETRE EFFECTIF ENTIER de
     * TableauBordEquipeSuivi.pistes_a_fort_enjeu (14/10/2026), MEME SCHEMA,
     * MEME BORNE, MEME TRI, UNE SEULE requete groupee SUR TOUT LE PERIMETRE.
     *
     * @param  array{filiale_id: list<int>|null, du: string|null, au: string|null, type_activite_id: int|null}  $filtres
     * @return array<string, mixed>
     */
    public function groupe(Utilisateur $utilisateur, array $filtres): array
    {
        $perimetre = $this->perimetreDeConsolidation->resoudre($utilisateur, 'suivi');

        $perimetreEffectif = $filtres['filiale_id'] === null
            ? $perimetre
            : array_values(array_intersect($perimetre, $filtres['filiale_id']));

        $deviseConsolidation = Groupe::query()->value('devise_consolidation') ?? 'XOF';

        // whereIn EXPLICITE : core_filiale est de nature ::Structure, son
        // Global Scope a filialesAutorisees() (LARGE pour un compte cumule),
        // le whereIn le retreint au perimetre effectif REEL.
        $filiales = Filiale::query()->whereIn('id', $perimetreEffectif)->orderBy('id')->get();

        $this->deviseDeConsolidation->exigerPerimetreHomogene($filiales, $deviseConsolidation);

        $brut = $this->donneesBrutesParFiliale($perimetreEffectif, $filtres);

        // CE SONT DES SOMMES DE LIGNES (totaux()) : CALCULEES AVANT lignes()
        // (ADDENDUM 14/10/2026) parce que 'situation' de CHAQUE ligne a
        // besoin de la MOYENNE DU PERIMETRE (totaux.taux_transformation),
        // jamais un second calcul independant.
        $totaux = $this->totaux($brut, $perimetreEffectif);
        $mTauxE4 = $totaux['taux_transformation']['valeur'] !== null
            ? $this->dixMilliemesDepuisChaine($totaux['taux_transformation']['valeur'])
            : null;

        $jourDeReference = Carbon::now();

        // ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
        // utilisateur explicite, docs/decisions.md) — SEPT SOURCES
        // SUPPLEMENTAIRES DE LigneConsolidationSuivi (dg, pistes_par_statut,
        // evolution_mensuelle, meilleur_commercial, situation,
        // points_attention — ville vient directement de $filiale), CHACUNE
        // UNE SEULE requete groupee SUR TOUT LE PERIMETRE EFFECTIF (ET-P03,
        // AU PLUS 10 FILIALES, ADR-L3-03) : JAMAIS une requete par filiale.
        $dgParFiliale = $this->dgParFiliale($perimetreEffectif);
        $pistesParStatutParFiliale = $this->pistesParStatutParFiliale($perimetreEffectif, $filtres['du'], $filtres['au']);
        $evolutionMensuelleParFiliale = $this->indicateursCommerciaux->evolutionMensuelleParFiliale(
            $perimetreEffectif,
            ['equipe_id' => null, 'commercial_id' => null, 'du' => $filtres['du'], 'au' => $filtres['au']]
        );
        $commerciauxParFiliale = $this->commerciauxParFiliale($perimetreEffectif);
        $meilleurCommercialParFiliale = $this->meilleurCommercialParFiliale($perimetreEffectif, $commerciauxParFiliale, $filtres);
        $actionsRetardArgmaxParFiliale = $this->actionEnRetardArgmaxParFiliale($perimetreEffectif, $jourDeReference);
        $pisteDormanteParFiliale = $this->pisteLaPlusDormanteParFiliale($perimetreEffectif);
        $devisEnValidationParFiliale = $this->devisEnValidationPlusAncienParFiliale($perimetreEffectif, $jourDeReference);
        $pistesAFortEnjeu = $this->pistesAFortEnjeuGroupe($perimetreEffectif);

        $lignes = $filiales->map(function (Filiale $filiale) use (
            $brut,
            $mTauxE4,
            $dgParFiliale,
            $pistesParStatutParFiliale,
            $evolutionMensuelleParFiliale,
            $meilleurCommercialParFiliale,
            $actionsRetardArgmaxParFiliale,
            $pisteDormanteParFiliale,
            $devisEnValidationParFiliale,
        ): array {
            $filialeId = $filiale->getKey();

            return $this->ligne($filiale, $brut[$filialeId] ?? $this->ligneVide(), [
                'm_taux_e4' => $mTauxE4,
                'dg' => $dgParFiliale[$filialeId] ?? null,
                'pistes_par_statut' => $pistesParStatutParFiliale[$filialeId] ?? [],
                'evolution_mensuelle' => $evolutionMensuelleParFiliale[$filialeId] ?? [],
                'meilleur_commercial' => $meilleurCommercialParFiliale[$filialeId] ?? null,
                'actions_retard_argmax' => $actionsRetardArgmaxParFiliale[$filialeId] ?? null,
                'piste_dormante' => $pisteDormanteParFiliale[$filialeId] ?? null,
                'devis_en_validation' => $devisEnValidationParFiliale[$filialeId] ?? null,
            ]);
        })->all();

        $evolutionMensuelle = $this->indicateursCommerciaux->evolutionMensuelle(
            $perimetreEffectif,
            ['equipe_id' => null, 'commercial_id' => null, 'du' => $filtres['du'], 'au' => $filtres['au']]
        );

        return [
            'devise_consolidation' => $deviseConsolidation,
            'periode' => [
                'du' => $filtres['du'],
                'au' => $filtres['au'],
                'jour_de_reference' => $jourDeReference->toDateString(),
            ],
            'filiales_retenues' => count($perimetreEffectif),
            'totaux' => $totaux,
            'par_filiale' => $lignes,
            'evolution_mensuelle' => $evolutionMensuelle,
            'pistes_a_fort_enjeu' => $pistesAFortEnjeu,
        ];
    }

    /**
     * ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
     * utilisateur explicite, docs/decisions.md) —
     * TableauBordGroupeSuivi.pistes_a_fort_enjeu : GENERALISATION DE
     * pipelineEtPistesFortEnjeuParMembres()['pistes_a_fort_enjeu']
     * (TableauBordEquipeSuivi, deja livre le 14/10/2026) AU PERIMETRE
     * EFFECTIF ENTIER DE CETTE CONSOLIDATION — TOUTES LES FILIALES
     * RETENUES, TOUS COMMERCIAUX CONFONDUS (AUCUN whereIn('porteur_id', ...)
     * ICI, A LA DIFFERENCE DE LA VERSION EQUIPE) : LES self::
     * NOMBRE_PISTES_RECENTES (5) pistes NON ARCHIVEES au
     * montant_devis_courant le plus eleve, MEME SCHEMA
     * (PisteTableauBordResume), MEME TRI (montant_devis_courant DESC NULLS
     * LAST, id DESC en depart d'egalite), MEME SOUS-REQUETE
     * devisCourantParPiste (ARB-L7-02 : DISTINCT ON (piste_id) ORDER BY
     * created_at DESC, id DESC, statut <> 'brouillon').
     *
     * DEUX REQUETES AU TOTAL (le TOP 5 trie par montant sur TOUT LE
     * PERIMETRE, la derniere activite des cinq pistes retenues), JAMAIS UNE
     * REQUETE PAR FILIALE (ET-P03) : la liste est FUSIONNEE ET RETRIEE SUR
     * L'ENSEMBLE DU PERIMETRE, PAS CINQ PISTES PAR FILIALE CONCATENEES.
     *
     * @param  list<int>  $perimetreEffectif
     * @return list<array{id: int, intitule: string, tiers: array{id: int, raison_sociale: string}, statut: string, montant_devis_courant: int|null, derniere_activite_le: string|null}>
     */
    private function pistesAFortEnjeuGroupe(array $perimetreEffectif): array
    {
        if ($perimetreEffectif === []) {
            return [];
        }

        $devisCourantParPiste = fn () => DB::query()
            ->fromSub(
                Devis::query()
                    ->whereIn('core_devis.filiale_id', $perimetreEffectif)
                    ->where('statut', '<>', 'brouillon')
                    ->selectRaw('piste_id, total_ht, ROW_NUMBER() OVER (PARTITION BY piste_id ORDER BY created_at DESC, id DESC) as rn'),
                'devis_classes'
            )
            ->where('rn', 1)
            ->select(['piste_id', 'total_ht']);

        $lignesFortEnjeu = Piste::query()
            ->whereIn('core_piste.filiale_id', $perimetreEffectif)
            ->where('core_piste.archive', false)
            ->join('core_tiers', 'core_tiers.id', '=', 'core_piste.tiers_id')
            ->leftJoinSub($devisCourantParPiste(), 'devis_courant_piste', 'devis_courant_piste.piste_id', '=', 'core_piste.id')
            ->selectRaw(
                'core_piste.id, core_piste.intitule, core_piste.statut, core_tiers.id as tiers_id, core_tiers.raison_sociale, '.
                'devis_courant_piste.total_ht as montant_devis_courant'
            )
            ->orderByRaw('devis_courant_piste.total_ht DESC, core_piste.id DESC')
            ->limit(self::NOMBRE_PISTES_RECENTES)
            ->toBase()
            ->get();

        $pisteIds = $lignesFortEnjeu->map(fn ($ligne): int => (int) $ligne->id)->all();

        $derniereActiviteParPiste = $pisteIds === [] ? collect() : DB::table('core_activite')
            ->selectRaw('piste_id, MAX(date_heure) as derniere_activite')
            ->whereIn('piste_id', $pisteIds)
            ->groupBy('piste_id')
            ->get()
            ->keyBy('piste_id');

        return $lignesFortEnjeu->map(function ($ligne) use ($derniereActiviteParPiste): array {
            $derniereActivite = $derniereActiviteParPiste->get((int) $ligne->id);

            return [
                'id' => (int) $ligne->id,
                'intitule' => $ligne->intitule,
                'tiers' => ['id' => (int) $ligne->tiers_id, 'raison_sociale' => $ligne->raison_sociale],
                'statut' => $ligne->statut,
                'montant_devis_courant' => $ligne->montant_devis_courant !== null ? (int) $ligne->montant_devis_courant : null,
                'derniere_activite_le' => $derniereActivite !== null ? Carbon::parse($derniereActivite->derniere_activite)->toDateString() : null,
            ];
        })->values()->all();
    }

    /**
     * ADDENDUM (13/10/2026) : QUATRE CHAMPS AJOUTES, PASSES TELS QUELS
     * (aucun calcul ici, a la difference de taux_transformation) —
     * commerciaux, portefeuille, actions_en_retard, nouveaux_clients.
     *
     * ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
     * utilisateur explicite, docs/decisions.md) : SEPT CHAMPS SUPPLEMENTAIRES
     * — dg, ville, pistes_par_statut, evolution_mensuelle,
     * meilleur_commercial, situation, points_attention. $extra PORTE DES
     * SOURCES DEJA CALCULEES PAR groupe() (chacune UNE SEULE requete groupee
     * sur tout le perimetre) : CETTE METHODE N'EXECUTE AUCUNE REQUETE, ELLE
     * ASSEMBLE ET CALCULE situation()/points_attention() EN PUR PHP.
     *
     * @param  array{pistes: int, pistes_gagnees: int, activites: int, devis_emis: int, montant_devis_emis: int, devis_acceptes: int, montant_devis_acceptes: int, commerciaux: int, portefeuille: int, actions_en_retard: int, nouveaux_clients: int}  $ligneBrute
     * @param  array{m_taux_e4: int|null, dg: array{id:int,nom:string,prenom:string}|null, pistes_par_statut: list<array{statut:string,nombre:int}>, evolution_mensuelle: list<array{mois:string,devis_emis:int,devis_emis_montant:int,devis_acceptes:int}>, meilleur_commercial: array{commercial:array{id:int,nom:string,prenom:string},taux_transformation:array{valeur:string|null,numerateur:int,denominateur:int}}|null, actions_retard_argmax: array{nombre:int,commercial:array{id:int,nom:string,prenom:string}}|null, piste_dormante: array{intitule:string,derniere_activite_le:string|null}|null, devis_en_validation: array{piste_intitule:string,jours:int}|null}  $extra
     * @return array<string, mixed>
     */
    private function ligne(Filiale $filiale, array $ligneBrute, array $extra): array
    {
        $tauxTransformation = $this->indicateurTaux($ligneBrute['devis_acceptes'], $ligneBrute['devis_emis']);
        $tTauxE4 = $tauxTransformation['valeur'] !== null ? $this->dixMilliemesDepuisChaine($tauxTransformation['valeur']) : null;

        // BORNE A TROIS PAR CONSTRUCTION : un signal par type (actions en
        // retard, piste dormante, devis en validation), jamais plus — AUCUNE
        // ligne inventee quand les trois sont absents (tableau vide).
        $pointsAttention = array_values(array_filter([
            $this->pointAttentionActionsEnRetard($ligneBrute['actions_en_retard'], $extra['actions_retard_argmax']),
            $this->pointAttentionPisteDormante($extra['piste_dormante']),
            $this->pointAttentionDevisEnValidation($extra['devis_en_validation']),
        ], fn (?array $point): bool => $point !== null));

        return [
            'filiale' => [
                'id' => $filiale->getKey(),
                'code' => $filiale->code,
                'raison_sociale' => $filiale->raison_sociale,
                'devise' => $filiale->devise,
            ],
            'pistes' => $ligneBrute['pistes'],
            'pistes_gagnees' => $ligneBrute['pistes_gagnees'],
            'activites' => $ligneBrute['activites'],
            'devis_emis' => $ligneBrute['devis_emis'],
            'montant_devis_emis' => $ligneBrute['montant_devis_emis'],
            'montant_devis_acceptes' => $ligneBrute['montant_devis_acceptes'],
            'taux_transformation' => $tauxTransformation,
            'commerciaux' => $ligneBrute['commerciaux'],
            'portefeuille' => $ligneBrute['portefeuille'],
            'actions_en_retard' => $ligneBrute['actions_en_retard'],
            'nouveaux_clients' => $ligneBrute['nouveaux_clients'],
            'dg' => $extra['dg'],
            'ville' => $filiale->ville,
            'pistes_par_statut' => $extra['pistes_par_statut'],
            'evolution_mensuelle' => $extra['evolution_mensuelle'],
            'meilleur_commercial' => $extra['meilleur_commercial'],
            'situation' => $this->situation($tTauxE4, $extra['m_taux_e4'], $ligneBrute['pistes'], $ligneBrute['actions_en_retard']),
            'points_attention' => $pointsAttention,
        ];
    }

    /**
     * ADDENDUM (14/10/2026, decision utilisateur explicite, AUCUNE RG NE LA
     * NOMME, docs/decisions.md) — LigneConsolidationSuivi.situation. t = taux
     * de transformation DE LA FILIALE, m = taux de transformation MOYEN DU
     * PERIMETRE (totaux.taux_transformation), TOUS DEUX EN DIX-MILLIEMES
     * (null possible) ; r = actions_en_retard / max(pistes, 1), CALCULE EN
     * DIX-MILLIEMES PAR ARITHMETIQUE ENTIERE (intdiv(actions_en_retard *
     * 10000, max(pistes, 1))), JAMAIS un flottant PHP.
     *
     * Si m EST NULL (aucun devis emis sur TOUT le perimetre) : juge
     * UNIQUEMENT sur r — 'attention' si r >= 2500 (0,25), 'vigilance' si
     * r >= 1000 (0,10), sinon 'normal'.
     *
     * Sinon : 'attention' si (t est null) OU (t < 0,7 * m) OU (r >= 2500) ;
     * sinon 'vigilance' si (t < m) OU (r >= 1000) ; sinon 'normal'. La
     * comparaison (t < 0,7 * m) est faite PAR MULTIPLICATION CROISEE ENTIERE
     * (t * 10 < m * 7), jamais par une division.
     */
    private function situation(?int $tTauxE4, ?int $mTauxE4, int $pistes, int $actionsEnRetard): string
    {
        $rE4 = intdiv($actionsEnRetard * 10000, max($pistes, 1));

        if ($mTauxE4 === null) {
            if ($rE4 >= 2500) {
                return 'attention';
            }

            if ($rE4 >= 1000) {
                return 'vigilance';
            }

            return 'normal';
        }

        if ($tTauxE4 === null || $tTauxE4 * 10 < $mTauxE4 * 7 || $rE4 >= 2500) {
            return 'attention';
        }

        if ($tTauxE4 < $mTauxE4 || $rE4 >= 1000) {
            return 'vigilance';
        }

        return 'normal';
    }

    /**
     * ADDENDUM (14/10/2026) — signal 1 de points_attention : « {N} actions en
     * retard, dont {M} chez {commercial le plus en retard} ». $totalFiliale
     * EST LE MEME COMPTEUR QUE LigneConsolidationSuivi.actions_en_retard
     * (AUCUN second calcul) ; $argmax VIENT DE actionEnRetardArgmaxParFiliale()
     * (UNE SEULE requete groupee SUR TOUT LE PERIMETRE, jamais par filiale).
     * Omis des que $totalFiliale vaut 0 (RIEN A SIGNALER).
     *
     * @param  array{nombre: int, commercial: array{id: int, nom: string, prenom: string}}|null  $argmax
     * @return array{libelle: string}|null
     */
    private function pointAttentionActionsEnRetard(int $totalFiliale, ?array $argmax): ?array
    {
        if ($totalFiliale <= 0 || $argmax === null) {
            return null;
        }

        return ['libelle' => sprintf(
            '%d actions en retard, dont %d chez %s %s',
            $totalFiliale,
            $argmax['nombre'],
            $argmax['commercial']['prenom'],
            $argmax['commercial']['nom'],
        )];
    }

    /**
     * ADDENDUM (14/10/2026) — signal 2 de points_attention : la piste la plus
     * dormante de la filiale (RG-17, MEME LOGIQUE QUE PistesDormantesResume,
     * scopee filiale entiere). « jamais » SI ET SEULEMENT SI la piste n'a
     * ENCORE AUCUNE activite (derniere_activite_le null) — meme doctrine que
     * PisteDormanteResume.derniere_activite_le. Omis si la filiale n'a AUCUNE
     * piste dormante (seuil_jours de la filiale, parametre).
     *
     * @param  array{intitule: string, derniere_activite_le: string|null}|null  $dormante
     * @return array{libelle: string}|null
     */
    private function pointAttentionPisteDormante(?array $dormante): ?array
    {
        if ($dormante === null) {
            return null;
        }

        $texte = $dormante['derniere_activite_le'] === null
            ? 'jamais'
            : sprintf('il y a %d jours', (int) Carbon::parse($dormante['derniere_activite_le'])->diffInDays(Carbon::now()));

        return ['libelle' => sprintf('Piste dormante : %s / derniere activite %s', $dormante['intitule'], $texte)];
    }

    /**
     * ADDENDUM (14/10/2026) — signal 3 de points_attention : le devis en
     * validation depuis le plus longtemps (core_devis.statut='en_validation',
     * le plus ancien created_at de la filiale). Omis si la filiale n'a AUCUN
     * devis en validation.
     *
     * @param  array{piste_intitule: string, jours: int}|null  $devis
     * @return array{libelle: string}|null
     */
    private function pointAttentionDevisEnValidation(?array $devis): ?array
    {
        if ($devis === null) {
            return null;
        }

        return ['libelle' => sprintf('%s : devis en validation depuis %d jours', $devis['piste_intitule'], $devis['jours'])];
    }

    /**
     * ADDENDUM (14/10/2026) — LigneConsolidationSuivi.dg : le titulaire du
     * role 'dg_filiale' de la filiale. DECISION, AUCUNE RG NE LA NOMME
     * (docs/decisions.md) : PLUSIEURS comptes peuvent porter ce role pour
     * une meme filiale (constate en base de dev, residu de la mission de
     * suppression d'administrateur_filiale du 14/10/2026) — DEPARTAGE
     * DETERMINISTE PAR id LE PLUS ANCIEN, null si aucun titulaire. UNE SEULE
     * requete (model_has_roles JOIN core_utilisateur via whereHas),
     * jamais une requete par filiale.
     *
     * @param  list<int>  $perimetreEffectif
     * @return array<int, array{id: int, nom: string, prenom: string}>
     */
    private function dgParFiliale(array $perimetreEffectif): array
    {
        if ($perimetreEffectif === []) {
            return [];
        }

        $utilisateurs = Utilisateur::query()
            ->whereIn('core_utilisateur.filiale_id', $perimetreEffectif)
            ->whereHas('roles', fn ($requete) => $requete->where('name', 'dg_filiale'))
            ->orderBy('core_utilisateur.filiale_id')
            ->orderBy('core_utilisateur.id')
            ->get(['id', 'nom', 'prenom', 'filiale_id']);

        $parFiliale = [];

        foreach ($utilisateurs as $utilisateur) {
            $filialeId = (int) $utilisateur->filiale_id;

            // PREMIER RENCONTRE GAGNE (id le plus ancien grace a l'orderBy
            // ci-dessus) : les suivants pour la meme filiale sont ignores.
            if (isset($parFiliale[$filialeId])) {
                continue;
            }

            $parFiliale[$filialeId] = ['id' => $utilisateur->getKey(), 'nom' => $utilisateur->nom, 'prenom' => $utilisateur->prenom];
        }

        return $parFiliale;
    }

    /**
     * ADDENDUM (14/10/2026) — LigneConsolidationSuivi.pistes_par_statut :
     * MEME AGREGATION que TableauBordEquipeSuivi.pistes_par_statut (schema
     * PisteParStatut, RG-22 pistes non archivees), GROUPEE ICI PAR
     * filiale_id plutot que par porteur_id/equipe — porteur = TOUS les
     * commerciaux de la filiale. UNE SEULE requete groupee (filiale_id,
     * statut) sur TOUT le perimetre.
     *
     * @param  list<int>  $perimetreEffectif
     * @return array<int, list<array{statut: string, nombre: int}>>
     */
    private function pistesParStatutParFiliale(array $perimetreEffectif, ?string $du, ?string $au): array
    {
        if ($perimetreEffectif === []) {
            return [];
        }

        $lignes = Piste::query()
            ->whereIn('core_piste.filiale_id', $perimetreEffectif)
            ->where('archive', false)
            ->when($du !== null, fn ($requete) => $requete->whereDate('created_at', '>=', $du))
            ->when($au !== null, fn ($requete) => $requete->whereDate('created_at', '<=', $au))
            ->selectRaw('filiale_id, statut, count(*) as nombre')
            ->groupBy('filiale_id', 'statut')
            ->toBase()
            ->get();

        $parFiliale = [];

        foreach ($lignes as $ligne) {
            $filialeId = (int) $ligne->filiale_id;
            $parFiliale[$filialeId] ??= [];
            $parFiliale[$filialeId][] = ['statut' => $ligne->statut, 'nombre' => (int) $ligne->nombre];
        }

        return $parFiliale;
    }

    /**
     * ADDENDUM (14/10/2026) — identifiants ET noms des commerciaux de chaque
     * filiale du perimetre, source COMMUNE a meilleurCommercialParFiliale()
     * (argmax) et au signal « actions en retard » de points_attention. UNE
     * SEULE requete (role='commercial'), jamais une requete par filiale.
     *
     * @param  list<int>  $perimetreEffectif
     * @return array<int, list<array{id: int, nom: string, prenom: string}>>
     */
    private function commerciauxParFiliale(array $perimetreEffectif): array
    {
        if ($perimetreEffectif === []) {
            return [];
        }

        $commerciaux = Utilisateur::query()
            ->whereIn('core_utilisateur.filiale_id', $perimetreEffectif)
            ->whereHas('roles', fn ($requete) => $requete->where('name', 'commercial'))
            ->get(['id', 'nom', 'prenom', 'filiale_id']);

        $parFiliale = [];

        foreach ($commerciaux as $commercial) {
            $parFiliale[(int) $commercial->filiale_id] ??= [];
            $parFiliale[(int) $commercial->filiale_id][] = ['id' => $commercial->getKey(), 'nom' => $commercial->nom, 'prenom' => $commercial->prenom];
        }

        return $parFiliale;
    }

    /**
     * ADDENDUM (14/10/2026) — LigneConsolidationSuivi.meilleur_commercial :
     * argmax de taux_transformation PARMI LES COMMERCIAUX DE LA FILIALE, sur
     * la MEME PERIODE que le reste de cette consolidation. REUTILISE
     * Modules\Core\Services\IndicateursCommerciaux::parPorteur() UNE SEULE
     * FOIS POUR TOUS LES COMMERCIAUX DU PERIMETRE (TROIS requetes groupees
     * internes, AUCUNE requete par filiale ni par commercial) : L'ARGMAX
     * LUI-MEME EST FAIT EN PHP SUR CE RESULTAT DEJA OBTENU. null si la
     * filiale n'a aucun commercial ou qu'AUCUN n'a de taux defini
     * (denominateur 0 partout).
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array<int, list<array{id: int, nom: string, prenom: string}>>  $commerciauxParFiliale
     * @param  array{du: string|null, au: string|null}  $filtres
     * @return array<int, array{commercial: array{id: int, nom: string, prenom: string}, taux_transformation: array{valeur: string|null, numerateur: int, denominateur: int}}|null>
     */
    private function meilleurCommercialParFiliale(array $perimetreEffectif, array $commerciauxParFiliale, array $filtres): array
    {
        $tousLesCommerciauxIds = [];

        foreach ($commerciauxParFiliale as $commerciaux) {
            foreach ($commerciaux as $commercial) {
                $tousLesCommerciauxIds[] = $commercial['id'];
            }
        }

        if ($tousLesCommerciauxIds === []) {
            return [];
        }

        $tauxParCommercial = $this->indicateursCommerciaux->parPorteur(
            $perimetreEffectif,
            ['equipe_id' => null, 'commercial_id' => null, 'du' => $filtres['du'], 'au' => $filtres['au']],
            $tousLesCommerciauxIds,
        );

        $resultat = [];

        foreach ($commerciauxParFiliale as $filialeId => $commerciaux) {
            $meilleur = null;
            $meilleurDixMillemes = -1;

            foreach ($commerciaux as $commercial) {
                $taux = $tauxParCommercial[$commercial['id']]['taux_transformation'] ?? null;

                if ($taux === null || $taux['valeur'] === null) {
                    continue;
                }

                $dixMillemes = $this->dixMilliemesDepuisChaine($taux['valeur']);

                if ($dixMillemes > $meilleurDixMillemes) {
                    $meilleurDixMillemes = $dixMillemes;
                    $meilleur = ['commercial' => $commercial, 'taux_transformation' => $taux];
                }
            }

            $resultat[$filialeId] = $meilleur;
        }

        return $resultat;
    }

    /**
     * ADDENDUM (14/10/2026) — argmax du commercial le plus en retard PAR
     * FILIALE (signal 1 de points_attention). UNE SEULE requete groupee
     * (filiale_id, responsable_id) SUR TOUT LE PERIMETRE, L'ARGMAX EST FAIT
     * EN PHP.
     *
     * @param  list<int>  $perimetreEffectif
     * @return array<int, array{nombre: int, commercial: array{id: int, nom: string, prenom: string}}>
     */
    private function actionEnRetardArgmaxParFiliale(array $perimetreEffectif, Carbon $jourDeReference): array
    {
        if ($perimetreEffectif === []) {
            return [];
        }

        $lignes = ActionSuivi::query()
            ->whereIn('suivi_action_suivi.filiale_id', $perimetreEffectif)
            ->whereIn('suivi_action_suivi.statut', ActionSuivi::STATUTS_OUVERTS)
            ->where('suivi_action_suivi.echeance', '<', $jourDeReference->toDateString())
            ->join('core_utilisateur', 'core_utilisateur.id', '=', 'suivi_action_suivi.responsable_id')
            ->selectRaw(
                'suivi_action_suivi.filiale_id, suivi_action_suivi.responsable_id, core_utilisateur.nom, core_utilisateur.prenom, count(*) as nombre'
            )
            ->groupBy('suivi_action_suivi.filiale_id', 'suivi_action_suivi.responsable_id', 'core_utilisateur.nom', 'core_utilisateur.prenom')
            ->toBase()
            ->get();

        $parFiliale = [];

        foreach ($lignes as $ligne) {
            $filialeId = (int) $ligne->filiale_id;
            $nombre = (int) $ligne->nombre;

            if (! isset($parFiliale[$filialeId]) || $nombre > $parFiliale[$filialeId]['nombre']) {
                $parFiliale[$filialeId] = [
                    'nombre' => $nombre,
                    'commercial' => ['id' => (int) $ligne->responsable_id, 'nom' => $ligne->nom, 'prenom' => $ligne->prenom],
                ];
            }
        }

        return $parFiliale;
    }

    /**
     * ADDENDUM (14/10/2026) — la piste la plus dormante PAR FILIALE (signal
     * 2 de points_attention, RG-17, MEME LOGIQUE QUE pistesDormantesPourMembres()
     * ci-dessus, scopee filiale entiere). Le seuil_jours DIFFERE PAR
     * FILIALE (parametre) : MEME PATRON QUE ChargePortefeuille::
     * expressionSeuilNonTravaille() (CASE...WHEN PARAMETRE par filiale_id),
     * injecte dans UNE SEULE requete DISTINCT ON (filiale_id) couvrant TOUT
     * le perimetre — jamais une requete par filiale.
     *
     * @param  list<int>  $perimetreEffectif
     * @return array<int, array{intitule: string, derniere_activite_le: string|null}>
     */
    private function pisteLaPlusDormanteParFiliale(array $perimetreEffectif): array
    {
        if ($perimetreEffectif === []) {
            return [];
        }

        $parties = [];
        $bindings = [];

        foreach ($perimetreEffectif as $filialeId) {
            $seuil = Carbon::now()->subDays($this->parametres->delaiPisteDormanteJours($filialeId));
            $parties[] = 'WHEN ? THEN ?';
            $bindings[] = $filialeId;
            $bindings[] = $seuil->toDateTimeString();
        }

        $expressionSeuil = 'CASE core_piste.filiale_id '.implode(' ', $parties).' END';

        $derniereActiviteParPiste = DB::table('core_activite')
            ->selectRaw('piste_id, MAX(date_heure) as derniere_activite')
            ->whereNotNull('piste_id')
            ->groupBy('piste_id');

        $lignes = Piste::query()
            ->whereIn('core_piste.filiale_id', $perimetreEffectif)
            ->where('core_piste.archive', false)
            ->whereIn('core_piste.statut', ['qualification', 'en_cours', 'offre_emise', 'negociation'])
            ->leftJoinSub($derniereActiviteParPiste, 'derniere_activite_piste', 'derniere_activite_piste.piste_id', '=', 'core_piste.id')
            ->whereRaw(
                "((derniere_activite_piste.derniere_activite IS NULL AND core_piste.created_at < {$expressionSeuil}) ".
                "OR (derniere_activite_piste.derniere_activite < {$expressionSeuil}))",
                array_merge($bindings, $bindings)
            )
            ->selectRaw('core_piste.filiale_id, core_piste.intitule, derniere_activite_piste.derniere_activite, core_piste.created_at')
            ->orderByRaw('core_piste.filiale_id, derniere_activite_piste.derniere_activite ASC, core_piste.created_at ASC, core_piste.id ASC')
            ->toBase()
            ->get();

        $parFiliale = [];

        foreach ($lignes as $ligne) {
            $filialeId = (int) $ligne->filiale_id;
            if (isset($parFiliale[$filialeId])) {
                continue;
            }
            $parFiliale[$filialeId] = [
                'intitule' => $ligne->intitule,
                'derniere_activite_le' => $ligne->derniere_activite !== null ? Carbon::parse($ligne->derniere_activite)->toDateString() : null,
            ];
        }

        return $parFiliale;
    }

    /**
     * ADDENDUM (14/10/2026) — le devis en validation depuis le plus longtemps
     * PAR FILIALE (signal 3 de points_attention). UNE SEULE requete DISTINCT
     * ON (filiale_id), jamais une requete par filiale.
     *
     * @param  list<int>  $perimetreEffectif
     * @return array<int, array{piste_intitule: string, jours: int}>
     */
    private function devisEnValidationPlusAncienParFiliale(array $perimetreEffectif, Carbon $jourDeReference): array
    {
        if ($perimetreEffectif === []) {
            return [];
        }

        $lignes = Devis::query()
            ->whereIn('core_devis.filiale_id', $perimetreEffectif)
            ->where('core_devis.statut', 'en_validation')
            ->join('core_piste', 'core_piste.id', '=', 'core_devis.piste_id')
            ->selectRaw('core_devis.filiale_id, core_piste.intitule, core_devis.created_at')
            ->orderByRaw('core_devis.filiale_id, core_devis.created_at ASC, core_devis.id ASC')
            ->toBase()
            ->get();

        $parFiliale = [];

        foreach ($lignes as $ligne) {
            $filialeId = (int) $ligne->filiale_id;
            if (isset($parFiliale[$filialeId])) {
                continue;
            }
            $parFiliale[$filialeId] = [
                'piste_intitule' => $ligne->intitule,
                'jours' => (int) Carbon::parse($ligne->created_at)->diffInDays($jourDeReference),
            ];
        }

        return $parFiliale;
    }

    /**
     * ADDENDUM (13/10/2026) : QUATRE CHAMPS AJOUTES A TotauxConsolidationSuivi,
     * SOMMES DE LIGNES comme le reste de cette methode (aucun second calcul).
     *
     * @param  array<int, array{pistes: int, pistes_gagnees: int, activites: int, devis_emis: int, montant_devis_emis: int, devis_acceptes: int, montant_devis_acceptes: int, commerciaux: int, portefeuille: int, actions_en_retard: int, nouveaux_clients: int}>  $brut
     * @param  list<int>  $perimetreEffectif
     * @return array<string, mixed>
     */
    private function totaux(array $brut, array $perimetreEffectif): array
    {
        // CE SONT DES SOMMES DE LIGNES, jamais un agregat calcule
        // independamment (API-L7, TotauxConsolidationSuivi).
        $somme = $this->ligneVide();

        foreach ($perimetreEffectif as $filialeId) {
            $ligne = $brut[$filialeId] ?? $this->ligneVide();

            foreach ($ligne as $cle => $valeur) {
                $somme[$cle] += $valeur;
            }
        }

        return [
            'pistes' => $somme['pistes'],
            'pistes_gagnees' => $somme['pistes_gagnees'],
            'activites' => $somme['activites'],
            'devis_emis' => $somme['devis_emis'],
            'montant_devis_emis' => $somme['montant_devis_emis'],
            'montant_devis_acceptes' => $somme['montant_devis_acceptes'],
            'taux_transformation' => $this->indicateurTaux($somme['devis_acceptes'], $somme['devis_emis']),
            'commerciaux' => $somme['commerciaux'],
            'portefeuille' => $somme['portefeuille'],
            'actions_en_retard' => $somme['actions_en_retard'],
            'nouveaux_clients' => $somme['nouveaux_clients'],
        ];
    }

    /**
     * API-L7, schema IndicateurTaux — CHAINE decimale a QUATRE decimales,
     * JAMAIS un float. Calcul recopie a la lettre de la description du
     * schema : intdiv(2 * numerateur * 10000 + denominateur,
     * 2 * denominateur). null SI ET SEULEMENT SI denominateur vaut 0.
     *
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function indicateurTaux(int $numerateur, int $denominateur): array
    {
        if ($denominateur === 0) {
            return ['valeur' => null, 'numerateur' => $numerateur, 'denominateur' => $denominateur];
        }

        $dixMillemes = intdiv(2 * $numerateur * 10000 + $denominateur, 2 * $denominateur);

        return [
            'valeur' => sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000),
            'numerateur' => $numerateur,
            'denominateur' => $denominateur,
        ];
    }

    /**
     * ADDENDUM (13/10/2026) : QUATRE CLES AJOUTEES A DEFAUT ZERO —
     * commerciaux, portefeuille, actions_en_retard, nouveaux_clients.
     *
     * @return array{pistes: int, pistes_gagnees: int, activites: int, devis_emis: int, montant_devis_emis: int, devis_acceptes: int, montant_devis_acceptes: int, commerciaux: int, portefeuille: int, actions_en_retard: int, nouveaux_clients: int}
     */
    private function ligneVide(): array
    {
        return [
            'pistes' => 0,
            'pistes_gagnees' => 0,
            'activites' => 0,
            'devis_emis' => 0,
            'montant_devis_emis' => 0,
            'devis_acceptes' => 0,
            'montant_devis_acceptes' => 0,
            'commerciaux' => 0,
            'portefeuille' => 0,
            'actions_en_retard' => 0,
            'nouveaux_clients' => 0,
        ];
    }

    /**
     * SEPT requetes GROUPEES (GROUP BY filiale_id), constantes quel que soit
     * le nombre de filiales du perimetre — TROIS d'origine (pistes,
     * activites, devis) PLUS QUATRE AJOUTEES (13/10/2026, ecran groupe) :
     * commerciaux, portefeuille, actions_en_retard, nouveaux_clients.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{filiale_id: list<int>|null, du: string|null, au: string|null, type_activite_id: int|null}  $filtres
     * @return array<int, array{pistes: int, pistes_gagnees: int, activites: int, devis_emis: int, montant_devis_emis: int, devis_acceptes: int, montant_devis_acceptes: int, commerciaux: int, portefeuille: int, actions_en_retard: int, nouveaux_clients: int}>
     */
    private function donneesBrutesParFiliale(array $perimetreEffectif, array $filtres): array
    {
        if ($perimetreEffectif === []) {
            return [];
        }

        $pistes = $this->comptesPistes($perimetreEffectif, $filtres['du'], $filtres['au']);
        $activites = $this->comptesActivites($perimetreEffectif, $filtres['du'], $filtres['au'], $filtres['type_activite_id']);
        $devis = $this->comptesDevis($perimetreEffectif, $filtres['du'], $filtres['au']);
        $commerciaux = $this->comptesCommerciauxParFiliale($perimetreEffectif);
        $portefeuille = $this->comptesPortefeuilleParFiliale($perimetreEffectif);
        $actionsEnRetard = $this->comptesActionsEnRetardParFiliale($perimetreEffectif);
        $nouveauxClients = $this->comptesNouveauxClientsParFiliale($perimetreEffectif, $filtres['du'], $filtres['au']);

        $brut = [];

        foreach ($perimetreEffectif as $filialeId) {
            $p = $pistes->get($filialeId);
            $a = $activites->get($filialeId);
            $d = $devis->get($filialeId);
            $c = $commerciaux->get($filialeId);
            $pf = $portefeuille->get($filialeId);
            $ar = $actionsEnRetard->get($filialeId);
            $nc = $nouveauxClients->get($filialeId);

            $brut[$filialeId] = [
                'pistes' => (int) ($p->total ?? 0),
                'pistes_gagnees' => (int) ($p->gagnees ?? 0),
                'activites' => (int) ($a->total ?? 0),
                'devis_emis' => (int) ($d->emis ?? 0),
                'montant_devis_emis' => (int) ($d->montant_emis ?? 0),
                'devis_acceptes' => (int) ($d->acceptes ?? 0),
                'montant_devis_acceptes' => (int) ($d->montant_acceptes ?? 0),
                'commerciaux' => (int) ($c->total ?? 0),
                'portefeuille' => (int) ($pf->total ?? 0),
                'actions_en_retard' => (int) ($ar->total ?? 0),
                'nouveaux_clients' => (int) ($nc->total ?? 0),
            ];
        }

        return $brut;
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function comptesPistes(array $perimetreEffectif, ?string $du, ?string $au): Collection
    {
        return Piste::query()
            ->whereIn('core_piste.filiale_id', $perimetreEffectif)
            ->where('archive', false)
            ->when($du !== null, fn ($requete) => $requete->whereDate('created_at', '>=', $du))
            ->when($au !== null, fn ($requete) => $requete->whereDate('created_at', '<=', $au))
            ->selectRaw('filiale_id, count(*) as total, coalesce(sum(case when statut = ? then 1 else 0 end), 0) as gagnees', ['gagnee'])
            ->groupBy('filiale_id')
            // toBase() : la requete garde le Global Scope deja applique par
            // Piste::query() (il agit sur le Builder AVANT toBase()), mais
            // le resultat n'est plus hydrate en modeles Piste — cette
            // selection groupee ne porte pas les colonnes d'un Piste reel.
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function comptesActivites(array $perimetreEffectif, ?string $du, ?string $au, ?int $typeActiviteId): Collection
    {
        return Activite::query()
            ->whereIn('core_activite.filiale_id', $perimetreEffectif)
            ->when($du !== null, fn ($requete) => $requete->whereDate('date_heure', '>=', $du))
            ->when($au !== null, fn ($requete) => $requete->whereDate('date_heure', '<=', $au))
            // EF-12.6 — N'A AUCUN EFFET sur les grandeurs qui ne derivent
            // pas de core_activite (API-L7, description du parametre).
            ->when($typeActiviteId !== null, fn ($requete) => $requete->where('type_activite_id', $typeActiviteId))
            ->selectRaw('filiale_id, count(*) as total')
            ->groupBy('filiale_id')
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function comptesDevis(array $perimetreEffectif, ?string $du, ?string $au): Collection
    {
        return Devis::query()
            ->whereIn('core_devis.filiale_id', $perimetreEffectif)
            // « devis_emis » = devis sorti du brouillon (date_emission
            // renseignee), quel que soit son statut final ensuite —
            // API-L7 devis_emis/montant_devis_emis.
            ->whereNotNull('date_emission')
            ->when($du !== null, fn ($requete) => $requete->whereDate('date_emission', '>=', $du))
            ->when($au !== null, fn ($requete) => $requete->whereDate('date_emission', '<=', $au))
            ->selectRaw(
                'filiale_id, count(*) as emis, coalesce(sum(total_ht), 0) as montant_emis, coalesce(sum(case when statut = ? then 1 else 0 end), 0) as acceptes, coalesce(sum(case when statut = ? then total_ht else 0 end), 0) as montant_acceptes',
                ['accepte', 'accepte']
            )
            ->groupBy('filiale_id')
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, 13/10/2026, ecran groupe) —
     * commerciaux : nombre d'utilisateurs portant le role 'commercial' par
     * filiale du perimetre effectif, UNE SEULE requete groupee (GROUP BY
     * filiale_id), meme discipline anti-N+1 que le reste de cette methode.
     * Modules\Core\Models\Utilisateur N'A PAS de Global Scope de filiale
     * (ADR-L1-04, filiale_id nullable pour les comptes groupe) : le
     * whereIn('filiale_id', ...) EXPLICITE est donc ICI LA SEULE
     * restriction, pas un doublon d'un Global Scope deja pose (a la
     * difference de comptesPistes()/comptesActivites()/comptesDevis()
     * ci-dessus, dont le whereIn double un Global Scope de nature
     * Commerciale deja applique).
     *
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function comptesCommerciauxParFiliale(array $perimetreEffectif): Collection
    {
        return Utilisateur::query()
            ->whereIn('core_utilisateur.filiale_id', $perimetreEffectif)
            ->whereHas('roles', fn ($requete) => $requete->where('name', 'commercial'))
            ->selectRaw('core_utilisateur.filiale_id, count(*) as total')
            ->groupBy('core_utilisateur.filiale_id')
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * ADDENDUM (13/10/2026) — portefeuille : nombre de comptes ACTIFS
     * (suivi_affectation_compte, scopeActives(), RG-27 STATUTS_ACTIFS) par
     * filiale. AUCUNE JOINTURE dans cette requete : scopeActives() reste
     * donc SANS AMBIGUITE ici (pas de colonne 'statut' homonyme a
     * departager), A LA DIFFERENCE de comptesNonTravaillesListePourMembres()
     * plus haut, qui joint core_tiers/core.utilisateur et doit qualifier
     * explicitement (piege SQLSTATE 42702 deja rencontre sur ce projet).
     *
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function comptesPortefeuilleParFiliale(array $perimetreEffectif): Collection
    {
        return AffectationCompte::query()
            ->whereIn('suivi_affectation_compte.filiale_id', $perimetreEffectif)
            ->actives()
            ->selectRaw('filiale_id, count(*) as total')
            ->groupBy('filiale_id')
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * ADDENDUM (13/10/2026) — actions_en_retard : MEME DEFINITION RG-12 que
     * partout ailleurs dans ce fichier (ActionSuivi::STATUTS_OUVERTS,
     * echeance < aujourd'hui), groupee ICI PAR filiale_id plutot que par
     * responsable_id (actionsEnRetardParMembres() plus haut, utilisee par
     * equipe()).
     *
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function comptesActionsEnRetardParFiliale(array $perimetreEffectif): Collection
    {
        return ActionSuivi::query()
            ->whereIn('suivi_action_suivi.filiale_id', $perimetreEffectif)
            ->whereIn('statut', ActionSuivi::STATUTS_OUVERTS)
            ->where('echeance', '<', Carbon::now()->toDateString())
            ->selectRaw('filiale_id, count(*) as total')
            ->groupBy('filiale_id')
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }

    /**
     * ADDENDUM (13/10/2026) — nouveaux_clients. DECISION, ECRITE ICI POUR
     * NE PAS ETRE DEVINEE, AUCUNE RG NE LA NOMME : « nouveaux clients sur la
     * periode » est lu comme le nombre de core_tiers dont converti_at est
     * NON NUL et tombe dans la fenetre [$du, $au] (borne absente = pas de
     * borne sur ce cote). C'est la lecture la plus litterale compte tenu des
     * colonnes REELLEMENT disponibles sur core_tiers : ni
     * core_historique_statut_tiers.valide_par (une demande VALIDEE n'est pas
     * forcement datee le jour de la conversion effective), ni une colonne de
     * date de conversion distincte n'existent par ailleurs sur cette table.
     * A CONFIRMER — voir rapport de livraison.
     *
     * @param  list<int>  $perimetreEffectif
     * @return Collection<int, \stdClass>
     */
    private function comptesNouveauxClientsParFiliale(array $perimetreEffectif, ?string $du, ?string $au): Collection
    {
        return Tiers::query()
            ->whereIn('core_tiers.filiale_id', $perimetreEffectif)
            ->whereNotNull('converti_at')
            ->when($du !== null, fn ($requete) => $requete->whereDate('converti_at', '>=', $du))
            ->when($au !== null, fn ($requete) => $requete->whereDate('converti_at', '<=', $au))
            ->selectRaw('filiale_id, count(*) as total')
            ->groupBy('filiale_id')
            ->toBase()
            ->get()
            ->keyBy('filiale_id');
    }
}
