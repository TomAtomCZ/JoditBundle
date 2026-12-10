<?php

/*
 * The file browser connector, import it with the prefix of the administration, e.g.:
 *
 *   # config/routes/tom_atom_jodit.yaml
 *   tom_atom_jodit:
 *       resource: '@TomAtomJoditBundle/config/routes.php'
 *       prefix: /admin
 */

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->add('tom_atom_jodit_connector', '/jodit/connector')
        ->controller('tom_atom_jodit.controller.connector')
        ->methods(['POST']);
};
