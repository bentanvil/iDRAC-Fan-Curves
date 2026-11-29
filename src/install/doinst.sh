#!/bin/sh
P=/usr/local/emhttp/plugins/idrac-fan-curves
chmod 0755 $P/scripts/idracfand $P/scripts/rc.idrac-fan-curves $P/scripts/watchdog
ln -sf $P/scripts/rc.idrac-fan-curves /etc/rc.d/rc.idrac-fan-curves

# hand the fans back to Dell auto (and save history) when the server shuts down
SD=/etc/rc.d/rc.local_shutdown
if ! grep -q rc.idrac-fan-curves $SD 2>/dev/null; then
  printf "\n[ -x /etc/rc.d/rc.idrac-fan-curves ] && /etc/rc.d/rc.idrac-fan-curves stop\n" >> $SD
fi
[ -f $SD ] && chmod u+x $SD
