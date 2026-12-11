<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Http\Resources\ClassementCommerciauxResource;
use Modules\Suivi\Http\Resources\EvolutionMensuelleIndicateursResource;
use Modules\Suivi\Http\Resources\FicheCommercialeSuiviResource;
use Modules\Suivi\Http\Resources\FrequenceActivitesCommercialResource;
use Modules\Suivi\Http\Resources\IndicateursCommerciauxResource;
use Modules\Suivi\Http\Resources\TableauBordCommercialSuiviResource;
use Modules\Suivi\Http\Resources\TableauBordEquipeSuiviResource;
use Modules\Suivi\Http\Resources\TableauDeBordGroupeResource;
use Modules\Suivi\Services\TableauDeBord;

/**
 * API-L7 tag « Tableaux de bord suivi » — GET /suivi/tableaux-de-bord/
 * commercial (EF-12.1), /equipe (EF-12.2), /groupe (EF-12.3,
 * ARCHI-L7-ADDENDUM, ADR-L7-11), /classement-commerciaux (mission BI
 * dirigeant_groupe, 13/10/2026, decision utilisateur explicite) et GET
 * /suivi/indicateurs (EF-12.4, Should). groupe() ET classementCommerciaux()
 * VIVENT SOUS LE GROUPE ['auth:sanctum', 'module.consolide:suivi',
 * 'contexte.filiale'] ; commercial()/frequenceActivites()/fiche()/equipe()
 * SOUS ['auth:sanctum', 'module:suivi', 'contexte.filiale'] ;
 * indicateurs()/evolutionMensuelle() SOUS LEUR PROPRE GROUPE ['auth:sanctum',
 * 'module.repli_perimetre:suivi', 'contexte.filiale'] (BUG-L7-04,
 * docs/decisions.md, 22/10/2026 — routes/api.php fait foi).
 *
 * CONTROLEUR MINCE (CLAUDE.md § 2) : aucune requete base, aucun calcul —
 * delegue integralement a Modules\Suivi\Services\TableauDeBord.
 */
class TableauDeBordController extends ControllerAbstrait
{
    public function __construct(private readonly TableauDeBord $service) {}

    public function groupe(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('voirGroupe', TableauDeBord::class);

        $filtres = $this->validerFiltresGroupe($request);

        $donnees = $this->service->groupe($utilisateur, $filtres);

        return (new TableauDeBordGroupeResource($donnees))->response();
    }

    /**
     * ADDENDUM (mission BI dirigeant_groupe, 13/10/2026, decision
     * utilisateur explicite) — API-L7 operationId=classementCommerciauxSuivi,
     * GET /suivi/tableaux-de-bord/classement-commerciaux. MEME GROUPE DE
     * MIDDLEWARE QUE groupe() (routes/api.php : ['auth:sanctum',
     * 'module.consolide:suivi', 'contexte.filiale']) ET MEME POLICY
     * (voirGroupe, dirigeant_groupe SEUL — admin_groupe exclu, ADR-L1-11) :
     * AUCUNE AUTORISATION NOUVELLE N'EST INTRODUITE.
     *
     * ADDENDUM (14/10/2026, decision utilisateur explicite — reproduction
     * fidele de capture_groupe_classement_commerciaux.png) : ?filiale_id
     * EST DESORMAIS ACCEPTE (CHANGE : absent jusqu'au 13/10/2026), MEME
     * COMPOSANT PARTAGE FilialeIdFiltre ET MEME DOCTRINE QUE groupe()
     * (INTERSECTE AVEC LE PERIMETRE DE SUPERVISION, JAMAIS AJOUTE — voir
     * validerFiltresClassementCommerciaux() ci-dessous).
     */
    public function classementCommerciaux(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('voirGroupe', TableauDeBord::class);

        $filtres = $this->validerFiltresClassementCommerciaux($request);

        $donnees = $this->service->classementCommerciaux($utilisateur, $filtres);

        return (new ClassementCommerciauxResource($donnees))->response();
    }

    /**
     * API-L7 operationId=tableauDeBordCommercialSuivi — ARB-L7-09 :
     * ?commercial_id est un SUJET, pas un filtre. ABSENT : l'appelant
     * lui-meme. PRESENT : resolu SANS findOrFail (un compte inexistant et
     * un compte hors perimetre d'encadrement rendent le MEME 403,
     * indiscernables a dessein — sinon cette route serait un oracle
     * d'existence de comptes).
     */
    public function commercial(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $donnees = $request->validate([
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
            'type_activite_id' => ['sometimes', 'integer', 'min:1'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $sujet = isset($donnees['commercial_id'])
            ? Utilisateur::query()->find($donnees['commercial_id'])
            : $utilisateur;

        $this->authorize('voirCommercial', [TableauDeBord::class, $sujet]);

        if ($sujet === null) {
            // INATTEIGNABLE A L'EXECUTION : TableauDeBordPolicy::
            // voirCommercial() retourne false pour un sujet null, ce qui
            // fait deja lever authorize() ci-dessus. Narrowing pour
            // Larastan uniquement (assert() et @var inline interdits par la
            // consigne du projet, voir Modules\Core\Http\Resources\Concerns\
            // FormateDate) : l'autorisation reste PORTEE PAR LA POLICY, pas
            // par ce garde.
            throw new AuthorizationException;
        }

        $filiale = Filiale::query()->findOrFail($this->filialeDuContexte($request, $utilisateur));

        $filtres = [
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
            'type_activite_id' => isset($donnees['type_activite_id']) ? (int) $donnees['type_activite_id'] : null,
            'categorie_solution_id' => isset($donnees['categorie_solution_id']) ? (int) $donnees['categorie_solution_id'] : null,
        ];

        $resultat = $this->service->commercial($sujet, $filiale, $filtres);

        return (new TableauBordCommercialSuiviResource($resultat))->response();
    }

    /**
     * ADDENDUM (mission BI commercial, 14/10/2026, decision utilisateur
     * explicite — PAS une maquette) — API-L7 operationId=
     * frequenceActivitesCommercialSuivi, GET /suivi/tableaux-de-bord/
     * commercial/frequence-activites. MEME RESOLUTION DE SUJET ET MEME
     * POLICY QUE commercial() CI-DESSUS (ARB-L7-09, TableauDeBordPolicy::
     * voirCommercial(), REUTILISEE SANS SECONDE DEFINITION) : ?commercial_id
     * est un SUJET, pas un filtre. ABSENT : l'appelant lui-meme. PRESENT :
     * resolu SANS findOrFail (un compte inexistant et un compte hors
     * perimetre d'encadrement rendent le MEME 403, indiscernables a dessein).
     *
     * CONTRAIREMENT A commercial(), AUCUNE Filiale DE CONTEXTE N'EST
     * RESOLUE NI PASSEE AU SERVICE : Modules\Suivi\Services\TableauDeBord::
     * frequenceActivites() s'appuie EXCLUSIVEMENT sur le Global Scope de
     * core_activite (perimetreCommercial() de l'APPELANT authentifie), deja
     * suffisant puisque la Policy vient de verifier que ce perimetre
     * contient la filiale de $sujet (voir le docblock du service).
     */
    public function frequenceActivites(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $donnees = $request->validate([
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'periode' => ['required', 'in:semaine,mois'],
        ]);

        $sujet = isset($donnees['commercial_id'])
            ? Utilisateur::query()->find($donnees['commercial_id'])
            : $utilisateur;

        $this->authorize('voirCommercial', [TableauDeBord::class, $sujet]);

        if ($sujet === null) {
            // INATTEIGNABLE A L'EXECUTION : meme garde que commercial()
            // ci-dessus, narrowing pour Larastan uniquement — l'autorisation
            // reste PORTEE PAR LA POLICY, pas par ce garde.
            throw new AuthorizationException;
        }

        $resultat = $this->service->frequenceActivites($sujet, $donnees['periode']);

        return (new FrequenceActivitesCommercialResource($resultat))->response();
    }

    /**
     * ADDENDUM (mission BI commercial, 14/10/2026, decision utilisateur
     * explicite — capture d'ecran precise a reproduire, PAS une maquette
     * generique) — API-L7 operationId=ficheCommercialeSuivi, GET /suivi/
     * tableaux-de-bord/commercial/fiche. MEME GROUPE DE ROUTES, MEME
     * RESOLUTION DE SUJET ET MEME POLICY QUE commercial()/
     * frequenceActivites() CI-DESSUS (ARB-L7-09, TableauDeBordPolicy::
     * voirCommercial(), REUTILISEE SANS SECONDE DEFINITION) : ?commercial_id
     * est un SUJET, pas un filtre. ABSENT : l'appelant lui-meme. PRESENT :
     * resolu SANS findOrFail (un compte inexistant et un compte hors
     * perimetre d'encadrement rendent le MEME 403, indiscernables a
     * dessein).
     *
     * CONTRAIREMENT A frequenceActivites() ET COMME commercial() : UNE
     * Filiale DE CONTEXTE EST RESOLUE ET PASSEE AU SERVICE (le service
     * compose plusieurs sources — core_activite, core_piste, core_devis,
     * suivi_affectation_compte, suivi_action_suivi, suivi_spectre_piste —
     * dont certaines (ChargePortefeuille, IndicateursCommerciaux) exigent un
     * perimetre de filiales explicite, pas seulement le Global Scope de
     * l'appelant).
     */
    public function fiche(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $donnees = $request->validate([
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            // D1 (audit du 2026-12-06) — MEME REGLE DE VALIDATION QUE
            // equipe()/classementCommerciaux() : fenetre EXPLICITE et
            // OPTIONNELLE, defaut NULL -> ficheCommerciale() retombe alors
            // sur sa fenetre de 30 jours glissants historique (AUCUNE
            // rupture de compatibilite pour les appelants existants).
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
        ]);

        $sujet = isset($donnees['commercial_id'])
            ? Utilisateur::query()->find($donnees['commercial_id'])
            : $utilisateur;

        $this->authorize('voirCommercial', [TableauDeBord::class, $sujet]);

        if ($sujet === null) {
            // INATTEIGNABLE A L'EXECUTION : meme garde que commercial()/
            // frequenceActivites() ci-dessus, narrowing pour Larastan
            // uniquement — l'autorisation reste PORTEE PAR LA POLICY.
            throw new AuthorizationException;
        }

        $filiale = Filiale::query()->findOrFail($this->filialeDuContexte($request, $utilisateur));

        $resultat = $this->service->ficheCommerciale($sujet, $filiale, [
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
        ]);

        return (new FicheCommercialeSuiviResource($resultat))->response();
    }

    /**
     * API-L7 operationId=tableauDeBordEquipeSuivi — ?equipe_id et
     * ?commercial_id sont ici des FILTRES : intersectes avec le perimetre,
     * une valeur hors perimetre rend un ENSEMBLE VIDE, jamais un 403.
     */
    public function equipe(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('voirEquipe', TableauDeBord::class);

        $donnees = $request->validate([
            'equipe_id' => ['sometimes', 'integer', 'min:1'],
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
            'type_activite_id' => ['sometimes', 'integer', 'min:1'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $filiale = Filiale::query()->findOrFail($this->filialeDuContexte($request, $utilisateur));

        $filtres = [
            'equipe_id' => isset($donnees['equipe_id']) ? (int) $donnees['equipe_id'] : null,
            'commercial_id' => isset($donnees['commercial_id']) ? (int) $donnees['commercial_id'] : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
            'type_activite_id' => isset($donnees['type_activite_id']) ? (int) $donnees['type_activite_id'] : null,
            'categorie_solution_id' => isset($donnees['categorie_solution_id']) ? (int) $donnees['categorie_solution_id'] : null,
        ];

        $resultat = $this->service->equipe($utilisateur, $filiale, $filtres);

        return (new TableauBordEquipeSuiviResource($resultat))->response();
    }

    /**
     * API-L7 operationId=consulterIndicateursCommerciaux — ?filiale_id EST
     * REPETABLE ET INTERSECTE AVEC LE PERIMETRE COMMERCIAL DE L'APPELANT
     * (perimetreCommercial(), jamais filialesAutorisees() : admin_groupe
     * n'a AUCUN acces au contenu commercial, ADR-L1-11).
     */
    public function indicateurs(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('voirIndicateurs', TableauDeBord::class);

        $donnees = $request->validate([
            'filiale_id' => ['sometimes', 'array'],
            'filiale_id.*' => ['integer', 'min:1'],
            'equipe_id' => ['sometimes', 'integer', 'min:1'],
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
            'type_activite_id' => ['sometimes', 'integer', 'min:1'],
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $perimetre = $utilisateur->perimetreCommercial();

        // ADDENDUM (mission BI dirigeant_groupe, 15/10/2026, decision
        // utilisateur explicite, docs/decisions.md) — $filialeIdDemande EST
        // LA LISTE BRUTE DE ?filiale_id[] TELLE QUE RECUE DANS LA REQUETE
        // HTTP (null si le parametre etait absent), RESOLUE ICI AVANT
        // INTERSECTION et transmise TELLE QUELLE au service.
        //
        // CORRECTIF (BUG-L7-03, retour utilisateur, 15/10/2026, voir
        // docs/decisions.md) — un simple booleen « ?filiale_id etait
        // present » (version precedente de cet addendum) NE SUFFISAIT PAS :
        // QUAND X-Filiale-Id EST FOURNI (Modules\Core\Http\Middleware\
        // ContexteFiliale, regle 5, ADR-L1-03), ce MEME en-tete a DEJA
        // RETRECI $perimetre A UNE SEULE FILIALE AVANT d'arriver ici — ce
        // qui reste possible meme depuis BUG-L7-04 (22/10/2026) : l'en-tete
        // n'est plus OBLIGATOIRE pour un dirigeant_groupe pur (voir
        // Modules\Core\Http\Middleware\ModuleActifAvecRepliSurPerimetre,
        // routes/api.php), mais reste ACCEPTE et produit le MEME
        // retrecissement quand il est fourni. Un appelant demandant
        // EXPLICITEMENT DEUX filiales
        // (?filiale_id[]=A&filiale_id[]=B) tout en portant
        // X-Filiale-Id=A voyait $perimetreEffectif retombre a UNE SEULE
        // valeur par la seule vertu du narrowing deja applique, et
        // 'par_commercial' apparaissait A TORT. Transmettre la LISTE BRUTE
        // (et non plus un booleen) permet au service de comparer LE NOMBRE
        // DE VALEURS REELLEMENT DEMANDEES, jamais seulement le resultat
        // (deja retreci) de l'intersection — voir le docblock de
        // Modules\Suivi\Services\TableauDeBord::resoudreCibleParCommercial().
        $filialeIdDemande = isset($donnees['filiale_id'])
            ? array_values(array_map('intval', $donnees['filiale_id']))
            : null;

        $perimetreEffectif = $filialeIdDemande !== null
            ? array_values(array_intersect($perimetre, $filialeIdDemande))
            : $perimetre;

        $filtres = [
            'equipe_id' => isset($donnees['equipe_id']) ? (int) $donnees['equipe_id'] : null,
            'commercial_id' => isset($donnees['commercial_id']) ? (int) $donnees['commercial_id'] : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
        ];

        $resultat = $this->service->indicateurs($utilisateur, $perimetreEffectif, $filtres, $filialeIdDemande);

        return (new IndicateursCommerciauxResource($resultat))->response();
    }

    /**
     * API-L7 operationId=consulterEvolutionMensuelleIndicateurs (EF-12.4
     * ADDENDUM, Ecart 1 « Devis emis et acceptes par mois », mission
     * BACKEND-suivi du 12/10/2026). MEME POLICY (voirIndicateurs), MEME
     * PERIMETRE ET MEMES FILTRES SCALAIRES (filiale_id, equipe_id,
     * commercial_id, du, au) que GET /suivi/indicateurs — ?du EST ACCEPTE
     * MAIS SANS EFFET (Modules\Core\Services\IndicateursCommerciaux::
     * evolutionMensuelle() ignore $filtres['du'], la fenetre est
     * ENTIEREMENT determinee par l'ancrage et le nombre de mois fixe),
     * ECRIT ICI PLUTOT QUE DECOUVERT — meme doctrine que ?type_activite_id/
     * ?categorie_solution_id sur GET /suivi/indicateurs.
     */
    public function evolutionMensuelle(Request $request): JsonResponse
    {
        $utilisateur = $this->utilisateurCourant($request);

        $this->authorize('voirIndicateurs', TableauDeBord::class);

        $donnees = $request->validate([
            'filiale_id' => ['sometimes', 'array'],
            'filiale_id.*' => ['integer', 'min:1'],
            'equipe_id' => ['sometimes', 'integer', 'min:1'],
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
        ]);

        $perimetre = $utilisateur->perimetreCommercial();

        $perimetreEffectif = isset($donnees['filiale_id'])
            ? array_values(array_intersect($perimetre, array_map('intval', $donnees['filiale_id'])))
            : $perimetre;

        $filtres = [
            'equipe_id' => isset($donnees['equipe_id']) ? (int) $donnees['equipe_id'] : null,
            'commercial_id' => isset($donnees['commercial_id']) ? (int) $donnees['commercial_id'] : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
        ];

        $resultat = $this->service->evolutionMensuelleIndicateurs($perimetreEffectif, $filtres);

        return (new EvolutionMensuelleIndicateursResource($resultat))->response();
    }

    /**
     * @return array{filiale_id: list<int>|null, du: string|null, au: string|null, type_activite_id: int|null}
     */
    private function validerFiltresGroupe(Request $request): array
    {
        $donnees = $request->validate([
            'filiale_id' => ['sometimes', 'array'],
            'filiale_id.*' => ['integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
            'type_activite_id' => ['sometimes', 'integer', 'min:1'],
            // categorie_solution_id EST ACCEPTE PAR LE CONTRAT (EF-12.6) MAIS
            // N'EST PAS ENCORE APPLIQUE PAR CETTE MISSION : voir le rapport
            // de livraison, limitation documentee plutot que silencieuse.
            'categorie_solution_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        return [
            'filiale_id' => isset($donnees['filiale_id']) ? array_values(array_map('intval', $donnees['filiale_id'])) : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
            'type_activite_id' => isset($donnees['type_activite_id']) ? (int) $donnees['type_activite_id'] : null,
        ];
    }

    /**
     * ADDENDUM (14/10/2026) — 'filiale_id' AJOUTE, MEME VALIDATION ET MEME
     * DOCTRINE D'INTERSECTION QUE validerFiltresGroupe() CI-DESSUS
     * (FilialeIdFiltre : repetable, intersecte avec le perimetre de
     * supervision dans Modules\Suivi\Services\TableauDeBord::
     * classementCommerciaux(), jamais ajoute — un filtre hors perimetre
     * rend un ensemble vide, jamais 403).
     *
     * @return array{filiale_id: list<int>|null, du: string|null, au: string|null}
     */
    private function validerFiltresClassementCommerciaux(Request $request): array
    {
        $donnees = $request->validate([
            'filiale_id' => ['sometimes', 'array'],
            'filiale_id.*' => ['integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
        ]);

        return [
            'filiale_id' => isset($donnees['filiale_id']) ? array_values(array_map('intval', $donnees['filiale_id'])) : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
        ];
    }
}
