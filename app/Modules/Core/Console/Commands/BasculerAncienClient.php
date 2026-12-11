<?php

namespace Modules\Core\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Modules\Core\Services\DormanceClient;

/**
 * RG-26, EF-4.6 — tache planifiee QUOTIDIENNE (bootstrap/app.php
 * withSchedule), meme forme que Core\Console\Commands\PurgerNotifications :
 * commande fine qui delegue entierement a Core\Services\DormanceClient.
 * --date permet un rejeu cible (backfill, test manuel) sans attendre le
 * lendemain.
 */
class BasculerAncienClient extends Command
{
    protected $signature = 'core:basculer-ancien-client {--date= : Date de reference (defaut : aujourd\'hui)}';

    protected $description = 'Fait passer au statut Ancien client les clients sans piste gagnee depuis le delai parametre (RG-26).';

    public function __construct(private readonly DormanceClient $dormance)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $dateOption = $this->option('date');
        $reference = $dateOption !== null ? Carbon::parse($dateOption) : Carbon::now();

        $volume = $this->dormance->basculerTousLesEligibles($reference);

        $this->info("core:basculer-ancien-client : {$volume} client(s) passe(s) au statut Ancien client (reference {$reference->toDateString()}).");

        return self::SUCCESS;
    }
}
