<?php
/* Unit tests run without a shop: core/ only, plus modules/db for its SQL helpers (no connection is opened). */
define('DB_PREFIX', 'ospos_');
require __DIR__ . '/../core/autoload.php';
require __DIR__ . '/../modules/db/Db.php';
