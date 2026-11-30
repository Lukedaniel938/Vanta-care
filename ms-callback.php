<?php
/* Rücksprung-Adresse für die Anmeldung mit Microsoft (in Entra ID als Umleitungs-URI eintragen). */
$_GET['action'] = 'ms_callback';
require __DIR__ . '/api.php';
