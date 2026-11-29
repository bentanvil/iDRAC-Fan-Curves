<?php
/* Actions behind the Unraid page and Dashboard tile (api.php). */
require_once __DIR__ . '/lib.php';

class IfcActionError extends RuntimeException
{
    public function __construct(public $detail, public $code = 400) { parent::__construct(is_string($detail) ? $detail : 'error'); }
}

function ifc_rc(string $cmd): void
{
    $rc = getenv('IFC_RC') ?: '/etc/rc.d/rc.idrac-fan-curves';
    exec('bash ' . escapeshellarg($rc) . ' ' . escapeshellarg($cmd) . ' >/dev/null 2>&1 &');
}

function ifc_action_status(): array
{
    $pid = ifc_daemon_pid();
    $st = $pid ? ifc_state() : [];
    $s = ifc_settings();
    $fresh = isset($st['ts']) && microtime(true) - $st['ts'] < max(60, 4 * $s['interval_s']);
    return array_merge(['mode' => $s['mode'], 'applied_pct' => null, 'dell_auto' => true, 'failsafe' => false, 'error' => null,
        'driver' => null, 'readings' => null, 'ts' => null, 'est_pct' => null, 'est_learned' => false, 'calibrating' => null],
        $st, [
            'running' => (bool)$pid, 'enabled' => $s['enabled'], 'stale' => $pid && !$fresh, 'hardware' => ifc_hardware(),
            'version' => IFC_VERSION, 'target' => $st['target'] ?? (new IfcIpmi($s))->describe(),
        ]);
}

function ifc_action_history(string $range): array
{
    if (!isset(IFC_RANGES[$range])) throw new IfcActionError('range must be one of ' . implode(', ', array_keys(IFC_RANGES)));
    $s = ifc_settings();
    return (new IfcHistory(IFC_RAM, $s['history_days']))->query(IFC_RANGES[$range]);
}

function ifc_action_save(array $data): array
{
    $old = ifc_settings();
    if (($data['idrac_pass'] ?? null) === '********') unset($data['idrac_pass']);   // unchanged
    [$s, $err] = ifc_update($data);
    if ($err) throw new IfcActionError($err, 422);
    if ($s['enabled'] !== $old['enabled']) ifc_rc($s['enabled'] ? 'start' : 'stop');
    elseif ($s['enabled'] && !ifc_daemon_pid()) ifc_rc('start');
    return ifc_public($s);
}

function ifc_action_calibration(): array
{
    $s = ifc_settings();
    $dir = ifc_data_dir($s);
    return (new IfcCalibration($dir ? "$dir/calibration.json" : null))->info();
}

function ifc_action_calibrate(): array
{
    if (!ifc_daemon_pid()) throw new IfcActionError("iDRAC Fan Curves isn't running", 409);
    if (!empty(ifc_state()['calibrating']) || file_exists(IFC_CAL_REQ)) throw new IfcActionError('Calibration already running', 409);
    @touch(IFC_CAL_REQ);
    return ['started' => true];
}
