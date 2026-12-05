<?php
// Demo config for trying commandkit-api.php locally: a SQLite file instead of your MySQL.
// On your website, require your own config instead (it just needs to give $pdo).
date_default_timezone_set('Africa/Lagos');
$pdo = new PDO('sqlite:' . __DIR__ . '/demo.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
