<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\CommentaireSupervision;
use Tests\Support\CreeLesRoles;
use Tests\Support\EmetteurNotificationEnregistreur;
use Tests\TestCase;

/**
 * Mission BACKEND-suivi (13/10/2026), Partie 2 — GET/POST /suivi/pistes/{id}/
 * commentaires-supervision (API-L3 1.6.0, tag Supervision). Verification
 * attendue par le brief : succes en perimetre + notification vers le
 * porteur ; refus hors perimetre ; refus d'un role autre que
 * dirigeant_groupe ; lecture reussie par le porteur ; lecture refusee a un
 * tiers sans lien avec la piste.
 */
class CommentaireSupervisionHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $porteur;

    private Piste $piste;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $this->porteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->porteur->assignRole('commercial');

        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $this->porteur->getKey(),
        ]);
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    private function dirigeantSupervisant(Filiale $filiale): Utilisateur
    {
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        return $dirigeant;
    }

    public function test_dirigeant_groupe_en_perimetre_publie_un_commentaire_et_notifie_le_porteur(): void
    {
        $dirigeant = $this->dirigeantSupervisant($this->filiale);

        $enregistreur = new EmetteurNotificationEnregistreur;
        $this->app->instance(EmetteurNotification::class, $enregistreur);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($dirigeant))
            ->withHeader('X-Filiale-Id', (string) $this->filiale->getKey())
            ->postJson('/api/v1/suivi/pistes/'.$this->piste->getKey().'/commentaires-supervision', [
                'texte' => 'Belle progression sur ce compte.',
            ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('piste_id', $this->piste->getKey());
        $reponse->assertJsonPath('texte', 'Belle progression sur ce compte.');
        $reponse->assertJsonPath('auteur.id', $dirigeant->getKey());

        $this->assertDatabaseHas('suivi_commentaire_supervision', [
            'piste_id' => $this->piste->getKey(),
            'auteur_id' => $dirigeant->getKey(),
            'filiale_id' => $this->filiale->getKey(),
        ]);

        $emises = $enregistreur->recuesDeType('commentaire_supervision');
        $this->assertCount(1, $emises);
        $this->assertSame([$this->porteur->getKey()], $emises[0]->destinataires);
        $this->assertSame('piste', $emises[0]->objetType);
        $this->assertSame($this->piste->getKey(), $emises[0]->objetId);
    }

    // Correctif audit-UX F-12 — repro EXACT du constat : un dirigeant_groupe
    // en perimetre, SANS X-Filiale-Id (jamais envoye par le frontend
    // aujourd'hui, aucun ecran ne lui permet de le faire), etait rejete en
    // 404 par Modules\Core\Http\Middleware\ModuleActif AVANT MEME
    // d'atteindre CommentaireSupervisionPolicy — bien qu'il supervise la
    // filiale de cette piste et que son role soit habilite par la Policy.
    public function test_dirigeant_groupe_en_perimetre_sans_en_tete_x_filiale_id_publie_un_commentaire(): void
    {
        $dirigeant = $this->dirigeantSupervisant($this->filiale);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($dirigeant))
            ->postJson('/api/v1/suivi/pistes/'.$this->piste->getKey().'/commentaires-supervision', [
                'texte' => 'Commentaire sans X-Filiale-Id, comme le fait reellement le frontend.',
            ]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('piste_id', $this->piste->getKey());
    }

    public function test_dirigeant_groupe_hors_perimetre_est_refuse(): void
    {
        $autreGroupe = Groupe::factory()->create();
        $filialeHorsPerimetre = Filiale::factory()->for($autreGroupe)->create();
        $dirigeant = $this->dirigeantSupervisant($filialeHorsPerimetre);

        // X-Filiale-Id EXPLICITE sur la filiale DE LA PISTE (celle que ce
        // dirigeant ne supervise PAS) : SANS cet en-tete, un compte groupe
        // (filiale_id NULL) recevrait 404 du middleware de module AVANT
        // meme d'atteindre la Policy (ModuleActif::resoudreFilialeDuContexte)
        // — ce test verifie le REFUS DE PERIMETRE, pas une absence d'en-tete.
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($dirigeant))
            ->withHeader('X-Filiale-Id', (string) $this->filiale->getKey())
            ->postJson('/api/v1/suivi/pistes/'.$this->piste->getKey().'/commentaires-supervision', [
                'texte' => 'Je ne devrais pas pouvoir publier ici.',
            ]);

        $reponse->assertStatus(403);
        $this->assertSame(0, CommentaireSupervision::query()->count());
    }

    public function test_un_commercial_ne_peut_pas_publier_meme_porteur_de_la_piste(): void
    {
        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->porteur))
            ->postJson('/api/v1/suivi/pistes/'.$this->piste->getKey().'/commentaires-supervision', [
                'texte' => 'Un commercial ne publie pas de commentaire de supervision.',
            ]);

        $reponse->assertStatus(403);
        $this->assertSame(0, CommentaireSupervision::query()->count());
    }

    public function test_le_porteur_de_la_piste_lit_les_commentaires(): void
    {
        $dirigeant = $this->dirigeantSupervisant($this->filiale);
        CommentaireSupervision::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'auteur_id' => $dirigeant->getKey(),
            'texte' => 'Commentaire existant.',
        ]);

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($this->porteur))
            ->getJson('/api/v1/suivi/pistes/'.$this->piste->getKey().'/commentaires-supervision');

        $reponse->assertOk();
        $reponse->assertJsonCount(1, 'data');
        $reponse->assertJsonPath('data.0.texte', 'Commentaire existant.');
    }

    public function test_un_tiers_sans_lien_avec_la_piste_ne_peut_pas_lire_les_commentaires(): void
    {
        $etranger = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $etranger->assignRole('commercial');

        $reponse = $this->withHeader('Authorization', 'Bearer '.$this->jeton($etranger))
            ->getJson('/api/v1/suivi/pistes/'.$this->piste->getKey().'/commentaires-supervision');

        $reponse->assertStatus(403);
    }
}
