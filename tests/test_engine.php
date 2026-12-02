<?php
/* Tests for the fan-control engine.  Run: php tests/test_engine.php */
$tmp = sys_get_temp_dir() . '/ifctest' . getmypid();
putenv("IFC_BOOT=$tmp/boot"); putenv("IFC_RAM=$tmp/ram"); putenv("IFC_LOGFILE=$tmp/log"); putenv("IFC_PIDFILE=$tmp/pid");
require __DIR__ . '/../src/usr/local/emhttp/plugins/idrac-fan-curves/include/lib.php';

$fails = 0; $n = 0;
function check($name, $cond) { global $fails, $n; $n++; if (!$cond) { $fails++; echo "FAIL $name\n"; } }

class FakeIpmi {
    public array $calls = [];
    public function __construct(public array $temps = [], public $reader = null) {}
    public function read($gpu = false) { return $this->reader ? ($this->reader)() : ifc_readings([array_shift($this->temps)], 22, 30); }
    public function setAuto() { $this->calls[] = 'auto'; }
    public function setManual() { $this->calls[] = 'manual'; }
    public function setSpeed($p) { $this->calls[] = $p; }
    public function setPcieCooling($on) { $this->calls[] = 'pcie=' . ($on ? 'True' : 'False'); }
}
function settings(array $over = []) {
    [$s, $e] = ifc_validate(array_merge(['curves' => [['sensor' => 'cpu', 'points' => [[40, 10], [80, 90]]]]], $over));
    if ($e) throw new Exception(json_encode($e));
    foreach ($s['curves'] as &$c) if ($c['sensor'] !== 'cpu' && !isset($over['curves'])) $c['enabled'] = false;
    return $s;
}
function run(array $temps, array $over = []) {
    $s = settings($over);
    $ipmi = new FakeIpmi($temps);
    $c = new IfcController($ipmi, new IfcCalibration(null));
    $out = [];
    foreach ($temps as $_) { $c->cycle($s); $out[] = $c->state['applied_pct']; }
    return [$out, $ipmi->calls];
}

// parsing
$sdr = "Inlet Temp       | 04h | ok  |  7.1 | 23 degrees C\nExhaust Temp     | 01h | ok  |  7.1 | 31 degrees C\nTemp             | 0Eh | ok  |  3.1 | 48 degrees C\nTemp             | 0Fh | ok  |  3.2 | 52 degrees C\n";
$r = ifc_readings_from_rows(ifc_parse_sdr($sdr), []);
check('parse sdr', $r['cpus'] === [48.0, 52.0] && $r['inlet'] == 23 && $r['exhaust'] == 31);
$fans = "Fan1 RPM         | 30h | ok  |  7.1 | 3720 RPM\nFan2 RPM         | 31h | ok  |  7.1 | 3600 RPM\nFan7 RPM         | 36h | ns  |  7.1 | No Reading\n";
$f = []; foreach (ifc_parse_sdr($fans) as [$nm, , $v]) $f[] = [$nm, $v];
check('parse fans', ifc_readings_from_rows([], $f)['fans'] === ['Fan1' => 3720, 'Fan2' => 3600]);
$fi = "1,System Board Inlet Temp,Temperature,19.00,C,'OK'\n2,System Board Exhaust Temp,Temperature,33.00,C,'OK'\n14,Processor 2 Temp,Temperature,51.00,C,'OK'\n13,Processor 1 Temp,Temperature,38.00,C,'OK'\n20,System Board Fan1 RPM,Fan,6480.00,RPM,'OK'\n21,System Board Fan2 RPM,Fan,N/A,RPM,N/A\n";
$t = $fn = []; foreach (ifc_parse_freeipmi($fi) as [, $nm, $ty, $v]) { if ($ty === 'Fan') $fn[] = [$nm, $v]; else $t[] = [$nm, '', $v]; }
$r = ifc_readings_from_rows($t, $fn);
check('parse freeipmi', $r['cpus'] === [38.0, 51.0] && $r['inlet'] == 19 && $r['exhaust'] == 33 && $r['fans'] === ['Fan1' => 6480]);
$fi2 = "5,Temp,Temperature,40.00,C,'OK'\n6,Temp,Temperature,47.00,C,'OK'\n7,Inlet Temp,Temperature,20.00,C,'OK'\n";
$t = []; foreach (ifc_parse_freeipmi($fi2) as [, $nm, , $v]) $t[] = [$nm, '', $v];
check('parse freeipmi plain names', ifc_readings_from_rows($t, [])['cpus'] === [40.0, 47.0]);

// curves
$pts = [[40, 10], [60, 30], [80, 100]];
check('interpolate', ifc_interpolate($pts, 20) == 10 && ifc_interpolate($pts, 50) == 20 && ifc_interpolate($pts, 70) == 65 && ifc_interpolate($pts, 95) == 100);
$s = settings(['curves' => [['sensor' => 'cpu', 'points' => [[40, 10], [60, 30]]], ['sensor' => 'inlet', 'points' => [[20, 10], [30, 50]]],
                            ['sensor' => 'exhaust', 'enabled' => false, 'points' => [[0, 0]]], ['sensor' => 'gpu', 'enabled' => false, 'points' => [[0, 0]]]]]);
[$p, $who] = ifc_curve_target($s, ifc_readings([50], 28));
check('highest curve wins', $who === 'inlet' && round($p) == 42);

// control loop
[$o] = run([70, 50, 50, 50], ['smoothing_s' => 0, 'ramp_up_pct' => 100, 'ramp_down_pct' => 5, 'deadband_pct' => 0, 'hold_down_s' => 0]);
check('ramp down', $o === [70, 65, 60, 55]);
[$o] = run([50, 70, 70], ['smoothing_s' => 0, 'ramp_up_pct' => 8, 'deadband_pct' => 0]);
check('ramp up', $o === [30, 38, 46]);
[$o] = run([60, 59, 57], ['smoothing_s' => 0, 'deadband_pct' => 3, 'ramp_down_pct' => 2, 'hold_down_s' => 0]);
check('deadband + min step', $o === [50, 50, 47]);
// hold before slowing down: drops wait for the hold time, rises are immediate
[$o] = run(array_merge([60], array_fill(0, 40, 50)), ['smoothing_s' => 0, 'hold_down_s' => 300, 'interval_s' => 10, 'ramp_down_pct' => 50, 'deadband_pct' => 0]);
check('hold before slowing', $o[1] === 50 && $o[29] === 50 && $o[30] === 30);
// load that comes and goes (the hunting seen on an R730xd): a steady speed, not a sawtooth
$saw = []; for ($i = 0; $i < 120; $i++) $saw[] = 46 + 6 * sin($i / 3) + (($i * 7) % 5);
[$o] = run($saw, ['interval_s' => 10]);
[$old] = run($saw, ['interval_s' => 10, 'hold_down_s' => 0]);
$changes = fn($a) => count(array_filter(array_map(null, array_slice($a, 1), array_slice($a, 0, -1)), fn($p) => $p[0] !== $p[1]));
check('hunting damped', $changes(array_slice($o, 30)) <= 2 && $changes(array_slice($o, 30)) < $changes(array_slice($old, 30)));

[$o] = run(array_merge(array_fill(0, 5, 50), [60], array_fill(0, 3, 50)));
check('short spike ignored', array_unique($o) === [30]);
[$o] = run(array_merge(array_fill(0, 3, 50), array_fill(0, 30, 70)));
check('sustained heat ramps', $o[0] === 30 && end($o) >= 65);
[$o, $calls] = run([60, 85, 75, 70], ['smoothing_s' => 0, 'failsafe_c' => 82, 'failsafe_release_c' => 72]);
check('failsafe', $o === [50, null, null, 70] && in_array('auto', $calls, true));
[$o, $calls] = run([60, 60], ['mode' => 'fixed', 'fixed_pct' => 25]);
check('fixed mode', $o === [25, 25] && array_slice($calls, 0, 3) === ['pcie=False', 'manual', 25]);

// user change jumps straight to the new target
$s = settings(['smoothing_s' => 120, 'ramp_down_pct' => 2, 'deadband_pct' => 3]);
$c = new IfcController(new FakeIpmi(array_merge(array_fill(0, 5, 70), array_fill(0, 10, 50))), new IfcCalibration(null));
for ($i = 0; $i < 5; $i++) $c->cycle($s);
$a = $c->state['applied_pct'];
$c->cycle($s);
$b = $c->state['applied_pct'];
$s['curves'][0]['points'] = [[40, 10], [80, 50]];
$c->jump = true;
$c->cycle($s);
$j = $c->state['applied_pct'];
$c->cycle($s);
check('user change jumps', $a === 70 && $b >= 68 && $j === 20 && $c->state['applied_pct'] === 20);

// calibration estimate
$cal = new IfcCalibration("$tmp/data/cal.json");
[$p, $l] = $cal->estimate(7500);
check('cal fallback', !$l && $p == 50);
$cal->setMeasured([10 => 2400, 20 => 3600, 50 => 7200, 100 => 13200]);
check('cal estimate', $cal->estimate(3000) == [15.0, true] && round($cal->estimate(10200)[0]) == 75 && $cal->estimate(20000)[0] == 100);
check('cal persisted', (new IfcCalibration("$tmp/data/cal.json"))->estimate(3000)[0] == 15);

// auto mode shows estimate
$c = new IfcController(new FakeIpmi([], fn() => ifc_readings([50], 22, 30, null, ['Fan1' => 4800, 'Fan2' => 0])), new IfcCalibration(null));
$c->cal->points = [10 => 2400, 50 => 7200];
$c->cycle(settings(['mode' => 'auto']));
check('auto estimate', $c->state['applied_pct'] === null && $c->state['est_pct'] === 30 && $c->state['est_learned']);

// calibration steps
$pct = 0;
$ip = new class([], null) extends FakeIpmi { public $pct = 0; public function setSpeed($p) { $this->pct = $p; } };
$ip->reader = fn() => ifc_readings([50], null, null, null, ['Fan1' => 1800 + $ip->pct * 120]);
$c = new IfcController($ip, new IfcCalibration("$tmp/data/c2.json"));
$c->calSettleS = 0.02; $c->calPollS = 0.01;
$c->calibrate(settings());
$info = $c->cal->info();
check('calibrate', $info['measured_at'] && ((array)$info['points'])[100] == 13800 && count((array)$info['points']) == 10 && $c->state['calibrating'] === null);

// validation
[$v, $e] = ifc_validate(['interval_s' => 1]);
check('validation error', $e && $e[0]['loc'][1] === 'interval_s');
[$v] = ifc_validate(['custom_curves' => [[150, -5]]]);
check('custom slots', $v['custom_curves'] === [[100.0, 0.0], null]);
check('defaults valid', !ifc_validate(ifc_defaults())[1] && count(ifc_defaults()['curves']) === 4);
[$v] = ifc_validate(['curves' => [['sensor' => 'cpu', 'points' => [[60, 50], [40, 10]]]]]);
check('curves sorted + all sensors kept', $v['curves'][0]['points'][0] == [40.0, 10.0] && count($v['curves']) === 4 && $v['curves'][1]['sensor'] === 'inlet');
[$saved, $e] = ifc_update(['mode' => 'fixed', 'fixed_pct' => 33]);
check('update saves + pokes', !$e && ifc_settings()['fixed_pct'] === 33 && file_exists(IFC_POKE));
[$saved, $e] = ifc_update(['fixed_pct' => 300]);
check('update rejects bad', $saved === null && ifc_settings()['fixed_pct'] === 33);

// history
$h = new IfcHistory("$tmp/ram", 30);
$now = time();
for ($i = 0; $i < 7200; $i += 10) $h->add(['ts' => $now - 7200 + $i, 'cpu' => 50 + ($i % 20 == 0), 'pct' => 30, 'rpm' => 5000]);
$q = $h->query(3600, 60);
check('history 1h', $q['bucket_s'] === 60 && count($q['points']) >= 59 && count($q['points']) <= 61 && $q['points'][0]['pct'] == 30 && $q['points'][0]['cpu'] >= 50 && $q['points'][0]['cpu'] <= 51);
$q = $h->query(604800);
check('history 7d from 5-min averages', count($q['points']) >= 4 && $q['points'][0]['cpu_max'] == 51);
$h->persist("$tmp/data", true);
check('history persisted', file_exists("$tmp/data/raw.csv") && file_exists("$tmp/data/agg.csv"));
$h2 = new IfcHistory("$tmp/ram2", 30);
$h2->add(['ts' => $now + 5, 'cpu' => 60, 'pct' => 40]);          // collected after boot, before the array started
$h2->restore("$tmp/data");
$q = $h2->query(3600);
check('history restored + merged', count($q['points']) > 50 && end($q['points'])['cpu'] == 60);
$h2->restore("$tmp/data");                                        // only once
check('history restored once', count(file("$tmp/ram2/raw.csv")) === count(file("$tmp/data/raw.csv")) + 1);

// hardware detection
@mkdir("$tmp/dmi", 0755, true);
putenv("IFC_DMI=$tmp/dmi");
$hw = function ($vendor, $model) use ($tmp) { file_put_contents("$tmp/dmi/sys_vendor", $vendor); file_put_contents("$tmp/dmi/product_name", $model); return ifc_hardware(); };
check('R730xd supported', $hw('Dell Inc.', 'PowerEdge R730xd') == ['vendor' => 'Dell Inc.', 'model' => 'PowerEdge R730xd', 'generation' => 13, 'status' => 'supported']);
check('XC730xd supported', $hw('Dell Inc.', 'Dell XC730xd-12')['status'] === 'supported' && $hw('Dell Inc.', 'XC730xd-12')['generation'] === 13);
check('XC6320 + XC640', $hw('Dell Inc.', 'XC6320-6')['generation'] === 13 && $hw('Dell Inc.', 'Dell XC640-10')['status'] === 'idrac9');
check('R620 supported', $hw('Dell Inc.', 'PowerEdge R620')['status'] === 'supported');
check('R710 untested', $hw('Dell Inc.', 'PowerEdge R710')['status'] === 'untested');
check('R740 idrac9', $hw('Dell Inc.', 'PowerEdge R740')['status'] === 'idrac9' && $hw('Dell Inc.', 'PowerEdge R7525')['generation'] === 15);
check('blade', $hw('Dell Inc.', 'PowerEdge M630')['status'] === 'blade' && $hw('Dell Inc.', 'PowerEdge FC630')['status'] === 'blade');
check('not dell', $hw('Supermicro', 'X11SSL')['status'] === 'not-dell');
$c = array_column(ifc_checks(), 'id');
check('check shows hardware problem', in_array('hw', $c, true));
$hw('Dell Inc.', 'PowerEdge <b>R730</b>');
check('model name escaped in warning', !str_contains(implode('', array_column(ifc_checks(), 'msg')), '<b>R730</b>'));
putenv('IFC_DMI');

// GPU option on without nvidia-smi -> warning; off -> no warning
putenv('IFC_SIM'); putenv("IFC_BIN=$tmp/nobin");
ifc_update(['read_gpu' => true]);
check('nvidia warning when GPU on', in_array('nogpu', array_column(ifc_checks(), 'id'), true));
ifc_update(['read_gpu' => false]);
check('no nvidia warning when GPU off', !in_array('nogpu', array_column(ifc_checks(), 'id'), true));
putenv('IFC_BIN');

exec('rm -rf ' . escapeshellarg($tmp));
echo ($fails ? "$fails of $n FAILED\n" : "$n passed\n");
exit($fails ? 1 : 0);
