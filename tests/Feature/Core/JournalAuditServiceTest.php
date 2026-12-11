<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Core\Services\JournalAudit;
use Tests\TestCase;

/**
 * BUG-L1-01 (QA-L1, iteration 1) — decision sur le catch de
 * Modules\Core\Services\JournalAudit::enregistrer() : restreint a
 * Illuminate\Database\QueryException (panne SGBD), plus a Throwable nu, pour
 * ne plus jamais masquer une erreur de programmation. Verifie ICI le
 * comportement du service EN ISOLATION (avant meme les deux points d'appel
 * corriges) : une violation de contrainte reste non bloquante (ARCHI-L1) et
 * remonte au niveau `critical`.
 */
class JournalAuditServiceTest extends TestCase
{
    use RefreshDatabase;

    // core_journal_audit.chk_journal_audit_objet CHECK ((objet_type IS
    // NULL) = (objet_id IS NULL)) : objet_type non nul + objet_id nul viole
    // la contrainte -> QueryException attrapee, AUCUNE exception ne remonte
    // au chemin HTTP (ARCHI-L1 : non bloquant), et l'echec est journalise en
    // `critical` plutot qu'avale silencieusement.
    public function test_violation_de_contrainte_est_absorbee_et_journalisee_en_critique(): void
    {
        Log::shouldReceive('critical')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'journal_audit'));

        app(JournalAudit::class)->enregistrer(
            utilisateurId: null,
            action: 'test_incoherence_objet',
            objetType: 'objet_temoin',
            objetId: null,
            avant: null,
            apres: null,
            ip: null,
        );

        $this->assertSame(
            0,
            $this->compterLignesApresEchecPotentiel('test_incoherence_objet'),
            'Aucune ligne ne doit avoir ete inseree : l\'INSERT a echoue cote SGBD.'
        );
    }

    // Contre-epreuve : un appel COHERENT (objet_type et objet_id tous deux
    // nuls, ou tous deux renseignes) ecrit normalement sa ligne.
    public function test_appel_coherent_ecrit_bien_sa_ligne(): void
    {
        app(JournalAudit::class)->enregistrer(
            utilisateurId: null,
            action: 'test_coherent',
            objetType: null,
            objetId: null,
            avant: null,
            apres: null,
            ip: '203.0.113.5',
        );

        $this->assertDatabaseHas('core_journal_audit', [
            'action' => 'test_coherent',
            'ip' => '203.0.113.5',
        ]);
    }

    /**
     * Sur PostgreSQL, un INSERT en erreur avorte la transaction ouverte par
     * RefreshDatabase : toute lecture ulterieure sur la MEME connexion leve
     * 25P02 tant que la transaction n'est pas terminee. On l'interprete
     * comme « 0 ligne ecrite », ce qui est la realite (meme precaution que
     * l'instrumentation QA d'origine, QA-L1).
     */
    private function compterLignesApresEchecPotentiel(string $action): int
    {
        try {
            return DB::table('core_journal_audit')->where('action', $action)->count();
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), '25P02')) {
                return 0;
            }

            throw $e;
        }
    }
}
