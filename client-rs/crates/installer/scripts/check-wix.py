#!/usr/bin/env python3
"""Static checks of wix/main.wxs for machines without the WiX Toolset (CI on Linux, Docker).

Not a replacement for candle/light: it proves the XML is well formed and that the references
inside our own file resolve (dialogs, custom actions, exports of the DLL, referenced files).
Run from client-rs/:  python3 crates/installer/scripts/check-wix.py
"""
import re
import sys
import xml.etree.ElementTree as ET
from collections import Counter
from pathlib import Path

HERE = Path(__file__).resolve().parent
WXS = HERE.parent / "wix" / "main.wxs"
CA_RS = HERE.parent / "src" / "ca.rs"
NS = {"w": "http://schemas.microsoft.com/wix/2006/wi"}
W = "{http://schemas.microsoft.com/wix/2006/wi}"

# Dialogs / custom actions that come from WixUIExtension / WixUtilExtension (not in our file).
STOCK_DIALOGS = {
    "WelcomeDlg", "VerifyReadyDlg", "MaintenanceWelcomeDlg", "MaintenanceTypeDlg", "CancelDlg",
    "ExitDialog", "ProgressDlg", "ResumeDlg", "FatalError", "UserExit", "ErrorDlg",
}
STOCK_BINARIES = {"WixCA", "WixUI_Bmp_Banner"}
errors = []


def err(msg):
    errors.append(msg)


def tag(e):
    return e.tag.replace(W, "")


tree = ET.parse(WXS)  # raises on malformed XML
root = tree.getroot()
all_el = list(root.iter())

# 1. Unique ids per element kind
for kind in ("Component", "File", "Property", "CustomAction", "Binary", "Dialog", "Feature"):
    ids = [e.get("Id") for e in all_el if tag(e) == kind and e.get("Id")]
    for i, n in Counter(ids).items():
        if n > 1:
            err(f"duplicate {kind} Id {i}")

dialogs = {e.get("Id"): e for e in all_el if tag(e) == "Dialog"}
actions = {e.get("Id") for e in all_el if tag(e) == "CustomAction"}
binaries = {e.get("Id") for e in all_el if tag(e) == "Binary"} | STOCK_BINARIES
properties = {e.get("Id") for e in all_el if tag(e) == "Property"}
components = {e.get("Id") for e in all_el if tag(e) == "Component"}

# 2. Controls: unique per dialog, bitmaps exist, edit properties are declared or known
for did, d in dialogs.items():
    cids = [c.get("Id") for c in d if tag(c) == "Control"]
    for i, n in Counter(cids).items():
        if n > 1:
            err(f"dialog {did}: duplicate control {i}")
    for c in d:
        if tag(c) != "Control":
            continue
        if c.get("Type") == "Bitmap" and c.get("Text") not in binaries:
            err(f"dialog {did}/{c.get('Id')}: unknown bitmap {c.get('Text')}")
        if c.get("Type") == "Edit" and c.get("Property") not in properties:
            err(f"dialog {did}/{c.get('Id')}: Edit property {c.get('Property')} is not declared")
    defaults = [c for c in d if tag(c) == "Control" and c.get("Default") == "yes"]
    cancels = [c for c in d if tag(c) == "Control" and c.get("Cancel") == "yes"]
    if len(defaults) != 1 or len(cancels) != 1:
        err(f"dialog {did}: needs exactly one Default and one Cancel button")

# 3. Dialog references from Publish and Show
known_dialogs = set(dialogs) | STOCK_DIALOGS
for e in all_el:
    t = tag(e)
    if t == "Publish":
        if e.get("Dialog") and e.get("Dialog") not in known_dialogs:
            err(f"Publish refers to unknown dialog {e.get('Dialog')}")
        if e.get("Event") in ("NewDialog", "SpawnDialog") and e.get("Value") not in known_dialogs:
            err(f"{e.get('Event')} to unknown dialog {e.get('Value')}")
        if e.get("Event") == "DoAction" and e.get("Value") not in actions:
            err(f"DoAction of unknown custom action {e.get('Value')}")
    if t == "Show" and e.get("Dialog") not in known_dialogs:
        err(f"Show of unknown dialog {e.get('Dialog')}")
    if t == "DialogRef" and e.get("Id") not in STOCK_DIALOGS:
        err(f"DialogRef {e.get('Id')} is not in the known WixUIExtension list (update the checker)")

# Publish inside our own dialogs: Control buttons exist for the ones aimed at our dialogs
for e in all_el:
    if tag(e) == "Publish" and e.get("Dialog") in dialogs:
        ctrls = {c.get("Id") for c in dialogs[e.get("Dialog")] if tag(c) == "Control"}
        if e.get("Control") not in ctrls:
            err(f"Publish on {e.get('Dialog')}: unknown control {e.get('Control')}")

# 4. Custom actions: binary, DLL exports, sequence references
exports = set(re.findall(r'extern "system" fn (\w+)\(', CA_RS.read_text(encoding="utf-8")))
for e in all_el:
    if tag(e) != "CustomAction":
        continue
    bk = e.get("BinaryKey")
    if bk and bk not in binaries:
        err(f"CustomAction {e.get('Id')}: unknown BinaryKey {bk}")
    if bk == "WytCA" and e.get("DllEntry") not in exports:
        err(f"CustomAction {e.get('Id')}: DllEntry {e.get('DllEntry')} is not exported by ca.rs")
for e in all_el:
    if tag(e) == "Custom" and e.get("Action") not in actions:
        err(f"Custom refers to unknown action {e.get('Action')}")

# 5. Files and components
for e in all_el:
    if tag(e) == "ComponentRef" and e.get("Id") not in components:
        err(f"ComponentRef to unknown component {e.get('Id')}")

# 6. Every secret property is hidden in the log
hidden = next((e.text for e in all_el if tag(e) == "Property" and e.get("Id") == "MsiHiddenProperties"), "")
for p in ("ENROLL_TOKEN", "UNINSTALL_CODE", "WytEnroll", "WytAuthorizeUninstall"):
    if p not in (hidden or ""):
        err(f"{p} is missing from MsiHiddenProperties")

# 7. Edit controls bound to secrets must not be echoed as text anywhere
for e in all_el:
    if tag(e) == "Control" and e.get("Type") == "Text":
        text = e.get("Text") or ""
        if "[ENROLL_TOKEN]" in text or "[UNINSTALL_CODE]" in text:
            err(f"control {e.get('Id')} would display a secret")

# 8. The build script loads the extensions the file needs
build = (HERE / "build-msi.ps1").read_text(encoding="utf-8")
for ext in ("WixUtilExtension", "WixUIExtension"):
    if build.count(ext) < 2:
        err(f"build-msi.ps1 must pass {ext} to candle (-C) and light (-L)")

if errors:
    print("\n".join("FAIL: " + m for m in errors))
    sys.exit(1)
print(f"OK: {WXS.name}: {len(dialogs)} dialogs, {len(actions)} custom actions, "
      f"{len(exports)} DLL exports, all references resolve")
