<?php
/*
 * Endpoint for the Settings -> iDRAC Fan Curves page and the Dashboard tile.
 * Runs inside Unraid's web GUI, so it is behind the Unraid login; POSTs carry Unraid's csrf_token
 * (checked by the web GUI before this file runs).
 */
require_once __DIR__ . '/actions.php';
header('Content-Type: application/json');

function reply($data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

$action = $_REQUEST['action'] ?? '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        switch ($action) {
            case 'status': reply(ifc_action_status());
            case 'history': reply(ifc_action_history($_GET['range'] ?? '6h'));
            case 'config': reply(ifc_public(ifc_settings()));
            case 'calibration': reply(ifc_action_calibration());
            case 'checks': reply(ifc_checks());
            case 'log':
                $log = @file_get_contents(IFC_LOG, false, null, max(0, (int)@filesize(IFC_LOG) - 20000));
                reply(['log' => (string)$log]);
        }
    } else {
        switch ($action) {
            case 'save':
                $data = json_decode($_POST['data'] ?? '', true);
                if (!is_array($data)) throw new IfcActionError('No settings sent');
                reply(ifc_action_save($data));
            case 'calibrate': reply(ifc_action_calibrate());
            case 'service':
                $cmd = $_POST['cmd'] ?? '';
                if (!in_array($cmd, ['start', 'stop', 'restart'], true)) throw new IfcActionError('Unknown command');
                if ($cmd !== 'stop') ifc_update(['enabled' => true]);
                else ifc_update(['enabled' => false]);
                ifc_rc($cmd);
                reply(['ok' => true]);
            case 'retire':
                reply(['msg' => ifc_retire_container((string)($_POST['name'] ?? ''))]);
        }
    }
    throw new IfcActionError('Unknown action', 404);
} catch (IfcActionError $e) {
    reply(['detail' => $e->detail], $e->code);
}
