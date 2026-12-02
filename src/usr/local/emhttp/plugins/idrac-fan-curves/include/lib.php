<?php
/*
 * iDRAC Fan Curves for Unraid - shared code for the daemon, the web page and the API.
 *
 * Fan curves and fixed speeds for Dell PowerEdge 13th-gen servers (R730XD, iDRAC 8).
 * Talks to the iDRAC locally through the IPMI plugin's freeipmi tools (or ipmitool),
 * or over the network if an iDRAC address is set.
 *
 * Paths can be moved with environment variables so the whole thing can be tested off-Unraid.
 */

define('IFC_VERSION', '@VERSION@');
define('IFC_BOOT', getenv('IFC_BOOT') ?: '/boot/config/plugins/idrac-fan-curves');      // settings (flash)
define('IFC_RAM', getenv('IFC_RAM') ?: '/var/local/idrac-fan-curves');                   // state, live history (RAM)
define('IFC_LOG', getenv('IFC_LOGFILE') ?: '/var/log/idrac-fan-curves.log');
define('IFC_PLUGIN', dirname(__DIR__));
define('IFC_SETTINGS', IFC_BOOT . '/settings.json');
define('IFC_STATE', IFC_RAM . '/state.json');
define('IFC_POKE', IFC_RAM . '/poke');
define('IFC_CAL_REQ', IFC_RAM . '/calibrate');
define('IFC_STOP', IFC_RAM . '/stop');
define('IFC_PID', getenv('IFC_PIDFILE') ?: '/var/run/idracfand.pid');
define('IFC_LOCK', IFC_RAM . '/daemon.lock');          // held by the running daemon - only one can ever hold it
define('IFC_DAEMON', IFC_PLUGIN . '/scripts/idracfand');

const IFC_SENSORS = ['cpu', 'inlet', 'exhaust', 'gpu'];
const IFC_RANGES = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];
const IFC_REASSERT_S = 120;      // re-send manual mode + speed in case the iDRAC was reset
const IFC_MAX_READ_FAILURES = 3; // consecutive sensor failures before handing back to Dell

/* ------------------------------------------------------------------ logging */

function ifc_log(string $msg, bool $syslog = false): void
{
    $line = date('Y-m-d H:i:s') . " $msg\n";
    if (@filesize(IFC_LOG) > 512 * 1024) {           // keep the log small - it lives in RAM
        $keep = @file_get_contents(IFC_LOG, false, null, -256 * 1024);
        @file_put_contents(IFC_LOG, substr($keep, strpos($keep, "\n") + 1));
    }
    @file_put_contents(IFC_LOG, $line, FILE_APPEND);
    if ($syslog) syslog(LOG_INFO, "idrac-fan-curves: $msg");
}

function ifc_write_atomic(string $path, string $data): bool
{
    if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0755, true)) return false;
    $tmp = $path . '.tmp' . getmypid();
    if (@file_put_contents($tmp, $data) === false) return false;
    return @rename($tmp, $path);
}

/* ------------------------------------------------------------------ settings */

function ifc_defaults(): array
{
    return [
        'enabled' => true,
        'mode' => 'curve',
        'fixed_pct' => 20,
        'curves' => [
            ['sensor' => 'cpu', 'enabled' => true, 'points' => [[35, 10], [45, 13], [55, 20], [62, 30], [68, 45], [74, 70], [78, 100]]],
            ['sensor' => 'inlet', 'enabled' => false, 'points' => [[20, 10], [26, 15], [30, 25], [35, 50]]],
            ['sensor' => 'exhaust', 'enabled' => false, 'points' => [[30, 10], [40, 20], [50, 45], [55, 80]]],
            ['sensor' => 'gpu', 'enabled' => false, 'points' => [[40, 10], [55, 20], [70, 45], [80, 80]]],
        ],
        'custom_curves' => [null, null],
        'min_pct' => 10,
        'max_pct' => 100,
        'interval_s' => 10,
        'smoothing_s' => 120,
        'deadband_pct' => 3,
        'ramp_up_pct' => 8,
        'ramp_down_pct' => 2,
        'hold_down_s' => 600,
        'failsafe_c' => 82.0,
        'failsafe_release_c' => 72.0,
        'disable_pcie_cooling' => true,
        'read_gpu' => false,
        // plugin-only settings
        'idrac_host' => '',          // blank = local BMC through /dev/ipmi0 (fastest)
        'idrac_user' => 'root',
        'idrac_pass' => '',
        'data_dir' => '/mnt/user/appdata/idrac-fan-curves',
        'history_days' => 30,
    ];
}

const IFC_INT_LIMITS = [
    'fixed_pct' => [0, 100], 'min_pct' => [0, 100], 'max_pct' => [0, 100], 'interval_s' => [3, 300],
    'smoothing_s' => [0, 600], 'deadband_pct' => [0, 20], 'ramp_up_pct' => [1, 100], 'ramp_down_pct' => [1, 100], 'hold_down_s' => [0, 1800],
    'history_days' => [1, 365],
];
const IFC_FLOAT_LIMITS = ['failsafe_c' => [50, 100], 'failsafe_release_c' => [40, 100]];
const IFC_BOOLS = ['enabled', 'disable_pcie_cooling', 'read_gpu'];
const IFC_STRINGS = ['idrac_host', 'idrac_user', 'idrac_pass', 'data_dir'];

/**
 * Validate a full settings array. Returns [settings, errors]; errors is a list of
 * ['loc' => [field], 'msg' => text], which the page uses to highlight the bad field.
 */
function ifc_validate(array $in): array
{
    $d = ifc_defaults();
    $s = [];
    $err = [];
    $bad = function ($k, $m) use (&$err) { $err[] = ['loc' => ['body', $k], 'msg' => $m]; };

    $s['mode'] = $in['mode'] ?? $d['mode'];
    if (!in_array($s['mode'], ['auto', 'fixed', 'curve'], true)) $bad('mode', "mode must be auto, fixed or curve");

    foreach (IFC_INT_LIMITS as $k => [$lo, $hi]) {
        $v = $in[$k] ?? $d[$k];
        if (!is_numeric($v) || (float)$v != (int)$v) { $bad($k, "$k must be a whole number"); $s[$k] = $d[$k]; continue; }
        $v = (int)$v;
        if ($v < $lo || $v > $hi) $bad($k, "$k must be between $lo and $hi");
        $s[$k] = $v;
    }
    foreach (IFC_FLOAT_LIMITS as $k => [$lo, $hi]) {
        $v = $in[$k] ?? $d[$k];
        if (!is_numeric($v)) { $bad($k, "$k must be a number"); $s[$k] = $d[$k]; continue; }
        $v = (float)$v;
        if ($v < $lo || $v > $hi) $bad($k, "$k must be between $lo and $hi");
        $s[$k] = $v;
    }
    foreach (IFC_BOOLS as $k) {
        $v = $in[$k] ?? $d[$k];
        $s[$k] = is_bool($v) ? $v : in_array(strtolower((string)$v), ['1', 'true', 'yes', 'on', 'enable'], true);
    }
    foreach (IFC_STRINGS as $k) $s[$k] = trim((string)($in[$k] ?? $d[$k]));
    // written to as root, so keep it to array/pool storage and no ".." tricks
    if (!preg_match('#^/mnt/[^\0]+$#', $s['data_dir']) || preg_match('#(^|/)\.\.?(/|$)#', $s['data_dir'])) {
        $bad('data_dir', 'History folder must be a full path under /mnt, e.g. /mnt/user/appdata/idrac-fan-curves');
    }

    // curves: one per sensor, points sorted by temperature and clamped 0-100 %
    $curves = [];
    $src = is_array($in['curves'] ?? null) ? $in['curves'] : $d['curves'];
    foreach ($src as $c) {
        if (!is_array($c) || !in_array($c['sensor'] ?? '', IFC_SENSORS, true)) { $bad('curves', 'Unknown curve sensor'); continue; }
        $pts = [];
        foreach ((array)($c['points'] ?? []) as $p) {
            if (!is_array($p) || count($p) < 2 || !is_numeric($p[0]) || !is_numeric($p[1])) { $bad('curves', 'Bad curve point'); continue 2; }
            $pts[] = [(float)$p[0], max(0.0, min(100.0, (float)$p[1]))];
        }
        if (!$pts) { $bad('curves', 'A curve needs at least one point'); continue; }
        usort($pts, fn($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        $curves[$c['sensor']] = ['sensor' => $c['sensor'], 'enabled' => (bool)($c['enabled'] ?? true), 'points' => $pts];
    }
    foreach ($d['curves'] as $c) if (!isset($curves[$c['sensor']])) $curves[$c['sensor']] = $c;   // never lose a sensor
    $s['curves'] = array_values(array_intersect_key(array_replace(array_flip(IFC_SENSORS), $curves), $curves));

    // two custom curve slots: 12 bar values each, or null
    $slots = array_slice(array_pad(is_array($in['custom_curves'] ?? null) ? array_values($in['custom_curves']) : [], 2, null), 0, 2);
    $s['custom_curves'] = array_map(fn($c) => is_array($c) ? array_map(fn($x) => max(0.0, min(100.0, (float)$x)), array_values($c)) : null, $slots);

    // keep field order the same as the defaults
    $s = array_merge(array_intersect_key($d, $s), $s);
    return [$s, $err];
}

function ifc_settings(): array
{
    $raw = @file_get_contents(IFC_SETTINGS);
    $in = $raw ? json_decode($raw, true) : null;
    if (!is_array($in)) return ifc_defaults();
    [$s] = ifc_validate($in);
    return $s;
}

/** Merge a partial update into the saved settings. Returns [settings, errors]; nothing is saved on error. */
function ifc_update(array $partial): array
{
    [$s, $err] = ifc_validate(array_merge(ifc_settings(), $partial));
    if ($err) return [null, $err];
    if (!ifc_write_atomic(IFC_SETTINGS, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))) {
        return [null, [['loc' => ['body'], 'msg' => 'Could not write ' . IFC_SETTINGS]]];
    }
    ifc_poke();
    return [$s, []];
}

/** Public view of the settings (no passwords). */
function ifc_public(array $s): array
{
    $s['idrac_pass'] = $s['idrac_pass'] === '' ? '' : '********';
    return $s;
}

/** Tell the daemon something changed: it runs a cycle now and goes straight to the new target. */
function ifc_poke(): void
{
    @mkdir(IFC_RAM, 0755, true);
    @file_put_contents(IFC_POKE, sprintf('%.6f', microtime(true)));
}

function ifc_state(): array
{
    $st = json_decode((string)@file_get_contents(IFC_STATE), true);
    return is_array($st) ? $st : [];
}

/** PID of the running daemon, or null. The daemon holds IFC_LOCK, so this can't be fooled by a stale pid file. */
function ifc_daemon_pid(): ?int
{
    if (!ifc_lock_held()) return null;
    $pid = (int)@file_get_contents(IFC_PID);
    if ($pid > 0 && str_contains((string)@file_get_contents("/proc/$pid/cmdline"), basename(IFC_DAEMON))) return $pid;
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $f) {          // pid file missing or wrong: find it
        if (str_contains((string)@file_get_contents($f), IFC_DAEMON)) return (int)basename(dirname($f));
    }
    return 0;   // locked but not found (shouldn't happen) - still counts as running for callers that only test it
}

/** True while a daemon holds the lock. */
function ifc_lock_held(): bool
{
    if (!file_exists(IFC_LOCK)) return false;
    $f = @fopen(IFC_LOCK, 'r');
    if (!$f) return false;
    $free = flock($f, LOCK_EX | LOCK_NB);
    if ($free) flock($f, LOCK_UN);
    fclose($f);
    return !$free;
}

/* ------------------------------------------------------------------ curves */

function ifc_interpolate(array $points, float $temp): float
{
    if ($temp <= $points[0][0]) return $points[0][1];
    for ($i = 1; $i < count($points); $i++) {
        [$t1, $p1] = $points[$i - 1];
        [$t2, $p2] = $points[$i];
        if ($temp <= $t2) return $t2 == $t1 ? $p1 : $p1 + ($p2 - $p1) * ($temp - $t1) / ($t2 - $t1);
    }
    return $points[count($points) - 1][1];
}

function ifc_sensor(array $r, string $name): ?float
{
    if ($name === 'cpu') return $r['cpus'] ? max($r['cpus']) : null;
    return $r[$name] ?? null;
}

/** Highest speed any enabled curve asks for. Returns [pct|null, sensor|null]. */
function ifc_curve_target(array $s, array $r, float $offset = 0.0): array
{
    $best = null;
    $who = null;
    foreach ($s['curves'] as $c) {
        if (!$c['enabled']) continue;
        $t = ifc_sensor($r, $c['sensor']);
        if ($t === null) continue;
        $pct = ifc_interpolate($c['points'], $t + $offset);
        if ($best === null || $pct > $best) { $best = $pct; $who = $c['sensor']; }
    }
    return [$best, $who];
}

function ifc_readings(array $cpus = [], ?float $inlet = null, ?float $exhaust = null, ?float $gpu = null, array $fans = []): array
{
    return ['cpus' => array_values($cpus), 'inlet' => $inlet, 'exhaust' => $exhaust, 'gpu' => $gpu, 'fans' => $fans];
}

function ifc_readings_dict(array $r): array
{
    return ['cpu' => ifc_sensor($r, 'cpu'), 'cpus' => $r['cpus'], 'inlet' => $r['inlet'], 'exhaust' => $r['exhaust'],
            'gpu' => $r['gpu'], 'fans' => (object)$r['fans']];
}

/* ------------------------------------------------------------------ IPMI */

class IfcIpmiError extends RuntimeException {}

/** Parse `ipmitool sdr type ...` output into [name, entity, value] rows. */
function ifc_parse_sdr(string $text): array
{
    $rows = [];
    foreach (explode("\n", $text) as $line) {
        $p = array_map('trim', explode('|', $line));
        if (count($p) < 5) continue;
        [$name, , $status, $entity, $reading] = $p;
        $v = (preg_match('/-?\d+(?:\.\d+)?/', $reading, $m) && !in_array(strtolower($status), ['ns', 'na'])) ? (float)$m[0] : null;
        $rows[] = [$name, $entity, $v];
    }
    return $rows;
}

/** Parse `ipmi-sensors --comma-separated-output --no-header-output` (freeipmi) into [id, name, type, value]. */
function ifc_parse_freeipmi(string $text): array
{
    $rows = [];
    foreach (explode("\n", trim($text)) as $line) {
        if ($line === '') continue;
        $c = str_getcsv($line, ',', '"', '');
        if (count($c) < 4) continue;
        $v = is_numeric($c[3]) ? (float)$c[3] : null;
        $rows[] = [(int)$c[0], trim($c[1]), trim($c[2]), $v];
    }
    usort($rows, fn($a, $b) => $a[0] <=> $b[0]);
    return $rows;
}

/**
 * Turn sensor rows into readings. Works for both tools:
 *  - CPU temps: "Processor N ..." (freeipmi entity names), entity 3.N (ipmitool), or plain "Temp"/"CPU..."
 *  - Inlet / Exhaust by name; fans "FanN RPM" -> "FanN".
 */
function ifc_readings_from_rows(array $temps, array $fans): array
{
    $cpus = [];
    $inlet = $exhaust = null;
    $order = 0;
    foreach ($temps as [$name, $entity, $v]) {
        if ($v === null) continue;
        $low = strtolower($name);
        if (str_contains($low, 'inlet')) $inlet = $v;
        elseif (str_contains($low, 'exhaust')) $exhaust = $v;
        elseif (preg_match('/processor\s*(\d+)/', $low, $m)) $cpus[sprintf('a%03d', (int)$m[1])] = $v;
        elseif (str_starts_with($entity, '3.')) $cpus[sprintf('b%s', $entity)] = $v;
        elseif ($low === 'temp' || $low === 'cpu temp' || str_starts_with($low, 'cpu')) $cpus[sprintf('c%03d', $order++)] = $v;
    }
    ksort($cpus, SORT_NATURAL);
    $f = [];
    foreach ($fans as [$name, $v]) {
        if ($v === null) continue;
        $key = preg_match('/fan\s*([0-9a-z]+)/i', $name, $m) ? 'Fan' . strtoupper($m[1]) : trim(str_ireplace(' RPM', '', $name));
        $f[$key] = (int)round($v);
    }
    return ifc_readings(array_values($cpus), $inlet, $exhaust, null, $f);
}

class IfcIpmi
{
    public string $backend;
    private array $net = [];
    private float $simPct = 30;
    private bool $simAuto = true;
    private float $simT0;

    // Dell OEM raw commands (iDRAC 7/8, 12th/13th gen PowerEdge)
    const MANUAL = ['30', '30', '01', '00'];
    const AUTO = ['30', '30', '01', '01'];
    const PCIE_OFF = ['30', 'ce', '00', '16', '05', '00', '00', '00', '05', '00', '01', '00', '00'];
    const PCIE_ON = ['30', 'ce', '00', '16', '05', '00', '00', '00', '05', '00', '00', '00', '00'];

    public function __construct(array $s)
    {
        $this->simT0 = microtime(true);
        $this->backend = getenv('IFC_SIM') ? 'sim' : (self::find('ipmi-raw') && self::find('ipmi-sensors') ? 'freeipmi' : (self::find('ipmitool') ? 'ipmitool' : 'none'));
        if ($s['idrac_host'] !== '') $this->net = [$s['idrac_host'], $s['idrac_user'], $s['idrac_pass']];
    }

    public static function find(string $bin): ?string
    {
        foreach (array_filter(explode(':', (getenv('IFC_BIN') ? getenv('IFC_BIN') . ':' : '') . '/usr/sbin:/usr/bin:/sbin:/bin:/usr/local/sbin:/usr/local/bin')) as $d) {
            if (is_executable("$d/$bin")) return "$d/$bin";
        }
        return null;
    }

    public function describe(): string
    {
        $tool = ['freeipmi' => 'freeipmi', 'ipmitool' => 'ipmitool', 'sim' => 'simulator', 'none' => 'no IPMI tool'][$this->backend];
        return ($this->net ? "iDRAC {$this->net[0]}" : 'local BMC') . " · $tool";
    }

    private function exec(array $argv, int $timeout = 20, array $env = []): string
    {
        $cmd = implode(' ', array_map('escapeshellarg', $argv));
        if ($timeout > 0 && self::find('timeout')) $cmd = 'timeout ' . $timeout . ' ' . $cmd;
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env ? array_merge(getenv(), $env) : null);
        if (!is_resource($p)) throw new IfcIpmiError('could not run ' . $argv[0]);
        $out = stream_get_contents($pipes[1]);
        $errs = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($p);
        if ($rc === 124) throw new IfcIpmiError(basename($argv[0]) . ' timed out');
        if ($rc !== 0) throw new IfcIpmiError(trim($errs ?: $out) ?: basename($argv[0]) . " exit $rc");
        return $out;
    }

    // Run a freeipmi tool. Over the network the password goes in a 0600 config file for this one
    // call, not on the command line, where any user could read it in ps or /proc/<pid>/cmdline.
    private function freeipmi(string $tool, array $args): string
    {
        if (!$this->net) return $this->exec(array_merge([self::find($tool)], $args));
        $conf = $this->freeipmiConf();
        try {
            return $this->exec(array_merge([self::find($tool), '-h', $this->net[0], '-u', $this->net[1], '--config-file', $conf, '-D', 'LAN_2_0'], $args));
        } finally {
            @unlink($conf);
        }
    }

    private function freeipmiConf(): string
    {
        $pass = $this->net[2];
        if (preg_match('/[\r\n\0]/', $pass)) throw new IfcIpmiError('The iDRAC password cannot contain a line break');
        $dir = IFC_RAM . '/freeipmi';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) throw new IfcIpmiError("could not create $dir");
        @chmod($dir, 0700);
        $conf = @tempnam($dir, 'conf');                   // mkstemp: mode 0600
        if ($conf === false || dirname($conf) !== realpath($dir)) {
            if ($conf !== false) @unlink($conf);
            throw new IfcIpmiError("could not create a password file in $dir");
        }
        // freeipmi.conf(5): quote the value and backslash-escape \, " and #
        $line = 'password "' . addcslashes($pass, '\\"#') . "\"\n";
        if (@file_put_contents($conf, $line) !== strlen($line)) {
            @unlink($conf);
            throw new IfcIpmiError("could not write $conf");
        }
        return $conf;
    }

    private function ipmitool(array $args, int $timeout = 20): string
    {
        $argv = [self::find('ipmitool')];
        if ($this->net) $argv = array_merge($argv, ['-I', 'lanplus', '-H', $this->net[0], '-U', $this->net[1], '-E']);
        return $this->exec(array_merge($argv, $args), $timeout, $this->net ? ['IPMI_PASSWORD' => $this->net[2]] : []);
    }

    public function raw(array $bytes): void
    {
        switch ($this->backend) {
            case 'sim':
                $this->simRaw($bytes);
                return;
            case 'freeipmi':
                $out = $this->freeipmi('ipmi-raw', array_merge(['00'], $bytes));
                // "rcvd: 30 00" - the second byte is the completion code
                if (preg_match('/rcvd:\s*[0-9a-f]{2}\s+([0-9a-f]{2})/i', $out, $m) && strtolower($m[1]) !== '00') {
                    if (strtolower($m[1]) === 'd4') throw new IfcIpmiError('The iDRAC refused manual fan control. This happens on iDRAC 9 firmware 3.34.34.34 and later, on blade/modular servers, and (over the network) with an iDRAC account that is not an Administrator. The fans stay on Dell automatic control.');
                    throw new IfcIpmiError('iDRAC refused the command (completion code 0x' . $m[1] . ')');
                }
                return;
            case 'ipmitool':
                try {
                    $this->ipmitool(array_merge(['raw'], array_map(fn($b) => "0x$b", $bytes)));
                } catch (IfcIpmiError $e) {
                    if (stripos($e->getMessage(), 'rsp=0xd4') !== false || stripos($e->getMessage(), 'insufficient privilege') !== false) {
                        throw new IfcIpmiError('The iDRAC refused manual fan control. This happens on iDRAC 9 firmware 3.34.34.34 and later, on blade/modular servers, and (over the network) with an iDRAC account that is not an Administrator. The fans stay on Dell automatic control.');
                    }
                    throw $e;
                }
                return;
            default:
                throw new IfcIpmiError('No IPMI tool found - install the IPMI plugin from Apps');
        }
    }

    public function setAuto(): void { $this->raw(self::AUTO); }
    public function setManual(): void { $this->raw(self::MANUAL); }
    public function setPcieCooling(bool $on): void { $this->raw($on ? self::PCIE_ON : self::PCIE_OFF); }

    public function setSpeed(int $pct): void
    {
        $this->raw(['30', '30', '02', 'ff', sprintf('%02x', max(0, min(100, $pct)))]);
    }

    public function read(bool $gpu = false): array
    {
        switch ($this->backend) {
            case 'sim':
                $r = $this->simRead();
                break;
            case 'freeipmi':
                $out = $this->freeipmi('ipmi-sensors',
                    ['--sensor-types=Temperature,Fan', '--comma-separated-output', '--no-header-output', '--entity-sensor-names', '--quiet-cache']);
                $temps = $fans = [];
                foreach (ifc_parse_freeipmi($out) as [$id, $name, $type, $v]) {
                    if (stripos($type, 'temp') !== false) $temps[] = [$name, '', $v];
                    elseif (stripos($type, 'fan') !== false) $fans[] = [$name, $v];
                }
                $r = ifc_readings_from_rows($temps, $fans);
                break;
            case 'ipmitool':
                $temps = ifc_parse_sdr($this->ipmitool(['sdr', 'type', 'temperature']));
                $fans = [];
                try {
                    foreach (ifc_parse_sdr($this->ipmitool(['sdr', 'type', 'fan'])) as [$n, , $v]) $fans[] = [$n, $v];
                } catch (IfcIpmiError $e) {
                    ifc_log('fan read failed: ' . $e->getMessage());
                }
                $r = ifc_readings_from_rows($temps, $fans);
                break;
            default:
                throw new IfcIpmiError('No IPMI tool found - install the IPMI plugin from Apps');
        }
        if (!$r['cpus'] && $r['inlet'] === null && $r['exhaust'] === null) throw new IfcIpmiError('No temperature sensors found');
        if ($gpu) $r['gpu'] = ifc_gpu_temp($this->backend === 'sim');
        return $r;
    }

    // ---- simulator (IFC_SIM=1) for testing off a real server
    private function simRaw(array $b): void
    {
        if ($b === self::AUTO) $this->simAuto = true;
        elseif ($b === self::MANUAL) $this->simAuto = false;
        elseif (array_slice($b, 0, 4) === ['30', '30', '02', 'ff']) $this->simPct = hexdec($b[4]);
    }

    private function simRead(): array
    {
        $t = microtime(true) - $this->simT0;
        $pct = $this->simAuto ? 35 : $this->simPct;
        $load = 50 + 15 * sin($t / 90);
        $cpu = 30 + $load * 0.6 - $pct * 0.15 + mt_rand(-10, 10) / 10;
        $fans = [];
        for ($i = 1; $i <= 6; $i++) $fans["Fan$i"] = (int)(1800 + $pct * 120 + $i * 40);
        return ifc_readings([round($cpu), round($cpu - 3)], round(22 + mt_rand(-4, 4) / 10), round($cpu - 18), null, $fans);
    }
}

function ifc_gpu_temp(bool $sim = false): ?float
{
    if ($sim) return 38 + mt_rand(-10, 10) / 10;
    $smi = IfcIpmi::find('nvidia-smi');
    if (!$smi) return null;
    $out = (string)@shell_exec(escapeshellarg($smi) . ' --query-gpu=temperature.gpu --format=csv,noheader,nounits 2>/dev/null');
    $t = array_map('floatval', array_filter(preg_split('/\s+/', trim($out)), 'is_numeric'));
    return $t ? max($t) : null;
}

/* ------------------------------------------------------------------ data folder */

/** The history folder, or null while it isn't available (e.g. array stopped). */
function ifc_data_dir(array $s): ?string
{
    $d = rtrim($s['data_dir'], '/');
    if (str_starts_with($d, '/mnt/') && !is_dir('/mnt/user') && !getenv('IFC_BOOT')) return null;   // array not started
    if (!is_dir($d) && !@mkdir($d, 0755, true)) return null;
    return is_writable($d) ? $d : null;
}

/* ------------------------------------------------------------------ calibration */

/** Learns how fan RPM maps to fan % so the speed can be shown while Dell auto is in control. */
class IfcCalibration
{
    const FALLBACK_MAX_RPM = 15000;
    public array $points = [];
    public ?float $measuredAt = null;
    private ?float $dirtySince = null;
    private ?string $path = null;

    public function __construct(?string $path)
    {
        $this->attach($path);
    }

    /** Point at a file (the data folder may only appear once the array starts). Loads it if we have nothing yet. */
    public function attach(?string $path): void
    {
        if ($path === $this->path) return;
        $this->path = $path;
        if ($path && !$this->points) {
            $d = json_decode((string)@file_get_contents($path), true);
            if (is_array($d)) {
                foreach ((array)($d['points'] ?? []) as $k => $v) $this->points[(int)$k] = (float)$v;
                $this->measuredAt = $d['measured_at'] ?? null;
            }
        }
    }

    public function learn(int $pct, float $rpm, float $weight = 0.3): void
    {
        $old = $this->points[$pct] ?? null;
        $this->points[$pct] = $old === null ? $rpm : $old + ($rpm - $old) * $weight;
        $this->dirtySince ??= microtime(true);
    }

    public function setMeasured(array $pts): void
    {
        foreach ($pts as $p => $r) $this->points[(int)$p] = (float)$r;
        $this->measuredAt = microtime(true);
        $this->save();
    }

    public function maybeSave(int $every = 300): void
    {
        if ($this->dirtySince && microtime(true) - $this->dirtySince > $every) $this->save();
    }

    public function save(): void
    {
        if (!$this->path) return;
        ksort($this->points);
        if (ifc_write_atomic($this->path, json_encode(['points' => (object)$this->points, 'measured_at' => $this->measuredAt], JSON_PRETTY_PRINT))) {
            $this->dirtySince = null;
        }
    }

    /** Fan % for an RPM. Returns [pct, learned] - learned is false while using the fallback guess. */
    public function estimate(float $rpm): array
    {
        $pts = $this->points;
        ksort($pts);
        $mono = [];
        foreach ($pts as $p => $r) if (!$mono || $r > end($mono)[1]) $mono[] = [$p, $r];
        if (count($mono) < 2) return [max(0.0, min(100.0, $rpm / self::FALLBACK_MAX_RPM * 100)), false];
        $n = count($mono);
        if ($rpm <= $mono[0][1]) [$a, $b] = [$mono[0], $mono[1]];
        elseif ($rpm >= $mono[$n - 1][1]) [$a, $b] = [$mono[$n - 2], $mono[$n - 1]];
        else {
            $i = 1;
            while ($rpm > $mono[$i][1]) $i++;
            [$a, $b] = [$mono[$i - 1], $mono[$i]];
        }
        $pct = $a[0] + ($b[0] - $a[0]) * ($rpm - $a[1]) / ($b[1] - $a[1]);
        return [max(0.0, min(100.0, $pct)), true];
    }

    public function info(): array
    {
        $p = $this->points;
        ksort($p);
        return ['points' => (object)array_map(fn($v) => round($v), $p), 'measured_at' => $this->measuredAt];
    }
}

/* ------------------------------------------------------------------ history */

/**
 * History in plain CSV files (no database needed).
 *  raw.csv  - every sample (10 s), last 24 h, in RAM
 *  agg.csv  - 5-minute averages, last `history_days`, in RAM
 * Both are copied to the data folder every 30 min and when the service stops, and restored at start.
 */
class IfcHistory
{
    const COLS = ['cpu', 'inlet', 'exhaust', 'gpu', 'pct', 'rpm'];
    const AGG_S = 300;
    const RAW_KEEP_S = 86400;
    private array $bucket = [];
    private int $bucketTs = 0;
    private float $lastTrim = 0;
    private float $lastPersist = 0;

    public function __construct(private string $ram, private int $keepDays = 30) {}

    public function raw(): string { return "$this->ram/raw.csv"; }
    public function agg(): string { return "$this->ram/agg.csv"; }

    public function setKeepDays(int $d): void { $this->keepDays = $d; }

    private bool $restored = false;

    /**
     * Once the data folder is available (plugins start before the array), merge the saved history
     * in front of whatever has been collected in RAM since boot.
     */
    public function restore(?string $dir): void
    {
        if (!$dir || $this->restored) return;
        $this->restored = true;
        @mkdir($this->ram, 0755, true);
        if (!file_exists("$dir/raw.csv") && !file_exists("$dir/agg.csv")) return;
        foreach (['raw.csv', 'agg.csv'] as $f) {
            $cur = @file("$this->ram/$f", FILE_SKIP_EMPTY_LINES) ?: [];
            $first = $cur ? (int)$cur[0] : PHP_INT_MAX;
            $old = array_filter(@file("$dir/$f", FILE_SKIP_EMPTY_LINES) ?: [], fn($l) => (int)$l < $first);
            if ($old) ifc_write_atomic("$this->ram/$f", implode('', $old) . implode('', $cur));
        }
        ifc_log("History restored from $dir");
    }

    private static function fmt(?float $v): string { return $v === null ? '' : (string)round($v, 1); }

    private static function line(int $ts, array $vals): string
    {
        return $ts . ',' . implode(',', array_map([self::class, 'fmt'], $vals));
    }

    private static function aggLine(int $ts, array $rows): string
    {
        $out = [];
        foreach (array_keys(self::COLS) as $i) {
            $v = array_filter(array_column($rows, $i), fn($x) => $x !== null);
            $out[] = $v ? array_sum($v) / count($v) : null;
        }
        $cpus = array_filter(array_column($rows, 0), fn($x) => $x !== null);
        $out[] = $cpus ? max($cpus) : null;
        return self::line($ts, $out);
    }

    public function add(array $row): void
    {
        @mkdir($this->ram, 0755, true);
        $vals = array_map(fn($c) => isset($row[$c]) ? (float)$row[$c] : null, self::COLS);
        @file_put_contents($this->raw(), self::line((int)$row['ts'], $vals) . "\n", FILE_APPEND);
        $bt = intdiv((int)$row['ts'], self::AGG_S) * self::AGG_S;
        if ($this->bucketTs && $bt !== $this->bucketTs) $this->flushBucket();
        $this->bucketTs = $bt;
        $this->bucket[] = $vals;
        if (microtime(true) - $this->lastTrim > 3600) $this->trim();
    }

    private function flushBucket(): void
    {
        if ($this->bucket) @file_put_contents($this->agg(), self::aggLine($this->bucketTs, $this->bucket) . "\n", FILE_APPEND);
        $this->bucket = [];
    }

    private function trim(): void
    {
        $this->lastTrim = microtime(true);
        foreach ([$this->raw() => time() - self::RAW_KEEP_S, $this->agg() => time() - $this->keepDays * 86400] as $f => $cut) {
            $lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $keep = array_filter($lines, fn($l) => (int)$l >= $cut);
            if (count($keep) !== count($lines)) ifc_write_atomic($f, $keep ? implode("\n", $keep) . "\n" : '');
        }
    }

    /** Copy RAM history to the data folder (every 30 min, and on stop). */
    public function persist(?string $dir, bool $force = false): void
    {
        if (!$dir || (!$force && microtime(true) - $this->lastPersist < 1800)) return;
        $this->lastPersist = microtime(true);
        if ($force) $this->flushBucket();
        foreach (['raw.csv', 'agg.csv'] as $f) if (file_exists("$this->ram/$f")) ifc_write_atomic("$dir/$f", (string)file_get_contents("$this->ram/$f"));
    }

    /** Averaged history in about `points` buckets for the chart. */
    public function query(int $seconds, int $points = 360): array
    {
        $bucket = max(10, (int)ceil($seconds / $points));
        $now = time();
        $since = $now - $seconds;
        $useRaw = $seconds <= self::RAW_KEEP_S;
        $acc = [];
        foreach ([$useRaw ? $this->raw() : $this->agg()] as $f) {
            $fh = @fopen($f, 'r');
            if (!$fh) continue;
            while (($l = fgets($fh)) !== false) {
                $c = explode(',', rtrim($l));
                $ts = (int)$c[0];
                if ($ts < $since || count($c) < 7) continue;
                $b = intdiv($ts, $bucket) * $bucket;
                $a = &$acc[$b];
                foreach (self::COLS as $i => $k) {
                    if ($c[$i + 1] === '') continue;
                    $a[$k][0] = ($a[$k][0] ?? 0) + (float)$c[$i + 1];
                    $a[$k][1] = ($a[$k][1] ?? 0) + 1;
                }
                $mx = $useRaw ? $c[1] : ($c[7] ?? '');
                if ($mx !== '') $a['max'] = max($a['max'] ?? -INF, (float)$mx);
                unset($a);
            }
            fclose($fh);
        }
        // include the 5-minute bucket still being filled for long ranges
        if (!$useRaw && $this->bucket) {
            $b = intdiv($this->bucketTs, $bucket) * $bucket;
            foreach ($this->bucket as $vals) foreach (self::COLS as $i => $k) if ($vals[$i] !== null) {
                $acc[$b][$k][0] = ($acc[$b][$k][0] ?? 0) + $vals[$i];
                $acc[$b][$k][1] = ($acc[$b][$k][1] ?? 0) + 1;
            }
        }
        ksort($acc);
        $out = [];
        foreach ($acc as $b => $a) {
            $d = ['ts' => $b + intdiv($bucket, 2)];
            foreach (self::COLS as $k) $d[$k] = isset($a[$k]) ? round($a[$k][0] / $a[$k][1], 1) : null;
            $d['cpu_max'] = isset($a['max']) && is_finite($a['max']) ? $a['max'] : null;
            $out[] = $d;
        }
        return ['bucket_s' => $bucket, 'since' => $since, 'until' => $now, 'points' => $out];
    }
}

/* ------------------------------------------------------------------ controller */

/** One control cycle: read temps, work out a fan speed, push it to the iDRAC. */
class IfcController
{
    public array $state = ['mode' => null, 'applied_pct' => null, 'dell_auto' => true, 'failsafe' => false, 'error' => null,
                           'driver' => null, 'readings' => null, 'ts' => null, 'est_pct' => null, 'est_learned' => false,
                           'calibrating' => null, 'smoothed' => null];
    public array $smooth = [];
    public array $recent = [];          // recent curve targets, newest last (for the slow-down hold)
    public ?float $current = null;
    public ?bool $dellAuto = null;
    private float $lastAssert = 0;
    private int $failures = 0;
    private bool $failsafe = false;
    private ?bool $pcieApplied = null;
    private ?int $heldPct = null;
    private float $heldSince = 0;
    public bool $jump = false;          // set by a user change: next cycle goes straight to target
    public $stopCheck = null;           // callable: true when the service is being stopped (ends calibration early)
    public $onState = null;             // callable: state changed mid-calibration

    const CAL_STEPS = [10, 20, 30, 40, 50, 60, 70, 80, 90, 100];
    public float $calSettleS = 12;
    public float $calPollS = 3;

    public function __construct(public object $ipmi, public IfcCalibration $cal, public ?IfcHistory $history = null) {}

    private function toDell(): void
    {
        if ($this->dellAuto !== true) {
            $this->ipmi->setAuto();
            $this->dellAuto = true;
            $this->current = null;
            ifc_log('Dell automatic fan control', true);
        }
    }

    private function toSpeed(int $pct): void
    {
        $now = microtime(true);
        $changed = $this->dellAuto !== false || $pct !== $this->state['applied_pct'];
        if ($changed || $now - $this->lastAssert > IFC_REASSERT_S) {
            $this->ipmi->setManual();
            $this->ipmi->setSpeed($pct);
            $this->dellAuto = false;
            $this->lastAssert = $now;
            if ($changed) ifc_log("Fans -> $pct%");
        }
    }

    public function safeDell(): void
    {
        try {
            $this->dellAuto = null;
            $this->toDell();
        } catch (IfcIpmiError $e) {
            ifc_log('Could not hand back to Dell auto: ' . $e->getMessage(), true);
        }
    }

    public function cycle(array $s): void
    {
        $jump = $this->jump;
        $this->jump = false;
        if ($jump) { $this->smooth = []; $this->recent = []; }

        if ($this->pcieApplied !== $s['disable_pcie_cooling']) {
            try {
                $this->ipmi->setPcieCooling(!$s['disable_pcie_cooling']);
            } catch (IfcIpmiError $e) {
                ifc_log('PCIe cooling response not changed: ' . $e->getMessage());
            }
            $this->pcieApplied = $s['disable_pcie_cooling'];   // don't retry every cycle
        }

        $gpu = $s['read_gpu'];
        foreach ($s['curves'] as $c) if ($c['enabled'] && $c['sensor'] === 'gpu') $gpu = true;
        try {
            $r = $this->ipmi->read($gpu);
            $this->failures = 0;
        } catch (IfcIpmiError $e) {
            $this->failures++;
            ifc_log("Sensor read failed ($this->failures): " . $e->getMessage());
            if ($this->failures >= IFC_MAX_READ_FAILURES) $this->safeDell();
            $this->state['error'] = $e->getMessage();
            $this->state['ts'] = microtime(true);
            return;
        }

        $cpu = ifc_sensor($r, 'cpu');
        if ($cpu !== null && $cpu >= $s['failsafe_c'] && !$this->failsafe) {
            ifc_log(sprintf('Failsafe: CPU %.0f C >= %.0f C - Dell takes over', $cpu, $s['failsafe_c']), true);
            $this->failsafe = true;
        } elseif ($this->failsafe && $cpu !== null && $cpu <= $s['failsafe_release_c']) {
            ifc_log(sprintf('Failsafe released at %.0f C', $cpu), true);
            $this->failsafe = false;
        }

        $driver = null;
        if ($s['mode'] === 'auto' || $this->failsafe) {
            $this->toDell();
            $applied = null;
        } else {
            if ($s['mode'] === 'fixed') {
                $new = (float)$s['fixed_pct'];
                $driver = 'fixed';
            } else {
                $sm = $this->smoothed($s, $r);
                [$target, $driver] = ifc_curve_target($s, $sm);
                if ($target === null) {               // no usable sensor - be safe
                    $this->toDell();
                    $this->record($s, $r, null, 'no curve sensor available');
                    return;
                }
                if ($cpu !== null && $cpu >= $s['failsafe_c'] - 5) $target = max($target, ifc_curve_target($s, $r)[0]);  // near failsafe: raw reading
                // Hold before slowing down: speed up as soon as the curve asks, but only slow down to the
                // highest speed the curve has asked for over the hold time, so load that comes and goes
                // settles at one steady speed instead of making the fans wind up and down.
                $keep = max(1, (int)ceil($s['hold_down_s'] / max(1, $s['interval_s'])));
                $this->recent[] = $target;
                if (count($this->recent) > $keep) $this->recent = array_slice($this->recent, -$keep);
                $cur = $this->current;
                if ($cur !== null && $target < $cur) $target = min($cur, max($this->recent));
                $diff = $cur !== null ? $target - $cur : 0;
                $step = max(1, (float)$s['deadband_pct']);     // every change is at least the deadband, so no 1-2 % creeping
                if ($cur === null || $jump) $new = $target;
                elseif (abs($diff) < $s['deadband_pct'] && !(($target >= $s['max_pct'] && $s['max_pct'] > $cur) || ($target <= $s['min_pct'] && $s['min_pct'] < $cur))) $new = $cur;
                elseif ($diff > 0) $new = $cur + min($diff, max($s['ramp_up_pct'], $step));
                else $new = $cur - min(-$diff, max($s['ramp_down_pct'], $step));
            }
            $new = max($s['min_pct'], min($s['max_pct'], $new));
            $this->current = $new;
            $applied = (int)round($new);
            $this->toSpeed($applied);
        }
        $this->record($s, $r, $applied, null, $driver);
    }

    /** Exponential moving average of each sensor so brief load spikes don't move the fans. */
    private function smoothed(array $s, array $r): array
    {
        $a = $s['smoothing_s'] <= 0 ? 1.0 : 1 - exp(-$s['interval_s'] / $s['smoothing_s']);
        foreach (IFC_SENSORS as $k) {
            $v = ifc_sensor($r, $k);
            if ($v === null) unset($this->smooth[$k]);
            else $this->smooth[$k] = isset($this->smooth[$k]) ? $this->smooth[$k] + $a * ($v - $this->smooth[$k]) : $v;
        }
        $this->state['smoothed'] = array_map(fn($v) => round($v, 1), $this->smooth) ?: null;
        $g = fn($k) => $this->smooth[$k] ?? null;
        return ifc_readings($g('cpu') !== null ? [$g('cpu')] : [], $g('inlet'), $g('exhaust'), $g('gpu'));
    }

    public static function avgRpm(array $r): ?float
    {
        $spin = array_filter($r['fans'], fn($v) => $v > 0);
        return $spin ? array_sum($spin) / count($spin) : null;
    }

    private function record(array $s, array $r, ?int $applied, ?string $err, ?string $driver = null): void
    {
        $now = microtime(true);
        $rpm = self::avgRpm($r);
        // learn RPM <-> % while holding a speed steady (fans need ~20 s to settle)
        if ($applied !== null && !$this->dellAuto) {
            if ($applied !== $this->heldPct) { $this->heldPct = $applied; $this->heldSince = $now; }
            elseif ($rpm && $now - $this->heldSince >= 20) { $this->cal->learn($applied, $rpm); $this->cal->maybeSave(); }
        } else {
            $this->heldPct = null;
        }
        $est = null;
        $learned = false;
        if ($applied === null && $rpm) { [$e, $learned] = $this->cal->estimate($rpm); $est = (int)round($e); }
        $this->state = array_merge($this->state, ['mode' => $s['mode'], 'applied_pct' => $applied, 'dell_auto' => (bool)$this->dellAuto,
            'failsafe' => $this->failsafe, 'error' => $err, 'driver' => $driver, 'readings' => ifc_readings_dict($r), 'ts' => $now,
            'est_pct' => $est, 'est_learned' => $learned]);
        $this->history?->add(['ts' => (int)$now, 'cpu' => ifc_sensor($r, 'cpu'), 'inlet' => $r['inlet'], 'exhaust' => $r['exhaust'],
            'gpu' => $r['gpu'], 'pct' => $applied ?? $est, 'rpm' => $rpm ? round($rpm) : null]);
    }

    /** Step the fans 10 % -> 100 % and record the RPM at each step (~2 min, loud at the top). */
    public function calibrate(array $s): void
    {
        $measured = [];
        ifc_log('Calibration started', true);
        try {
            $this->ipmi->setManual();
            $this->dellAuto = false;
            foreach (self::CAL_STEPS as $n => $pct) {
                $this->state['calibrating'] = ['pct' => $pct, 'step' => $n + 1, 'of' => count(self::CAL_STEPS)];
                $this->ipmi->setSpeed($pct);
                $r = null;
                $waited = 0.0;
                while ($waited < $this->calSettleS) {     // keep the page live while fans settle
                    $step = min($this->calPollS, $this->calSettleS - $waited);
                    usleep((int)($step * 1e6));
                    $waited += $step;
                    if ($this->stopCheck && ($this->stopCheck)()) return;
                    try {
                        $r = $this->ipmi->read();
                    } catch (IfcIpmiError $e) {
                        ifc_log('Calibration read failed: ' . $e->getMessage());
                        continue;
                    }
                    $rpm = self::avgRpm($r);
                    $this->state = array_merge($this->state, ['readings' => ifc_readings_dict($r), 'ts' => microtime(true),
                        'applied_pct' => $pct, 'est_pct' => null, 'error' => null]);
                    $this->history?->add(['ts' => time(), 'cpu' => ifc_sensor($r, 'cpu'), 'inlet' => $r['inlet'], 'exhaust' => $r['exhaust'],
                        'gpu' => $r['gpu'], 'pct' => $pct, 'rpm' => $rpm ? round($rpm) : null]);
                    if ($this->onState) ($this->onState)();
                    if (ifc_sensor($r, 'cpu') !== null && ifc_sensor($r, 'cpu') >= $s['failsafe_c']) {
                        ifc_log('Calibration aborted - CPU at failsafe temperature', true);
                        break 2;
                    }
                }
                $rpm = $r ? self::avgRpm($r) : null;
                if ($rpm) { $measured[$pct] = $rpm; ifc_log(sprintf('Calibration %d%% = %d rpm', $pct, $rpm)); }
            }
            if ($measured) $this->cal->setMeasured($measured);
        } finally {
            $this->state['calibrating'] = null;
            $this->state['applied_pct'] = null;    // force the next cycle to re-apply its speed
            $this->current = null;
            $this->dellAuto = null;
            ifc_log('Calibration finished', true);
        }
    }
}

/* ------------------------------------------------------------------ environment checks for the page */

/**
 * The server model and what we know about it. Dell model numbers carry the generation in the
 * middle digit: R730 -> 3 (13th gen, iDRAC 8), R620 -> 2 (12th gen, iDRAC 7), R740 -> 4 (14th gen, iDRAC 9).
 * Dell XC appliances (e.g. XC730xd-12) are PowerEdge hardware and follow the same rule.
 */
function ifc_hardware(): array
{
    static $hw = null;
    if ($hw !== null && !getenv('IFC_DMI')) return $hw;
    $read = function ($k) {
        $f = (getenv('IFC_DMI') ?: '/sys/class/dmi/id') . "/$k";
        return is_readable($f) ? trim((string)@file_get_contents($f)) : '';
    };
    $vendor = $read('sys_vendor');
    $model = $read('product_name');
    $gen = null;
    // PowerEdge R730xd, T430, R7525 ... and Dell XC appliances built on them (XC730xd-12, XC6320, XC640)
    if (preg_match('/(?:PowerEdge\s+[A-Z]{1,3}|\bXC)(\d)(\d)(\d)/i', $model, $m)) $gen = 10 + (int)$m[2];
    $status = 'unknown';
    if ($vendor !== '' && stripos($vendor, 'dell') === false) $status = 'not-dell';
    elseif (preg_match('/PowerEdge\s+(M|FC|MX)\d/i', $model)) $status = 'blade';
    elseif ($gen === 12 || $gen === 13) $status = 'supported';
    elseif ($gen === 11) $status = 'untested';
    elseif ($gen !== null && $gen >= 14) $status = 'idrac9';
    return $hw = ['vendor' => $vendor, 'model' => $model, 'generation' => $gen, 'status' => $status];
}

/** Things that would stop iDRAC Fan Curves working or fight it. */
function ifc_checks(): array
{
    $out = [];
    $hw = ifc_hardware();
    $name = htmlspecialchars(trim($hw['model']) ?: 'this server', ENT_QUOTES);
    if ($hw['status'] === 'not-dell') $out[] = ['level' => 'error', 'id' => 'hw', 'msg' => "$name isn't a Dell PowerEdge. iDRAC Fan Curves only works with Dell's iDRAC."];
    elseif ($hw['status'] === 'blade') $out[] = ['level' => 'error', 'id' => 'hw', 'msg' => "$name is a blade or modular server. Its fans belong to the enclosure, so the iDRAC won't accept fan commands from the server."];
    elseif ($hw['status'] === 'idrac9') $out[] = ['level' => 'warn', 'id' => 'hw', 'msg' => "$name is a {$hw['generation']}th-generation PowerEdge with iDRAC 9. Dell removed manual fan control in iDRAC 9 firmware 3.34.34.34 and later, so this only works on firmware 3.30.30.30 or older (and the PCIe card option won't work). If the iDRAC refuses, the fans simply stay on Dell automatic control."];
    elseif ($hw['status'] === 'untested') $out[] = ['level' => 'warn', 'id' => 'hw', 'msg' => "$name is an 11th-generation PowerEdge (iDRAC 6). Dell's fan commands exist on it but iDRAC Fan Curves hasn't been tested there - watch the temperatures and fan speeds after switching it on."];
    $ipmi = new IfcIpmi(ifc_settings());
    if ($ipmi->backend === 'none') $out[] = ['level' => 'error', 'id' => 'noipmi', 'msg' => 'No IPMI tools found. Install the <b>IPMI</b> plugin (by SimonFair) from the Apps tab - iDRAC Fan Curves uses its freeipmi tools to talk to the iDRAC.'];
    $s = ifc_settings();
    $gpuCurve = false;
    foreach ($s['curves'] as $c) if ($c['sensor'] === 'gpu' && $c['enabled']) $gpuCurve = true;
    if (($s['read_gpu'] || $gpuCurve) && !IfcIpmi::find('nvidia-smi') && !getenv('IFC_SIM')) {
        $out[] = ['level' => 'warn', 'id' => 'nogpu', 'msg' => ($gpuCurve ? 'The GPU curve is on' : '<i>Read NVIDIA GPU temperature</i> is on') .
            ', but <b>nvidia-smi</b> wasn\'t found, so there\'s no GPU temperature. Install the <b>Nvidia Driver</b> plugin from the Apps tab (NVIDIA cards only), or switch the GPU option off.'];
    }
    $fan = @parse_ini_file('/boot/config/plugins/ipmi/fan.cfg');
    if (($fan['FANCONTROL'] ?? '') === 'enable') $out[] = ['level' => 'error', 'id' => 'ipmifan', 'msg' => "The IPMI plugin's own <b>Fan Control</b> is switched on, so it will fight iDRAC Fan Curves. Turn it off in Settings &rarr; IPMI &rarr; Fan Control."];
    foreach (ifc_containers() as $c) {
        $h = htmlspecialchars($c, ENT_QUOTES);
        $out[] = ['level' => 'warn', 'id' => 'container', 'name' => $c, 'msg' => "The <b>$h</b> Docker container is also controlling the fans, so the two will fight over them."];
    }
    return $out;
}

/** Running containers that also control the fans (e.g. Dell-iDRAC-Fan-Controller). */
function ifc_containers(): array
{
    if (!IfcIpmi::find('docker') || !file_exists('/var/run/docker.sock')) return [];
    $out = (string)@shell_exec("docker ps --format '{{.Names}}\t{{.Image}}' 2>/dev/null");
    $names = [];
    foreach (array_filter(explode("\n", $out)) as $l) {
        [$name, $img] = array_pad(explode("\t", $l), 2, '');
        if (preg_match('/idrac.?fan|fan.?control/i', "$name $img")) $names[] = $name;
    }
    return $names;
}

/** Stop a container and take it out of Unraid's autostart list. */
function ifc_retire_container(string $name): string
{
    if (!in_array($name, ifc_containers(), true)) return "$name is not running";
    exec('docker stop ' . escapeshellarg($name) . ' 2>&1', $o, $rc);
    $auto = '/var/lib/docker/unraid-autostart';
    if (file_exists($auto)) {
        $lines = file($auto, FILE_IGNORE_NEW_LINES);
        $keep = array_filter($lines, fn($l) => strtok(trim($l), ' ') !== $name);
        if (count($keep) !== count($lines)) file_put_contents($auto, $keep ? implode("\n", $keep) . "\n" : '');
    }
    ifc_log("Stopped the $name container and turned off its autostart", true);
    return $rc === 0 ? "Stopped $name and turned off its autostart" : "Could not stop $name: " . implode(' ', $o);
}
