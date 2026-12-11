<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;

/**
 * US-14, RGL1-02, CA-18, ET-P06 — activation/desactivation d'un module par
 * filiale. Lu par Modules\Core\Http\Middleware\ModuleActif.
 *
 * ARCHI-L1 § filtres_cumules.filtre_1_module_actif.cache : cache 5 minutes
 * sur l'ACTIVATION D'UN MODULE (jamais sur le perimetre, interdit par
 * CA-15). Toute ecriture invalide explicitement la cle dans la meme
 * transaction, l'effet est donc immediat ; les 5 minutes ne sont qu'un
 * filet en cas de modification hors application.
 */
class ActivationModule
{
    private const DUREE_CACHE_MINUTES = 5;

    /** @var list<string> */
    private const MODULES = ['suivi', 'pilotage'];

    public function __construct(private readonly JournalAudit $journal) {}

    public function estActif(int $filialeId, string $module): bool
    {
        return (bool) Cache::remember(
            $this->cle($filialeId, $module),
            now()->addMinutes(self::DUREE_CACHE_MINUTES),
            fn (): bool => (bool) ModuleFiliale::query()
                ->where('filiale_id', $filialeId)
                ->where('module', $module)
                ->value('actif'),
        );
    }

    public function activer(Filiale $filiale, string $module, Utilisateur $auteur, ?string $ip = null): void
    {
        $this->definir($filiale, $module, true, $auteur, $ip);
    }

    public function desactiver(Filiale $filiale, string $module, Utilisateur $auteur, ?string $ip = null): void
    {
        $this->definir($filiale, $module, false, $auteur, $ip);
    }

    /**
     * ARCHI-L7-ADDENDUM, ADR-L7-11 decision (2) — INTERSECTION de
     * $filialeIds avec les filiales ou $module est actif, en AU PLUS UNE
     * requete SQL sur core_module_filiale, quel que soit le nombre de
     * filiales (seuils_qualite.requetes_sql_d_activation_pour_N_filiales = 1,
     * ET-P03 plafonne a 10). JAMAIS une boucle sur estActif() : dix
     * filiales en cache froid couteraient dix requetes, la moitie du budget
     * de 20 pour un simple controle de licence.
     *
     * MEMES CLES DE CACHE QUE estActif() (« module:{filialeId}:{module} »)
     * ET MEME VOIE D'INVALIDATION (definir()) : aucune cle nouvelle n'est
     * introduite, une desactivation reste donc immediate (CA-18, ET-P06)
     * sur ce chemin comme sur l'autre.
     *
     * @param  list<int>  $filialeIds
     * @return list<int>
     */
    public function filialesActives(array $filialeIds, string $module): array
    {
        if ($filialeIds === []) {
            return [];
        }

        $cles = [];

        foreach ($filialeIds as $filialeId) {
            $cles[$filialeId] = $this->cle($filialeId, $module);
        }

        $enCache = Cache::many(array_values($cles));

        $manquantes = [];

        foreach ($cles as $filialeId => $cle) {
            if (! array_key_exists($cle, $enCache) || $enCache[$cle] === null) {
                $manquantes[] = $filialeId;
            }
        }

        if ($manquantes !== []) {
            // UNE SEULE requete SQL pour TOUTES les filiales manquantes du
            // cache : whereIn, jamais un value() par filiale.
            $actives = ModuleFiliale::query()
                ->whereIn('filiale_id', $manquantes)
                ->where('module', $module)
                ->where('actif', true)
                ->pluck('filiale_id')
                ->all();

            $activesIndex = array_flip($actives);

            foreach ($manquantes as $filialeId) {
                $valeur = array_key_exists($filialeId, $activesIndex);
                Cache::put($cles[$filialeId], $valeur, now()->addMinutes(self::DUREE_CACHE_MINUTES));
                $enCache[$cles[$filialeId]] = $valeur;
            }
        }

        return array_values(array_filter(
            $filialeIds,
            fn (int $filialeId): bool => (bool) ($enCache[$cles[$filialeId]] ?? false),
        ));
    }

    /**
     * US-15, CA-13 — modules actifs a exposer sur GET /moi. Un compte
     * groupe (filiale_id null) n'a pas de filiale a interroger.
     *
     * @return list<string>
     */
    public function modulesActifsPour(Utilisateur $utilisateur): array
    {
        if ($utilisateur->filiale_id === null) {
            return [];
        }

        $filialeId = $utilisateur->filiale_id;

        return array_values(array_filter(
            self::MODULES,
            fn (string $module): bool => $this->estActif($filialeId, $module),
        ));
    }

    private function definir(Filiale $filiale, string $module, bool $actif, Utilisateur $auteur, ?string $ip): void
    {
        DB::transaction(function () use ($filiale, $module, $actif, $auteur, $ip): void {
            $ligne = ModuleFiliale::query()->firstOrNew([
                'filiale_id' => $filiale->getKey(),
                'module' => $module,
            ]);

            $avant = ['actif' => $ligne->exists ? $ligne->actif : false];

            $ligne->actif = $actif;
            $ligne->created_by ??= $auteur->getKey();
            $ligne->updated_by = $auteur->getKey();
            $ligne->save();

            Cache::forget($this->cle($filiale->getKey(), $module));

            $this->journal->enregistrer(
                utilisateurId: $auteur->getKey(),
                action: 'activation_module',
                objetType: ModuleFiliale::class,
                objetId: $ligne->getKey(),
                avant: $avant,
                apres: ['actif' => $actif],
                ip: $ip,
            );
        });
    }

    private function cle(int $filialeId, string $module): string
    {
        return "module:{$filialeId}:{$module}";
    }
}
