<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Devis;
use Modules\Core\Services\ExpirationDevis;
use Tests\TestCase;

/**
 * RG-15, EF-11.13 — un devis au statut Emis dont la date de validite est
 * depassee passe automatiquement au statut Expire. PREDICAT EXACT :
 * statut = 'emis' ET date_validite < reference.
 */
class ExpirationDevisTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_devis_emis_dont_la_date_de_validite_est_depassee_expire(): void
    {
        $devis = Devis::factory()->emis()->create([
            'date_emission' => now()->subDays(10)->toDateString(),
            'date_validite' => now()->subDay()->toDateString(),
        ]);

        app(ExpirationDevis::class)->expirerTousLesEligibles(Carbon::now());

        $this->assertSame('expire', $devis->refresh()->statut);
    }

    public function test_un_devis_emis_dont_la_date_de_validite_nest_pas_depassee_reste_emis(): void
    {
        $devis = Devis::factory()->emis()->create(['date_validite' => now()->addDay()->toDateString()]);

        app(ExpirationDevis::class)->expirerTousLesEligibles(Carbon::now());

        $this->assertSame('emis', $devis->refresh()->statut);
    }

    public function test_un_devis_sans_date_de_validite_nest_jamais_expire(): void
    {
        $devis = Devis::factory()->emis()->create(['date_validite' => null]);

        app(ExpirationDevis::class)->expirerTousLesEligibles(Carbon::now());

        $this->assertSame('emis', $devis->refresh()->statut);
    }

    public function test_un_devis_dans_un_autre_statut_nest_jamais_expire(): void
    {
        $devis = Devis::factory()->create([
            'statut' => 'brouillon',
            'date_validite' => now()->subYear()->toDateString(),
        ]);

        app(ExpirationDevis::class)->expirerTousLesEligibles(Carbon::now());

        $this->assertSame('brouillon', $devis->refresh()->statut);
    }

    public function test_le_volume_expire_est_retourne(): void
    {
        Devis::factory()->emis()->count(2)->create([
            'date_emission' => now()->subDays(10)->toDateString(),
            'date_validite' => now()->subDay()->toDateString(),
        ]);
        Devis::factory()->emis()->create(['date_validite' => now()->addDay()->toDateString()]);

        $volume = app(ExpirationDevis::class)->expirerTousLesEligibles(Carbon::now());

        $this->assertSame(2, $volume);
    }
}
