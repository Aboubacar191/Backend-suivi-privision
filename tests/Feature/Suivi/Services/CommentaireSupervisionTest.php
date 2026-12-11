<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\ResolutionDestinataires;
use Modules\Suivi\Models\CommentaireSupervision as CommentaireSupervisionModele;
use Modules\Suivi\Services\CommentaireSupervision;
use Tests\Support\CreeLesRoles;
use Tests\Support\EmetteurNotificationEnregistreur;
use Tests\TestCase;

/**
 * Mission BACKEND-suivi (13/10/2026), Partie 2 — Modules\Suivi\Services\
 * CommentaireSupervision::publier(). MEME PATRON QUE
 * tests/Feature/Suivi/Services/CircuitValidationDevisNotificationTest.php :
 * Core\Contracts\EmetteurNotification SUBSTITUE par un double qui CAPTURE la
 * DemandeNotification recue, sans rien persister — Core\Services\
 * ResolutionDestinataires, LUI, N'EST PAS substitue : les destinataires
 * resolus sont REELS (le porteur de la piste cree par la factory).
 */
class CommentaireSupervisionTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private EmetteurNotificationEnregistreur $enregistreur;

    private CommentaireSupervision $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->filiale = Filiale::factory()->for(Groupe::factory())->create();
        $this->enregistreur = new EmetteurNotificationEnregistreur;
        $this->service = new CommentaireSupervision($this->enregistreur, new ResolutionDestinataires);
    }

    public function test_publier_cree_la_ligne_et_emet_commentaire_supervision_vers_le_porteur(): void
    {
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $porteur->assignRole('commercial');

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        $commentaire = $this->service->publier($piste, $dirigeant, 'Bon suivi, continuez ainsi.');

        $this->assertInstanceOf(CommentaireSupervisionModele::class, $commentaire);
        $this->assertSame($this->filiale->getKey(), $commentaire->filiale_id, 'filiale_id DENORMALISE depuis la piste, jamais depuis l\'auteur (dirigeant_groupe, filiale_id NULL).');
        $this->assertSame($piste->getKey(), $commentaire->piste_id);
        $this->assertSame($dirigeant->getKey(), $commentaire->auteur_id);
        $this->assertSame('Bon suivi, continuez ainsi.', $commentaire->texte);

        $this->assertDatabaseHas('suivi_commentaire_supervision', [
            'id' => $commentaire->getKey(),
            'piste_id' => $piste->getKey(),
            'auteur_id' => $dirigeant->getKey(),
        ]);

        $emises = $this->enregistreur->recuesDeType('commentaire_supervision');
        $this->assertCount(1, $emises);
        $this->assertSame($this->filiale->getKey(), $emises[0]->filialeId);
        $this->assertSame([$porteur->getKey()], $emises[0]->destinataires);
        $this->assertSame('piste', $emises[0]->objetType);
        $this->assertSame($piste->getKey(), $emises[0]->objetId);
    }

    public function test_publier_nemet_rien_vers_le_dirigeant_groupe_lui_meme(): void
    {
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $porteur->assignRole('commercial');

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        $this->service->publier($piste, $dirigeant, 'Commentaire.');

        $emises = $this->enregistreur->recuesDeType('commentaire_supervision');
        $this->assertNotContains($dirigeant->getKey(), $emises[0]->destinataires, 'ResolutionDestinataires::estEligible() exclut dirigeant_groupe de tout type (ADR-L7-02) : il n\'est jamais son propre destinataire.');
    }
}
