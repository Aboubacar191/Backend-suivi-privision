<!-- ARCHI-L7 § notifications.envoi_email -- gabarit TEXTE/HTML simple du
     canal 'email', rendu par Modules\Core\Mail\NotificationMail. Aucune
     donnee au-dela de titre/message : objet_type et objet_id restent
     OPAQUES (ADR-L7-01), ce gabarit ne tente donc AUCUNE reconstruction de
     lien vers l'objet declencheur. -->
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $notification->titre }}</title>
</head>
<body>
    <h1>{{ $notification->titre }}</h1>
    <p>{{ $notification->message }}</p>
</body>
</html>
