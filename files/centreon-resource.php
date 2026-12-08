<?php
// Install alongside NagVis server/core/ajax_handler.php.
header('Cache-Control: no-store');
header('Content-Type: text/plain; charset=UTF-8');
try {
    chdir(__DIR__);
    require 'defines/global.php';
    require 'defines/matches.php';
    require 'classes/CoreExceptions.php';
    require 'functions/oldPhpVersionFixes.php';
    require 'functions/autoload.php';
    require 'functions/core.php';
    $SHANDLER = new CoreSessionHandler();
    $AUTH = new CoreAuthHandler();
    if (!$AUTH->sessionAuthPresent() || !$AUTH->isAuthenticatedSession()) {
        http_response_code(403);
        exit('Ouvrez une session NagVis.');
    }

    $type = $_GET['type'] ?? null;
    $name = $_GET['name'] ?? null;
    $backend = $_GET['backend'] ?? null;
    $service = $_GET['service'] ?? null;
    if (isset($_GET['map'], $_GET['object'])) {
        $map = $_GET['map'];
        $id = $_GET['object'];
        if (!is_string($map) || !preg_match(MATCH_MAP_NAME, $map)
            || !is_string($id) || !preg_match(MATCH_OBJECTID, $id)) {
            http_response_code(400);
            exit('Référence de carte invalide.');
        }
        $AUTHORISATION = new CoreAuthorisationHandler();
        $AUTHORISATION->parsePermissions();
        $CORE->setAA($AUTH, $AUTHORISATION);
        if (!$AUTHORISATION->isPermitted('Map', 'view', $map)) {
            http_response_code(403);
            exit('Accès à la carte refusé.');
        }
        $mapConfig = new GlobalMapCfg($map);
        $mapConfig->readMapConfig();
        if (!$mapConfig->objExists($id)) {
            http_response_code(404);
            exit('Objet absent de la carte.');
        }
        $type = $mapConfig->getValue($id, 'type');
        $name = $mapConfig->getValue($id, 'host_name');
        $service = $mapConfig->getValue($id, 'service_description');
    }
    if (!is_string($backend) || !is_string($name) || $name === ''
        || !in_array($type, ['host', 'service', 'hostgroup', 'servicegroup', 'dyngroup', 'aggr'], true)
        || ($type === 'service' && (!is_string($service) || $service === ''))) {
        http_response_code(400);
        exit('Lien NagVis incomplet.');
    }
    if (!isset($CORE->getDefinedBackends()[$backend]) || cfg('backend_' . $backend, 'backendtype') !== 'centreonbroker') {
        http_response_code(404);
        exit('Backend Centreon introuvable.');
    }
    $url = $_BACKEND->getBackend($backend)->resourcesUrl($type, $name, $service);
    if ($url === null) {
        http_response_code(404);
        exit('Ressource absente ou ambiguë dans le périmètre du backend.');
    }
    header('Location: ' . $url, true, 302);
} catch (Throwable $e) {
    http_response_code(503);
    echo 'Connexion à NagVis ou à Centreon indisponible.';
}
