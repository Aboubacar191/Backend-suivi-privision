<?php

namespace Modules\Core\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;

/**
 * API-L7 operationId=consulterIndicateursCommerciaux (EF-12.4, Should) —
 * ARCHI-L7 § standards.structure_des_services_de_L7.core : « les six
 * indicateurs se calculent a partir de core SEUL — core_tiers, core_piste,
 * core_devis, core_activite — et le service vit donc dans CORE, consomme
 * par les deux modules sans etre reecrit par aucun ». CINQ DES SIX SONT ICI.
 *
 * LE SIXIEME, couverture_decisionnelle_moyenne, N'EST PAS CALCULE PAR CE
 * SERVICE : sa source est suivi_spectre_piste (Modules\Suivi\Services\
 * CouvertureDecisionnelle, deja livre), et Core NE PEUT PAS reference
 * Modules\Suivi (CLAUDE.md regle 1, seuil references_de_module_dans_core).
 * C'est Modules\Suivi\Http\Controllers\TableauDeBordController::indicateurs()
 * qui COMPOSE les cinq indicateurs de ce service et le sixieme de
 * CouvertureDecisionnelle en UNE seule reponse — deux appels de service,
 * jamais une importation croisee.
 *
 * ARITHMETIQUE ENTIERE DE BOUT EN BOUT (ADR-L7-09) : AUCUN AVG() SQL, AUCUN
 * round()/ceil()/floor(), AUCUN float. SUM et COUNT ramenes SEPAREMENT
 * depuis SQL, puis divises EN PHP avec intdiv(). Couverture de tests
 * exigee : 100 % (ARCHI-L7 seuil couverture_services_de_calcul).
 *
 * ?type_activite_id ET ?categorie_solution_id SONT ACCEPTES PAR LE
 * CONTROLEUR (EF-12.6) MAIS N'ONT AUCUN EFFET ICI, ET C'EST ECRIT PLUTOT QUE
 * TU : aucun des six indicateurs ne derive de core_activite ni de
 * core_categorie_solution/suivi.article — un filtre qui les poserait sans
 * effet serait un piege pour le client (API-L7 description de
 * TypeActiviteIdFiltre : « cette absence d'effet est ECRITE plutot que
 * decouverte »).
 */
final class IndicateursCommerciaux
{
    /**
     * @param  list<int>  $perimetreEffectif  filiale_id du perimetre APRES intersection avec ?filiale_id
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array<string, mixed>
     */
    public function calculer(array $perimetreEffectif, array $filtres): array
    {
        return [
            'taux_conversion_prospect_client' => $this->tauxConversionProspectClient($perimetreEffectif, $filtres),
            'taux_transformation' => $this->tauxTransformation($perimetreEffectif, $filtres),
            'delai_moyen_premier_contact_offre_jours' => $this->delaiMoyenPremierContactOffre($perimetreEffectif, $filtres),
            'ticket_moyen_devis_accepte' => $this->ticketMoyenDevisAccepte($perimetreEffectif, $filtres),
            ...$this->remiseMoyenneConsentie($perimetreEffectif, $filtres),
        ];
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, Ecart 1 « Devis emis et acceptes par
     * mois », 12/10/2026) — API-L7 operationId=
     * consulterEvolutionMensuelleIndicateurs, GET /suivi/indicateurs/
     * evolution-mensuelle (EF-12.4 ADDENDUM). MEMES DEFINITIONS EXACTES que
     * requeteDevisEmis()/requeteDevisAcceptes() ci-dessous (date_emission/
     * date_acceptation, statut='accepte'), groupees PAR MOIS CIVIL plutot
     * qu'agregees sur toute la periode : CE SONT LES DEUX MEMES REQUETES DE
     * BASE, reutilisees telles quelles, auxquelles seul un selectRaw +
     * groupBy sur le mois sont ajoutes.
     *
     * ANCRAGE, DECISION ECRITE ICI POUR NE PAS ETRE DEVINEE (aucune RG ne la
     * nomme) : le DERNIER mois de la serie est le mois civil de
     * $filtres['au'] s'il est fourni, SINON le mois civil COURANT
     * (Carbon::now(), coherent avec 'jour_de_reference' deja rendu par
     * TableauDeBord::indicateurs()). $filtres['du'] N'EST PAS UTILISE ICI :
     * la fenetre est ENTIEREMENT determinee par $nombreMois et l'ancrage,
     * jamais par une intersection avec ?du qui pourrait produire une fenetre
     * plus etroite que $nombreMois, ambigue pour un graphique a nombre de
     * barres fixe (6 sur la maquette).
     *
     * DEUX REQUETES AU TOTAL (devis emis, devis acceptes), CHACUNE GROUPEE
     * PAR MOIS, JAMAIS une requete par mois. LA SERIE EST COMPLETE ET
     * ORDONNEE, du plus ancien au plus recent : un mois sans aucun devis
     * figure avec 0/0, jamais un mois manquant (meme doctrine que Modules\
     * Pilotage\Services\TableauDeBord::evolutionMensuelle()/MoisEvolution,
     * API-L7).
     *
     * ADDENDUM (mission BI commercial, 14/10/2026, decision utilisateur
     * explicite) — 'devis_emis_montant' AJOUTE ADDITIVEMENT (voir son
     * commentaire plus bas) : AUCUNE REQUETE SUPPLEMENTAIRE, meme
     * selectRaw que 'devis_emis'.
     *
     * ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
     * utilisateur explicite) — 'devis_acceptes_montant' AJOUTE
     * SYMETRIQUEMENT : SOMME de total_ht (ENTIER FCFA) sur le MEME ensemble
     * que 'devis_acceptes' (statut='accepte', groupe par date_acceptation),
     * MEME REQUETE, PAS UNE SECONDE (coalesce(sum(total_ht),0) ajoute au
     * selectRaw de requeteDevisAcceptes() ci-dessous).
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return list<array{mois: string, devis_emis: int, devis_emis_montant: int, devis_acceptes: int, devis_acceptes_montant: int}>
     */
    public function evolutionMensuelle(array $perimetreEffectif, array $filtres, int $nombreMois = 6): array
    {
        $ancrage = $filtres['au'] !== null
            ? Carbon::parse($filtres['au'])->startOfMonth()
            : Carbon::now()->startOfMonth();

        $moisListe = [];

        for ($i = $nombreMois - 1; $i >= 0; $i--) {
            $moisListe[] = $ancrage->copy()->subMonths($i)->format('Y-m');
        }

        if ($perimetreEffectif === []) {
            return array_map(
                fn (string $mois): array => ['mois' => $mois, 'devis_emis' => 0, 'devis_emis_montant' => 0, 'devis_acceptes' => 0, 'devis_acceptes_montant' => 0],
                $moisListe
            );
        }

        $filtresFenetre = [
            'equipe_id' => $filtres['equipe_id'],
            'commercial_id' => $filtres['commercial_id'],
            'du' => $ancrage->copy()->subMonths($nombreMois - 1)->toDateString(),
            'au' => $ancrage->copy()->endOfMonth()->toDateString(),
        ];

        $emisParMois = $this->requeteDevisEmis($perimetreEffectif, $filtresFenetre)
            ->selectRaw("DATE_FORMAT(date_emission, '%Y-%m') as mois, count(*) as nombre, coalesce(sum(total_ht), 0) as montant")
            ->groupByRaw("DATE_FORMAT(date_emission, '%Y-%m')")
            ->toBase()
            ->get()
            ->keyBy('mois');

        $acceptesParMois = $this->requeteDevisAcceptes($perimetreEffectif, $filtresFenetre)
            ->selectRaw("DATE_FORMAT(date_acceptation, '%Y-%m') as mois, count(*) as nombre, coalesce(sum(total_ht), 0) as montant")
            ->groupByRaw("DATE_FORMAT(date_acceptation, '%Y-%m')")
            ->toBase()
            ->get()
            ->keyBy('mois');

        return array_map(fn (string $mois): array => [
            'mois' => $mois,
            'devis_emis' => (int) ($emisParMois[$mois]->nombre ?? 0),
            // ADDENDUM (mission BI commercial, 14/10/2026, decision
            // utilisateur explicite) — CHAMP ADDITIF, AUCUN CHAMP EXISTANT
            // RENOMME NI RETIRE (meme discipline que les ADDENDUM
            // precedents de ce service) : SOMME de total_ht (ENTIER FCFA)
            // sur le MEME ensemble que 'devis_emis', PAS UNE SECONDE
            // REQUETE (coalesce(sum(total_ht),0) ajoute au selectRaw
            // ci-dessus, dans la MEME requete groupee par mois).
            'devis_emis_montant' => (int) ($emisParMois[$mois]->montant ?? 0),
            'devis_acceptes' => (int) ($acceptesParMois[$mois]->nombre ?? 0),
            // ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
            // utilisateur explicite) — SYMETRIQUE de 'devis_emis_montant' :
            // SOMME de total_ht sur le MEME ensemble que 'devis_acceptes',
            // PAS UNE SECONDE REQUETE.
            'devis_acceptes_montant' => (int) ($acceptesParMois[$mois]->montant ?? 0),
        ], $moisListe);
    }

    /**
     * ADDENDUM (mission BI dirigeant_groupe, 14/10/2026, decision
     * utilisateur explicite, docs/decisions.md) — GENERALISATION
     * d'evolutionMensuelle() ci-dessus : MEME ANCRAGE, MEME FENETRE DE
     * $nombreMois MOIS, MEMES DEUX REQUETES DE BASE (date_emission non
     * nulle / statut='accepte' sur date_acceptation), mais chacune GROUPEE
     * EN PLUS PAR filiale_id — UNE SEULE requete groupee supplementaire
     * POUR TOUTES LES FILIALES DU PERIMETRE A LA FOIS (jamais une requete
     * par filiale, ET-P03/ADR-L3-03), consommee par Modules\Suivi\Services\
     * TableauDeBord::groupe() pour LigneConsolidationSuivi.evolution_mensuelle
     * (serie PAR FILIALE, a la difference d'evolutionMensuelle() qui agrege
     * tout le perimetre en une seule serie).
     *
     * $filtres['equipe_id'] et $filtres['commercial_id'] NE SONT PAS
     * APPLIQUES ICI (MEME DOCTRINE que parPorteur()) : cette methode sert
     * un ecran dirigeant_groupe ou le perimetre EST deja filiale_id, jamais
     * une equipe ou un commercial.
     *
     * ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
     * utilisateur explicite) — 'devis_acceptes_montant' AJOUTE
     * SYMETRIQUEMENT, MEME DEFINITION QU'evolutionMensuelle() ci-dessus,
     * GROUPEE EN PLUS PAR filiale_id comme le reste de cette methode :
     * AUCUNE REQUETE SUPPLEMENTAIRE, meme selectRaw que 'devis_acceptes'.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array<int, list<array{mois: string, devis_emis: int, devis_emis_montant: int, devis_acceptes: int, devis_acceptes_montant: int}>>
     */
    public function evolutionMensuelleParFiliale(array $perimetreEffectif, array $filtres, int $nombreMois = 6): array
    {
        $ancrage = $filtres['au'] !== null
            ? Carbon::parse($filtres['au'])->startOfMonth()
            : Carbon::now()->startOfMonth();

        $moisListe = [];

        for ($i = $nombreMois - 1; $i >= 0; $i--) {
            $moisListe[] = $ancrage->copy()->subMonths($i)->format('Y-m');
        }

        $serieVide = array_map(
            fn (string $mois): array => ['mois' => $mois, 'devis_emis' => 0, 'devis_emis_montant' => 0, 'devis_acceptes' => 0, 'devis_acceptes_montant' => 0],
            $moisListe
        );

        if ($perimetreEffectif === []) {
            return [];
        }

        $filtresFenetre = [
            'equipe_id' => null,
            'commercial_id' => null,
            'du' => $ancrage->copy()->subMonths($nombreMois - 1)->toDateString(),
            'au' => $ancrage->copy()->endOfMonth()->toDateString(),
        ];

        $emisParFilialeEtMois = $this->requeteDevisEmis($perimetreEffectif, $filtresFenetre)
            ->selectRaw("filiale_id, DATE_FORMAT(date_emission, '%Y-%m') as mois, count(*) as nombre, coalesce(sum(total_ht), 0) as montant")
            ->groupBy('filiale_id')
            ->groupByRaw("DATE_FORMAT(date_emission, '%Y-%m')")
            ->toBase()
            ->get()
            ->groupBy('filiale_id');

        $acceptesParFilialeEtMois = $this->requeteDevisAcceptes($perimetreEffectif, $filtresFenetre)
            ->selectRaw("filiale_id, DATE_FORMAT(date_acceptation, '%Y-%m') as mois, count(*) as nombre, coalesce(sum(total_ht), 0) as montant")
            ->groupBy('filiale_id')
            ->groupByRaw("DATE_FORMAT(date_acceptation, '%Y-%m')")
            ->toBase()
            ->get()
            ->groupBy('filiale_id');

        $resultats = [];

        foreach ($perimetreEffectif as $filialeId) {
            $emisParMois = ($emisParFilialeEtMois->get($filialeId) ?? collect())->keyBy('mois');
            $acceptesParMois = ($acceptesParFilialeEtMois->get($filialeId) ?? collect())->keyBy('mois');

            $resultats[$filialeId] = array_map(fn (string $mois): array => [
                'mois' => $mois,
                'devis_emis' => (int) ($emisParMois[$mois]->nombre ?? 0),
                'devis_emis_montant' => (int) ($emisParMois[$mois]->montant ?? 0),
                'devis_acceptes' => (int) ($acceptesParMois[$mois]->nombre ?? 0),
                'devis_acceptes_montant' => (int) ($acceptesParMois[$mois]->montant ?? 0),
            ], $moisListe);
        }

        return $resultats;
    }

    /**
     * ADDENDUM (mission BI commercial, 14/10/2026, decision utilisateur
     * explicite) — expose EN LECTURE SEULE l'agregat (nombre, montant total
     * HT) des devis EMIS d'un perimetre/filtres donnes, REUTILISANT
     * requeteDevisEmis() SANS EN DUPLIQUER LA REQUETE DE BASE : methode
     * PUBLIQUE ETROITE (une seule selectRaw ajoutee a la requete deja
     * existante), preferee a un elargissement de visibilite de
     * requeteDevisEmis() elle-meme — AUCUN appelant existant (tauxTransformation(),
     * ticketMoyenDevisAccepte(), evolutionMensuelle()) n'est affecte par cet
     * ajout.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array{nombre: int, montant_total_ht: int}
     */
    public function devisEmisAgregat(array $perimetreEffectif, array $filtres): array
    {
        if ($perimetreEffectif === []) {
            return ['nombre' => 0, 'montant_total_ht' => 0];
        }

        $ligne = $this->requeteDevisEmis($perimetreEffectif, $filtres)
            ->selectRaw('count(*) as nombre, coalesce(sum(total_ht), 0) as montant_total_ht')
            ->toBase()
            ->first();

        return [
            'nombre' => (int) ($ligne->nombre ?? 0),
            'montant_total_ht' => (int) ($ligne->montant_total_ht ?? 0),
        ];
    }

    /**
     * ADDENDUM (mission BI commercial, 14/10/2026, decision utilisateur
     * explicite) — expose PUBLIQUEMENT, SANS LA DUPLIQUER, la FORME DE
     * CALCUL d'un IndicateurTaux (arrondi demi-superieur en dix-milliemes,
     * ADR-L7-09) a partir d'un numerateur et d'un denominateur DEJA CONNUS
     * de l'appelant — indicateurTaux() reste PRIVEE et UNIQUE PROPRIETAIRE
     * de la formule ; cette methode n'en est qu'un relais etroit, utilise
     * par Modules\Suivi\Services\TableauDeBord::ficheCommerciale() pour
     * deriver « taux par mois = devis_acceptes/devis_emis » a partir des
     * DEUX COMPTEURS DEJA RENDUS par evolutionMensuelle(), SANS reecrire
     * l'arithmetique une troisieme fois sur ce projet.
     *
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    public function tauxDepuisCompteurs(int $numerateur, int $denominateur): array
    {
        return $this->indicateurTaux($numerateur, $denominateur);
    }

    /**
     * ADDENDUM (mission BACKEND-suivi, Ecart 2 « Par commercial », 12/10/2026)
     * — GENERALISATION de tauxTransformation(), delaiMoyenPremierContactOffre()
     * et de la variante TAUX de remiseMoyenneConsentie() : MEME DEFINITION,
     * MEME ARITHMETIQUE ENTIERE, mais GROUPEES PAR core_piste.porteur_id
     * (le PORTEUR REEL, pas ?commercial_id) au lieu d'etre agregees sur tout
     * le perimetre. N'AJOUTE AUCUNE QUATRIEME GRANDEUR : couverture_
     * decisionnelle_moyenne vit dans suivi_spectre_piste et reste calculee
     * par Modules\Suivi\Services\TableauDeBord (CLAUDE.md regle 1, Core NE
     * PEUT PAS referencer Suivi).
     *
     * TROIS REQUETES AU TOTAL (une par grandeur), CHACUNE GROUPEE PAR
     * porteur_id, JAMAIS une requete par commercial. $filtres['equipe_id']
     * et $filtres['commercial_id'] NE SONT PAS APPLIQUES ICI : $porteurIds
     * EST DEJA le perimetre exact demande (resolu par l'appelant, Modules\
     * Suivi\Services\TableauDeBord, a partir de la MEME resolution d'equipe
     * que TableauDeBord::equipe()) ; les reappliquer en plus serait soit
     * redondant soit contradictoire si l'equipe a ete resolue IMPLICITEMENT
     * (responsable_commercial sans ?equipe_id dans la requete).
     *
     * CHAQUE $porteurIds RECOIT UNE LIGNE, MEME SANS AUCUNE DONNEE (valeur
     * null, numerateur et denominateur a 0) : JAMAIS UNE CLE ABSENTE, meme
     * philosophie que Modules\Suivi\Services\ChargePortefeuille::
     * pourCommerciaux() (« un commercial sans portefeuille est l'information
     * cherchee »).
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @param  list<int>  $porteurIds
     * @return array<int, array{taux_transformation: array{valeur: string|null, numerateur: int, denominateur: int}, delai_moyen_premier_contact_offre_jours: array{valeur: int|null, numerateur: int, denominateur: int}, remise_moyenne_consentie_taux: array{valeur: string|null, numerateur: int, denominateur: int}}>
     */
    public function parPorteur(array $perimetreEffectif, array $filtres, array $porteurIds): array
    {
        if ($perimetreEffectif === [] || $porteurIds === []) {
            return array_fill_keys($porteurIds, [
                'taux_transformation' => $this->indicateurTauxVide(),
                'delai_moyen_premier_contact_offre_jours' => $this->indicateurMontantVide(),
                'remise_moyenne_consentie_taux' => $this->indicateurTauxVide(),
            ]);
        }

        $tauxParPorteur = $this->tauxTransformationParPorteur($perimetreEffectif, $filtres, $porteurIds);
        $delaiParPorteur = $this->delaiMoyenPremierContactOffreParPorteur($perimetreEffectif, $filtres, $porteurIds);
        $remiseParPorteur = $this->remiseMoyenneConsentieTauxParPorteur($perimetreEffectif, $filtres, $porteurIds);

        $resultats = [];

        foreach ($porteurIds as $porteurId) {
            $resultats[$porteurId] = [
                'taux_transformation' => $tauxParPorteur[$porteurId] ?? $this->indicateurTauxVide(),
                'delai_moyen_premier_contact_offre_jours' => $delaiParPorteur[$porteurId] ?? $this->indicateurMontantVide(),
                'remise_moyenne_consentie_taux' => $remiseParPorteur[$porteurId] ?? $this->indicateurTauxVide(),
            ];
        }

        return $resultats;
    }

    /**
     * DECISION, ECRITE ICI POUR NE PAS ETRE DEVINEE (aucune RG ne la nomme) :
     * DENOMINATEUR = tiers non archives (statut IN prospect/client/
     * ancien_client) du perimetre, filtres sur created_at ; NUMERATEUR =
     * le sous-ensemble converti (statut IN client/ancien_client, ou
     * converti_at renseigne). A CONFIRMER PAR UN ADDENDUM (rapport de
     * livraison).
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function tauxConversionProspectClient(array $perimetreEffectif, array $filtres): array
    {
        if ($perimetreEffectif === []) {
            return $this->indicateurTauxVide();
        }

        $ligne = Tiers::query()
            ->whereIn('filiale_id', $perimetreEffectif)
            ->whereIn('statut', ['prospect', 'client', 'ancien_client'])
            ->when($filtres['commercial_id'] !== null, fn ($requete) => $requete->where('titulaire_id', $filtres['commercial_id']))
            ->when($filtres['equipe_id'] !== null, fn ($requete) => $requete->whereHas(
                'titulaire',
                fn ($sous) => $sous->where('equipe_id', $filtres['equipe_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('created_at', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('created_at', '<=', $filtres['au']))
            ->selectRaw("count(*) as denominateur, coalesce(sum(case when statut in ('client', 'ancien_client') then 1 else 0 end), 0) as numerateur")
            ->toBase()
            ->first();

        return $this->indicateurTaux((int) ($ligne->numerateur ?? 0), (int) ($ligne->denominateur ?? 0));
    }

    /**
     * MEME DEFINITION QUE LigneConsolidationSuivi.taux_transformation
     * (API-L7, deja livre par Modules\Suivi\Services\TableauDeBord::groupe())
     * : devis ACCEPTES / devis EMIS (date_emission renseignee), sur
     * date_emission.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function tauxTransformation(array $perimetreEffectif, array $filtres): array
    {
        if ($perimetreEffectif === []) {
            return $this->indicateurTauxVide();
        }

        $ligne = $this->requeteDevisEmis($perimetreEffectif, $filtres)
            ->selectRaw("count(*) as denominateur, coalesce(sum(case when statut = 'accepte' then 1 else 0 end), 0) as numerateur")
            ->toBase()
            ->first();

        return $this->indicateurTaux((int) ($ligne->numerateur ?? 0), (int) ($ligne->denominateur ?? 0));
    }

    /**
     * DECISION, ECRITE ICI POUR NE PAS ETRE DEVINEE : « offre » designe le
     * PREMIER devis EMIS de la piste (meme critere que Pilotage\Services\
     * SuiviDePeriode::offresEmisesParMois, RG-P11 — « offre » = devis emis).
     * Delai = MIN(devis.date_emission) - piste.date_premier_contact, en
     * JOURS CIVILS ENTIERS (soustraction de deux DATES Postgres, jamais une
     * division d'heures). Les diffs NEGATIFS (devis emis avant le premier
     * contact enregistre, donnee incoherente) sont EXCLUS plutot que de
     * fausser la moyenne avec un delai negatif.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array{valeur: int|null, numerateur: int, denominateur: int}
     */
    private function delaiMoyenPremierContactOffre(array $perimetreEffectif, array $filtres): array
    {
        if ($perimetreEffectif === []) {
            return $this->indicateurMontantVide();
        }

        $ligne = Piste::query()
            ->whereIn('core_piste.filiale_id', $perimetreEffectif)
            ->whereNotNull('date_premier_contact')
            ->when($filtres['commercial_id'] !== null, fn ($requete) => $requete->where('porteur_id', $filtres['commercial_id']))
            ->when($filtres['equipe_id'] !== null, fn ($requete) => $requete->whereHas(
                'porteur',
                fn ($sous) => $sous->where('equipe_id', $filtres['equipe_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('date_premier_contact', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('date_premier_contact', '<=', $filtres['au']))
            ->joinSub(
                Devis::query()->selectRaw('piste_id, min(date_emission) as premiere_offre')
                    ->whereNotNull('date_emission')
                    ->groupBy('piste_id'),
                'premiere_offre_par_piste',
                'premiere_offre_par_piste.piste_id',
                '=',
                'core_piste.id'
            )
            ->whereColumn('premiere_offre_par_piste.premiere_offre', '>=', 'core_piste.date_premier_contact')
            ->selectRaw('count(*) as denominateur, coalesce(sum(DATEDIFF(premiere_offre_par_piste.premiere_offre, core_piste.date_premier_contact)), 0) as numerateur')
            ->toBase()
            ->first();

        return $this->indicateurMontant((int) ($ligne->numerateur ?? 0), (int) ($ligne->denominateur ?? 0));
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array{valeur: int|null, numerateur: int, denominateur: int}
     */
    private function ticketMoyenDevisAccepte(array $perimetreEffectif, array $filtres): array
    {
        if ($perimetreEffectif === []) {
            return $this->indicateurMontantVide();
        }

        $ligne = $this->requeteDevisAcceptes($perimetreEffectif, $filtres)
            ->selectRaw('count(*) as denominateur, coalesce(sum(total_ht), 0) as numerateur')
            ->toBase()
            ->first();

        return $this->indicateurMontant((int) ($ligne->numerateur ?? 0), (int) ($ligne->denominateur ?? 0));
    }

    /**
     * REMISE MOYENNE CONSENTIE, SOUS DEUX FORMES (ARCHI-L7 standards.
     * arithmetique_des_indicateurs, EF-12.4) — UN SEUL INDICATEUR, deux
     * transports. core_devis.remise_globale est un POURCENTAGE stocke en
     * chaine decimale a deux decimales (« 10.00 » = dix pour cent, JAMAIS un
     * montant — commentaire de Modules\Core\Models\Devis). CONVERSION EN
     * DIX-MILLIEMES SANS FLOTTANT : remise_e4 = round(remise_globale x 100),
     * fait EN SQL par un cast entier sur (remise_globale * 100), jamais par
     * floatval() PHP. MONTANT PAR DEVIS = intdiv(total_ht x remise_e4,
     * 10000) — la part de total_ht qu'une remise de ce taux represente,
     * DECISION ECRITE ICI POUR NE PAS ETRE DEVINEE (aucune RG ne nomme le
     * mode de calcul du montant ; reconstruire un prix catalogue avant
     * remise serait tout aussi defendable — a confirmer, voir rapport de
     * livraison).
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return array{remise_moyenne_consentie_montant: array{valeur: int|null, numerateur: int, denominateur: int}, remise_moyenne_consentie_taux: array{valeur: string|null, numerateur: int, denominateur: int}}
     */
    private function remiseMoyenneConsentie(array $perimetreEffectif, array $filtres): array
    {
        if ($perimetreEffectif === []) {
            return [
                'remise_moyenne_consentie_montant' => $this->indicateurMontantVide(),
                'remise_moyenne_consentie_taux' => $this->indicateurTauxVide(),
            ];
        }

        /** @var Collection<int, \stdClass> $lignes */
        $lignes = $this->requeteDevisAcceptes($perimetreEffectif, $filtres)
            ->select(['total_ht', 'remise_globale'])
            ->toBase()
            ->get();

        $compte = $lignes->count();
        $sommeMontant = 0;
        $sommeTauxE4 = 0;

        foreach ($lignes as $ligne) {
            $remiseE4 = $this->pourcentageEnDixMilliemes((string) $ligne->remise_globale);
            $sommeMontant += intdiv((int) $ligne->total_ht * $remiseE4, 10000);
            $sommeTauxE4 += $remiseE4;
        }

        return [
            'remise_moyenne_consentie_montant' => $this->indicateurMontant($sommeMontant, $compte),
            'remise_moyenne_consentie_taux' => $this->indicateurTauxDepuisSommeE4($sommeTauxE4, $compte),
        ];
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return Builder<Devis>
     */
    private function requeteDevisEmis(array $perimetreEffectif, array $filtres): Builder
    {
        return Devis::query()
            ->whereIn('filiale_id', $perimetreEffectif)
            ->whereNotNull('date_emission')
            ->when($filtres['commercial_id'] !== null, fn ($requete) => $requete->whereHas(
                'piste',
                fn ($sous) => $sous->where('porteur_id', $filtres['commercial_id'])
            ))
            ->when($filtres['equipe_id'] !== null, fn ($requete) => $requete->whereHas(
                'piste.porteur',
                fn ($sous) => $sous->where('equipe_id', $filtres['equipe_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('date_emission', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('date_emission', '<=', $filtres['au']));
    }

    /**
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @return Builder<Devis>
     */
    private function requeteDevisAcceptes(array $perimetreEffectif, array $filtres): Builder
    {
        return Devis::query()
            ->whereIn('filiale_id', $perimetreEffectif)
            ->where('statut', 'accepte')
            ->when($filtres['commercial_id'] !== null, fn ($requete) => $requete->whereHas(
                'piste',
                fn ($sous) => $sous->where('porteur_id', $filtres['commercial_id'])
            ))
            ->when($filtres['equipe_id'] !== null, fn ($requete) => $requete->whereHas(
                'piste.porteur',
                fn ($sous) => $sous->where('equipe_id', $filtres['equipe_id'])
            ))
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('date_acceptation', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('date_acceptation', '<=', $filtres['au']));
    }

    /**
     * ADDENDUM (Ecart 2, 12/10/2026) — GENERALISATION de tauxTransformation()
     * PAR core_piste.porteur_id. JOINT core_piste (necessaire pour exposer
     * porteur_id au SELECT/GROUP BY, ce que whereHas() ne permet pas :
     * requeteDevisEmis() ne peut donc pas etre reutilisee ici). CHAQUE
     * COLONNE EST QUALIFIEE (core_devis.statut / core_piste.porteur_id) :
     * 'statut' et 'filiale_id' existent SUR LES DEUX TABLES jointes, piege
     * deja rencontre deux fois sur ce projet (SQLSTATE 42702).
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @param  list<int>  $porteurIds
     * @return array<int, array{valeur: string|null, numerateur: int, denominateur: int}>
     */
    private function tauxTransformationParPorteur(array $perimetreEffectif, array $filtres, array $porteurIds): array
    {
        $lignes = Devis::query()
            ->whereIn('core_devis.filiale_id', $perimetreEffectif)
            ->whereNotNull('core_devis.date_emission')
            ->join('core_piste', 'core_piste.id', '=', 'core_devis.piste_id')
            ->whereIn('core_piste.porteur_id', $porteurIds)
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('core_devis.date_emission', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('core_devis.date_emission', '<=', $filtres['au']))
            ->selectRaw(
                "core_piste.porteur_id, count(*) as denominateur, coalesce(sum(case when core_devis.statut = 'accepte' then 1 else 0 end), 0) as numerateur"
            )
            ->groupBy('core_piste.porteur_id')
            ->toBase()
            ->get();

        $resultats = [];

        foreach ($lignes as $ligne) {
            $resultats[(int) $ligne->porteur_id] = $this->indicateurTaux((int) $ligne->numerateur, (int) $ligne->denominateur);
        }

        return $resultats;
    }

    /**
     * ADDENDUM (Ecart 2, 12/10/2026) — GENERALISATION de
     * delaiMoyenPremierContactOffre() PAR core_piste.porteur_id. MEME
     * DEFINITION, MEME jointure sur la sous-requete premiere_offre_par_piste,
     * MEME exclusion des diffs negatifs. TOUTES LES COLONNES DE core_piste
     * SONT QUALIFIEES : AUCUN JOIN SUPPLEMENTAIRE n'est ajoute ici (la seule
     * jointure est la sous-requete deja aliasee premiere_offre_par_piste,
     * sans colonne homonyme), mais la qualification est maintenue PAR
     * COHERENCE avec le reste de cette generalisation.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @param  list<int>  $porteurIds
     * @return array<int, array{valeur: int|null, numerateur: int, denominateur: int}>
     */
    private function delaiMoyenPremierContactOffreParPorteur(array $perimetreEffectif, array $filtres, array $porteurIds): array
    {
        $lignes = Piste::query()
            ->whereIn('core_piste.filiale_id', $perimetreEffectif)
            ->whereIn('core_piste.porteur_id', $porteurIds)
            ->whereNotNull('core_piste.date_premier_contact')
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('core_piste.date_premier_contact', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('core_piste.date_premier_contact', '<=', $filtres['au']))
            ->joinSub(
                Devis::query()->selectRaw('piste_id, min(date_emission) as premiere_offre')
                    ->whereNotNull('date_emission')
                    ->groupBy('piste_id'),
                'premiere_offre_par_piste',
                'premiere_offre_par_piste.piste_id',
                '=',
                'core_piste.id'
            )
            ->whereColumn('premiere_offre_par_piste.premiere_offre', '>=', 'core_piste.date_premier_contact')
            ->selectRaw('core_piste.porteur_id, count(*) as denominateur, coalesce(sum(DATEDIFF(premiere_offre_par_piste.premiere_offre, core_piste.date_premier_contact)), 0) as numerateur')
            ->groupBy('core_piste.porteur_id')
            ->toBase()
            ->get();

        $resultats = [];

        foreach ($lignes as $ligne) {
            $resultats[(int) $ligne->porteur_id] = $this->indicateurMontant((int) $ligne->numerateur, (int) $ligne->denominateur);
        }

        return $resultats;
    }

    /**
     * ADDENDUM (Ecart 2, 12/10/2026) — GENERALISATION de la variante TAUX de
     * remiseMoyenneConsentie() PAR core_piste.porteur_id : MEME BOUCLE PHP
     * DE PARSING (aucun floatval(), pourcentageEnDixMilliemes() reste
     * l'unique conversion), mais ACCUMULEE SEPAREMENT PAR PORTEUR plutot que
     * dans un seul total. UNE SEULE REQUETE SQL (JOIN core_piste pour
     * exposer porteur_id), jamais une requete par commercial.
     *
     * @param  list<int>  $perimetreEffectif
     * @param  array{equipe_id: int|null, commercial_id: int|null, du: string|null, au: string|null}  $filtres
     * @param  list<int>  $porteurIds
     * @return array<int, array{valeur: string|null, numerateur: int, denominateur: int}>
     */
    private function remiseMoyenneConsentieTauxParPorteur(array $perimetreEffectif, array $filtres, array $porteurIds): array
    {
        $lignes = Devis::query()
            ->whereIn('core_devis.filiale_id', $perimetreEffectif)
            ->where('core_devis.statut', 'accepte')
            ->join('core_piste', 'core_piste.id', '=', 'core_devis.piste_id')
            ->whereIn('core_piste.porteur_id', $porteurIds)
            ->when($filtres['du'] !== null, fn ($requete) => $requete->whereDate('core_devis.date_acceptation', '>=', $filtres['du']))
            ->when($filtres['au'] !== null, fn ($requete) => $requete->whereDate('core_devis.date_acceptation', '<=', $filtres['au']))
            ->select(['core_piste.porteur_id', 'core_devis.remise_globale'])
            ->toBase()
            ->get();

        $sommesParPorteur = [];
        $comptesParPorteur = [];

        foreach ($lignes as $ligne) {
            $porteurId = (int) $ligne->porteur_id;
            $remiseE4 = $this->pourcentageEnDixMilliemes((string) $ligne->remise_globale);
            $sommesParPorteur[$porteurId] = ($sommesParPorteur[$porteurId] ?? 0) + $remiseE4;
            $comptesParPorteur[$porteurId] = ($comptesParPorteur[$porteurId] ?? 0) + 1;
        }

        $resultats = [];

        foreach ($sommesParPorteur as $porteurId => $sommeE4) {
            $resultats[$porteurId] = $this->indicateurTauxDepuisSommeE4($sommeE4, $comptesParPorteur[$porteurId]);
        }

        return $resultats;
    }

    /**
     * UNIQUE conversion chaine pourcentage -> dix-milliemes de ce service
     * (pas d'appel a Modules\Pilotage\Services\CalculCascade : Core NE PEUT
     * PAS referencer Pilotage). Parse par expression reguliere, N'APPELLE
     * JAMAIS floatval(). '10.00' -> 1000 ; '7.50' -> 750.
     */
    private function pourcentageEnDixMilliemes(string $pourcentage): int
    {
        if (preg_match('/^(\d+)\.(\d{2})$/', $pourcentage, $correspondances) !== 1) {
            throw new DonneeInvalideMetier(
                'format_remise_invalide',
                "La remise '{$pourcentage}' ne respecte pas le format attendu a deux decimales."
            );
        }

        return ((int) $correspondances[1]) * 100 + ((int) $correspondances[2]) * 10;
    }

    /**
     * API-L7 schema IndicateurTaux — CAS STANDARD : numerateur/denominateur
     * sont des COMPTAGES bruts (COUNT/SUM ramenes de SQL), le facteur
     * dix-milliemes est applique ICI.
     *
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function indicateurTaux(int $numerateur, int $denominateur): array
    {
        if ($denominateur === 0) {
            return $this->indicateurTauxVide();
        }

        $dixMillemes = intdiv(2 * $numerateur * 10000 + $denominateur, 2 * $denominateur);

        return ['valeur' => $this->chaineQuatreDecimales($dixMillemes), 'numerateur' => $numerateur, 'denominateur' => $denominateur];
    }

    /**
     * CAS PARTICULIER, PROPRE A remise_moyenne_consentie_taux : le
     * numerateur EST DEJA une somme de valeurs en dix-milliemes (chaque
     * devis contribue son PROPRE taux, deja mis a l'echelle) — la moyenne
     * est donc demiSup(somme, compte), SANS second facteur 10000 (la
     * formule standard d'indicateurTaux() double le facteur d'echelle ici,
     * ce serait faux).
     *
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function indicateurTauxDepuisSommeE4(int $sommeE4, int $compte): array
    {
        if ($compte === 0) {
            return $this->indicateurTauxVide();
        }

        $dixMillemes = intdiv(2 * $sommeE4 + $compte, 2 * $compte);

        return ['valeur' => $this->chaineQuatreDecimales($dixMillemes), 'numerateur' => $sommeE4, 'denominateur' => $compte];
    }

    /**
     * API-L7 schemas IndicateurMontant / IndicateurDelai — meme forme
     * (arrondi demi-superieur), reutilisee pour les deux : la seule
     * difference entre un montant FCFA et un delai en jours est l'unite,
     * pas le calcul.
     *
     * @return array{valeur: int|null, numerateur: int, denominateur: int}
     */
    private function indicateurMontant(int $numerateur, int $denominateur): array
    {
        if ($denominateur === 0) {
            return $this->indicateurMontantVide();
        }

        return [
            'valeur' => intdiv(2 * $numerateur + $denominateur, 2 * $denominateur),
            'numerateur' => $numerateur,
            'denominateur' => $denominateur,
        ];
    }

    /**
     * @return array{valeur: null, numerateur: int, denominateur: int}
     */
    private function indicateurTauxVide(): array
    {
        return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
    }

    /**
     * @return array{valeur: null, numerateur: int, denominateur: int}
     */
    private function indicateurMontantVide(): array
    {
        return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
    }

    private function chaineQuatreDecimales(int $dixMillemes): string
    {
        return sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000);
    }
}
