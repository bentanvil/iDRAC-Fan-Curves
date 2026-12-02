# iDRAC Fan Curves

Quiet, temperature-driven fan control for **Dell PowerEdge** servers running **Unraid®**.

A native Unraid plugin (no Docker container) that sets the fan speed through the iDRAC. Draw a fan curve,
hold a fixed speed, or hand control back to Dell, from a page under **Settings → iDRAC Fan Curves** and a
**Dashboard** tile.

![iDRAC Fan Curves settings page](docs/screenshot.png)

> Not affiliated with or endorsed by Dell Technologies or Lime Technology.
> Dell, PowerEdge and iDRAC are trademarks of Dell Inc. Unraid is a registered trademark of Lime Technology, Inc.

## Features

- **Curves per sensor**: CPU (hotter of the two), inlet, exhaust and NVIDIA GPU. Switch on any mix; the fans
  run at the highest speed any switched-on curve asks for.
- **Bar-style curve editor**: drag bars or draw across them, Silent / Balanced / Cool presets,
  Quieter / Cooler nudges, Undo, a plain-English summary of the curve, and **two custom curve slots**
  (tap to load, press and hold to save).
- **Fixed speed** and **Dell auto** modes.
- **Steady fans**: temperatures are smoothed (~2 min by default), small changes are ignored and speed changes
  are rate-limited, so short CPU spikes don't rev the fans. The fans speed up as soon as it gets hotter but
  only slow down after 10 minutes of lower temperatures, so a job that runs every few minutes settles at one
  steady speed instead of winding the fans up and down. Changes you make yourself apply straight away.
- **Safety first**:
  - Failsafe hands the fans back to the iDRAC's automatic control if a CPU reaches the failsafe temperature
    (82 °C by default) or the iDRAC can't be read 3 times in a row.
  - A watchdog (cron, every minute) restarts the service if it stops or hangs, with the fans on Dell auto in
    the meantime.
  - Switching it off, removing the plugin or shutting the server down returns the fans to Dell auto.
- **History**: temperatures and fan speed for 1 hour to 30 days, kept in RAM and saved to your appdata folder.
- **Calibration**: learns fan RPM vs. fan % so the speed can be shown even while Dell auto is in control.
- Live per-fan RPM, follows the Unraid theme, works on phones and tablets.
- Optional: ignore the extra fan boost the R730 family applies for non-Dell PCIe cards.

## Supported hardware

iDRAC Fan Curves uses Dell's IPMI fan commands, which only some iDRAC versions accept.

| Server | iDRAC | Status |
|---|---|---|
| **13th generation** PowerEdge: R230, R330, R430, R530, R630, R730, **R730xd**, R830, R930, T330, T430, T630 | iDRAC 8 | **Supported.** Developed and tested on an R730xd. |
| **12th generation** PowerEdge: R320, R420, R520, R620, R720, R720xd, R820, T320, T420, T620 | iDRAC 7 | **Supported.** Same commands as 13th generation; not yet tested by the author. |
| **11th generation** PowerEdge: R410, R510, R610, R710, T410, T610 | iDRAC 6 | **Untested.** The commands exist, but some models reject the all-fans command. |
| **14th generation and later** (R640, R740, R7515, R650, ...) | iDRAC 9 | **Only with iDRAC firmware 3.30.30.30 or older.** Dell removed manual fan control in 3.34.34.34 and later. The PCIe card option doesn't work. |
| 17th generation | iDRAC 10 | Not supported (no manual fan control). |
| Blades and modular servers (M-series, FC-series, MX) | any | Not supported (the enclosure controls the fans). |

Dell **XC** appliances (XC630, XC730, XC730xd, XC6320 …) are PowerEdge hardware with the same iDRAC and follow the
same table by generation: the XC730xd is a 13th-generation R730xd, and it's what this plugin was developed on.

The page shows which server it detected and warns if it isn't a supported model. If the iDRAC refuses manual
fan control, the fans stay on Dell automatic control and the page explains why.

## Requirements

- Unraid 6.12 or later (developed on 7.x).
- A supported Dell PowerEdge (above).
- The **IPMI** plugin (by SimonFair) from the Apps tab. This plugin uses its freeipmi tools to talk to the
  iDRAC locally. Keep the IPMI plugin's own *Fan Control* switched off (the page warns you if it's on).
- Optional, only for the GPU curve: the **Nvidia Driver** plugin from the Apps tab (provides `nvidia-smi`;
  NVIDIA cards only). The page warns you if the GPU option is on without it.
- If you control the iDRAC over the network instead of locally, an iDRAC account with **Administrator** rights
  and *IPMI over LAN* enabled.
- Only run one fan controller. The page warns you if the Dell-iDRAC-Fan-Controller container (or similar) is
  running, and can stop it for you.

## Install

From the **Apps** tab, search for **iDRAC Fan Curves**.

Or **Plugins → Install Plugin** and paste:

```
https://raw.githubusercontent.com/bentanvil/idrac-fan-curves/main/idrac-fan-curves.plg
```

Then open **Settings → iDRAC Fan Curves**. It starts in **Curve** mode with a sensible CPU curve.

## How it works

- Every check (10 s by default) it reads the temperatures and fan speeds with `ipmi-sensors`, works out the
  speed, and sends Dell's IPMI raw commands with `ipmi-raw` (manual mode `0x30 0x30 0x01 0x00`, speed
  `0x30 0x30 0x02 0xff <pct>`, automatic `0x30 0x30 0x01 0x01`), and sets Dell's third-party PCIe card cooling
  response to match the PCIe option when it starts and when you change it (`0x30 0xce 0x00 0x16 0x05 0x00 0x00 0x00
  0x05 0x00 0x00|0x01 0x00 0x00`). These are the only IPMI commands it sends. The speed is re-sent every 2 minutes in case
  the iDRAC was reset.
- By default it talks to this server's own BMC (`/dev/ipmi0`), so no iDRAC network login is needed. You can
  set an iDRAC address, username and password to control it over the network instead (IPMI over LAN must be
  enabled in the iDRAC). `ipmitool` is also supported if freeipmi isn't installed.
- NVIDIA GPU temperature comes from `nvidia-smi` (Nvidia Driver plugin), only when the GPU curve or
  *Read NVIDIA GPU temperature* is on.

### Files

| What | Where |
|---|---|
| Settings | `/boot/config/plugins/idrac-fan-curves/settings.json` |
| History and calibration | History folder setting, default `/mnt/user/appdata/idrac-fan-curves` |
| Live state and history (RAM) | `/var/local/idrac-fan-curves` |
| Log (also on the page) | `/var/log/idrac-fan-curves.log` |
| Service | `/etc/rc.d/rc.idrac-fan-curves start\|stop\|restart\|status` |

## Support

Please open an issue on GitHub with your server model, iDRAC firmware version and the log from the
bottom of the settings page.

## Building

`./build.sh` runs the tests (`php tests/test_engine.php`) and writes `archive/idrac-fan-curves-<version>-x86_64-1.txz`
and `idrac-fan-curves.plg`. Versions are the date plus a two-digit suffix (`2026.11.30`, `2026.11.30.01`, ...)
so Unraid sees each release as newer.

## Licence

MIT. See [LICENSE](LICENSE).
