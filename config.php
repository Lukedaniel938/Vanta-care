<?php
/* =========================================================
   Schulportal – Einstellungen
   ========================================================= */

/* Ordner für Datenbank und hochgeladene Dateien.
   Am sichersten AUSSERHALB des öffentlichen Web-Ordners, z. B.:
   define('DATA_DIR', '/home/benutzer/schulportal-daten');
   Standard: Unterordner "data" (wird per .htaccess gesperrt – nur Apache!). */
define('DATA_DIR', __DIR__ . '/data');

/* Maximale Größe pro hochgeladener Datei in MB
   (zusätzlich gelten upload_max_filesize / post_max_size des Servers). */
define('MAX_UPLOAD_MB', 250);

/* Wie lange eine Anmeldung ohne Aktivität gültig bleibt (Stunden). */
define('SESSION_HOURS', 12);

/* Wie lange "Angemeldet bleiben" gilt (Tage). */
define('REMEMBER_DAYS', 30);

/* Name des Anmelde-Cookies. */
define('COOKIE_NAME', 'schulportal_sess');

/* Absenderadresse für Serien-E-Mails (z. B. 'schulportal@deine-domain.de').
   Leer lassen = E-Mail-Versand aus; Portal-Nachrichten und Briefe funktionieren trotzdem.
   Voraussetzung: Der Server kann mit PHP mail() versenden (bei den meisten Hostern der Fall). */
if (!defined('MAIL_FROM')) define('MAIL_FROM', '');
