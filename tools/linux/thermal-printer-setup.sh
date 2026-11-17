#!/usr/bin/env bash
# Ubuntu / Linux setup for printing straight from Chrome to a USB thermal receipt printer (#383, docs/PRINTERS.md).
#
# WebUSB needs the logged-in user to own the printer's USB node. This installs a udev rule that gives the user at the
# seat (TAG+="uaccess") access to every USB device that has a printer-class interface (class 07, subclass 01), and
# reloads udev. Run it once as root:
#
#   sudo bash tools/linux/thermal-printer-setup.sh                 install the rule, reload udev
#   sudo bash tools/linux/thermal-printer-setup.sh --cups usb://YICHIP/POS58%20Printer?serial=...
#                                                                  also add a raw CUPS queue "Radiance-Thermal" for that URI
#                                                                  (find it with: lpinfo -v) -- only if you also want the
#                                                                  printer to take jobs from other programs
#   sudo bash tools/linux/thermal-printer-setup.sh --cups URI --name MyPrinter
#   sudo bash tools/linux/thermal-printer-setup.sh --remove        take the rule (and the queue named by --cups/--name) away
#
# Safe to run again: it changes nothing that is already as wanted, and says what it did. Unplug and plug the printer
# once afterwards (or run this script, which asks udev to re-apply the rule to the devices that are plugged in).
set -euo pipefail

RULE=/etc/udev/rules.d/70-radiance-thermal-printer.rules
NAME=Radiance-Thermal
URI=""
REMOVE=0

while [ $# -gt 0 ]; do
    case "$1" in
        --cups) URI="${2:-}"; [ -n "$URI" ] || { echo "--cups needs a usb:// URI (lpinfo -v lists them)" >&2; exit 2; }; shift 2 ;;
        --name) NAME="${2:-}"; [ -n "$NAME" ] || { echo "--name needs a queue name" >&2; exit 2; }; shift 2 ;;
        --remove) REMOVE=1; shift ;;
        -h|--help) sed -n '2,19p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "unknown option: $1 (see --help)" >&2; exit 2 ;;
    esac
done

if [ "$(id -u)" -ne 0 ]; then
    echo "This must run as root (it writes $RULE and reloads udev): sudo bash $0 $*" >&2
    exit 1
fi

# usb_id is what sets ID_USB_INTERFACES (":070102:" for a printer-class interface); asking for it here makes the rule
# independent of the order of the system's own rules. uaccess is applied at 73-seat-late, after this file (70-).
read -r -d '' WANT <<'EOF' || true
# Radiance POS (#383): the logged-in user may use USB thermal receipt printers from the browser (WebUSB).
# A device with a printer-class interface (class 07, subclass 01) gets the "uaccess" tag: access for whoever is at the seat.
SUBSYSTEM=="usb", ENV{DEVTYPE}=="usb_device", IMPORT{builtin}="usb_id"
SUBSYSTEM=="usb", ENV{DEVTYPE}=="usb_device", ENV{ID_USB_INTERFACES}=="*:0701*", TAG+="uaccess"
EOF

reload() {
    udevadm control --reload-rules
    # Only the plugged-in printers are re-checked: replaying every USB device would also touch the Bluetooth adapter,
    # keyboards and audio, and nothing there needs it.
    udevadm trigger --subsystem-match=usb --property-match='ID_USB_INTERFACES=*:0701*' --action=add
    echo "udev reloaded; plugged-in USB printers re-checked."
}

if [ "$REMOVE" -eq 1 ]; then
    if [ -e "$RULE" ]; then rm -f "$RULE"; echo "removed $RULE"; reload; else echo "no $RULE: nothing to remove"; fi
    if [ -n "$URI" ] && command -v lpadmin >/dev/null 2>&1 && lpstat -p "$NAME" >/dev/null 2>&1; then
        lpadmin -x "$NAME"; echo "removed the CUPS queue $NAME"
    fi
    exit 0
fi

if [ -e "$RULE" ] && [ "$(cat "$RULE")" = "$WANT" ]; then
    echo "$RULE is already as wanted: left alone."
else
    verb=installed; [ -e "$RULE" ] && verb=updated
    printf '%s\n' "$WANT" > "$RULE.tmp"
    chmod 644 "$RULE.tmp"
    mv "$RULE.tmp" "$RULE"
    echo "$verb $RULE"
fi
reload

if [ -n "$URI" ]; then
    if ! command -v lpadmin >/dev/null 2>&1; then
        echo "CUPS is not installed (no lpadmin): the --cups queue was not added. Chrome's WebUSB does not need it." >&2
    elif lpstat -v "$NAME" 2>/dev/null | grep -qF -- "$URI"; then
        echo "the CUPS queue $NAME already points at $URI: left alone."
    else
        lpadmin -p "$NAME" -E -v "$URI" -m raw
        echo "added the raw CUPS queue $NAME for $URI (raw: it passes bytes through, no driver)."
    fi
fi

echo
echo "Next: unplug and plug the printer once, then in POS v3 open Settings > Receipt > Direct printer > Connect by USB."
echo "If Chrome says the device is busy, close any program printing to it (a CUPS job) and try again."
