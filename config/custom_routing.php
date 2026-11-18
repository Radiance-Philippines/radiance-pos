<?php
// Custom routes, first match wins (Trongate: (:num), (:any), (:all)). Older addresses are mapped here when one
// changes, so a shop's bookmarks keep working.
// Incoming webhooks (#382): the address a provider is given, <shop>/hooks/<hook id>, is modules/hooks' receive
$routes = ['hooks/(:any)' => 'hooks/receive/$1'];
define('CUSTOM_ROUTES', $routes);
