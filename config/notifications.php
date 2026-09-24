<?php

// ARCHI-L7 § ADR-L7-06, decision point (1) -- « RETENTION DE 180 JOURS, en
// configuration serveur (config/notifications.php, cle retention_jours),
// pas en base et pas par filiale ». La duree n'est pas mesuree : c'est une
// decision de conformite (ET-08, loi ivoirienne n 2013-450) portee a la
// MOA (AMB-L7-03), pas un arbitrage technique -- voir la justification
// complete dans ADR-L7-06.

return [
    /*
     * Nombre de jours au-dela desquels une notification devient
     * eligible a la purge (Modules\Core\Services\PurgeNotifications),
     * SAUF si son statut_envoi vaut 'en_attente' -- une notification pas
     * encore partie n'est JAMAIS purgee, quel que soit son age.
     */
    'retention_jours' => (int) env('NOTIFICATIONS_RETENTION_JOURS', 180),
];
