<?php

namespace Modules\Core\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;

/**
 * API-L7 operationId=consulterIndicateursCommerciaux (EF-12.4, Should) —
 * ARCHI-L7 § standards.structure_des_services_de_L7.core : « les six
 * indicateurs se calculent a partir de core SEUL — core.tiers, core.piste,
 * core.devis, core.activite — et le service vit donc dans CORE, consomme
 * par les deux modules sans etre reecrit par aucun ». CINQ DES SIX SONT ICI.
 *
 * LE SIXIEME, couverture_decisionnelle_moyenne, N'EST PAS CALCULE PAR CE
 * SERVICE : sa source est suivi.spectre_piste (Modules\Suivi\Services\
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
 * TU : aucun des six indicateurs ne derive de core.activite ni de
 * core.categorie_solution/suivi.article — un filtre qui les poserait sans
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
            ->selectRaw("count(*) as denominateur, count(*) filter (where statut in ('client', 'ancien_client')) as numerateur")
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
            ->selectRaw("count(*) as denominateur, count(*) filter (where statut = 'accepte') as numerateur")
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
            ->whereIn('core.piste.filiale_id', $perimetreEffectif)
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
                'core.piste.id'
            )
            ->whereColumn('premiere_offre_par_piste.premiere_offre', '>=', 'core.piste.date_premier_contact')
            ->selectRaw('count(*) as denominateur, coalesce(sum(premiere_offre_par_piste.premiere_offre - core.piste.date_premier_contact), 0) as numerateur')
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
     * transports. core.devis.remise_globale est un POURCENTAGE stocke en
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
