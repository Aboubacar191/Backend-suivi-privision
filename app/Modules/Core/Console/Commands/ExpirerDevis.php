<?php

namespace Modules\Core\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Modules\Core\Services\ExpirationDevis;

/**
 * RG-15, EF-11.13 — tache planifiee QUOTIDIENNE (bootstrap/app.php
 * withSchedule), meme forme que Core\Console\Commands\PurgerNotifications :
 * commande fine qui delegue entierement a Core\Services\ExpirationDevis.
 * --date permet un rejeu cible (backfill, test manuel) sans attendre le
 * lendemain.
 */
class ExpirerDevis extends Command
{
    protected $signature = 'core:expirer-devis {--date= : Date de reference (defaut : aujourd\'hui)}';

    protected $description = 'Fait passer au statut Expire les devis Emis dont la date de validite est depassee (RG-15).';

    public function __construct(private readonly ExpirationDevis $expiration)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $dateOption = $this->option('date');
        $reference = $dateOption !== null ? Carbon::parse($dateOption) : Carbon::now();

        $volume = $this->expiration->expirerTousLesEligibles($reference);

        $this->info("core:expirer-devis : {$volume} devis passe(s) au statut Expire (reference {$reference->toDateString()}).");

        return self::SUCCESS;
    }
}
