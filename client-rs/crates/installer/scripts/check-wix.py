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
    "FilesInUse", "MsiRMFilesInUse", "PrepareDlg",
}
# What the stock sets reference themselves (WixUI_Minimal.wxs, WixUI_InstallDir.wxs, WiX 3.14);
# a custom <UI> must repeat it, WixUI_Common does not.
REQUIRED_DIALOG_REFS = {
    "ErrorDlg", "FatalError", "FilesInUse", "MsiRMFilesInUse", "PrepareDlg", "ProgressDlg",
    "ResumeDlg", "UserExit",
}
# Controls of the stock dialogs that our Publish rows attach to (from the WiX 3.14 sources).
STOCK_CONTROLS = {
    "WelcomeDlg": {"Next", "Back", "Cancel"},
    "VerifyReadyDlg": {"Install", "Back", "Cancel"},
    "MaintenanceWelcomeDlg": {"Next", "Cancel"},
    "MaintenanceTypeDlg": {"RepairButton", "RemoveButton", "ChangeButton", "Back", "Cancel"},
    "ExitDialog": {"Finish", "Back", "Cancel"},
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
if any(tag(e) == "Property" and e.get("Id") == "MsiHiddenProperties" for e in all_el):
    err("a literal MsiHiddenProperties property is rejected by WiX 3 (CNDL0070): use Hidden='yes'")
hidden = {e.get("Id") for e in all_el if tag(e) == "Property" and e.get("Hidden") == "yes"}
for p in ("ENROLL_TOKEN", "UNINSTALL_CODE"):
    if p not in hidden:
        err(f"{p} must be declared as a Property with Hidden='yes'")

# 6b. No secret in the data of a deferred action. Windows Installer logs CustomActionData in clear
# text even when the source property is hidden (real run, MI-6), so the secrets may only be read
# by IMMEDIATE actions with MsiGetProperty. Nothing in the file may copy them into another
# property or value: a CustomAction Value, a Property value, a registry or file value.
SECRET_REF = re.compile(r"\[(?:ENROLL_TOKEN|UNINSTALL_CODE)\]")
for e in all_el:
    for k, v in e.attrib.items():
        if SECRET_REF.search(v or ""):
            err(f"{tag(e)} {e.get('Id') or ''}: attribute {k} contains {SECRET_REF.search(v).group(0)} (a secret must not be copied into another property or into deferred action data)")
    if e.text and SECRET_REF.search(e.text):
        err(f"{tag(e)} {e.get('Id') or ''}: text contains {SECRET_REF.search(e.text).group(0)}")
SECRET_CONSUMERS = {"WytEnroll", "WytAuthorizeUninstall"}
for e in all_el:
    if tag(e) != "CustomAction":
        continue
    if e.get("Id") in SECRET_CONSUMERS and e.get("Execute", "immediate") != "immediate":
        err(f"CustomAction {e.get('Id')} reads a secret and must be immediate (a deferred action gets CustomActionData, which is logged in clear text)")
    # A Property-type action named like a deferred action sets that action's CustomActionData.
    target = next((c for c in all_el if tag(c) == "CustomAction" and c.get("Id") == e.get("Property")), None)
    if target is not None and target.get("Execute", "immediate") != "immediate":
        if re.search(r"ENROLL_TOKEN|UNINSTALL_CODE", e.get("Value") or ""):
            err(f"CustomAction {e.get('Id')} fills the data of a deferred action with a secret")
for e in all_el:
    if tag(e) == "Property" and e.get("Id") in ("WytEnroll", "WytAuthorizeUninstall"):
        err(f"Property {e.get('Id')}: the secret actions are immediate and take no CustomActionData")
for e in all_el:  # the deferred / rollback actions must not read secrets either
    if tag(e) == "CustomAction" and e.get("Execute") in ("deferred", "rollback", "commit") and e.get("Id") in SECRET_CONSUMERS:
        err(f"{e.get('Id')} must not be deferred")

# 7. Edit controls bound to secrets must not be echoed as text anywhere
for e in all_el:
    if tag(e) == "Control" and e.get("Type") == "Text":
        text = e.get("Text") or ""
        if "[ENROLL_TOKEN]" in text or "[UNINSTALL_CODE]" in text:
            err(f"control {e.get('Id')} would display a secret")

# 8. The build script calls candle and light directly and loads the extensions the file needs
build = (HERE / "build-msi.ps1").read_text(encoding="utf-8")
for ext in ("WixUtilExtension.dll", "WixUIExtension.dll"):
    if build.count(ext) != 1:
        err(f"build-msi.ps1 must name {ext} exactly once (one list, passed to candle and light)")
for needle in ("candle.exe", "light.exe", "-arch", "-dVersion=", "-dBin=", "-dBranding=", "-cultures:en-us"):
    if needle not in build:
        err(f"build-msi.ps1 does not use {needle}")
if re.search(r"cargo\s+wix|'wix'", build):
    err("build-msi.ps1 still calls cargo-wix")
if len(re.findall(r"foreach \(\$e in \$extensions\)", build)) != 2:
    err("build-msi.ps1 must add the extension list to candle and to light, once each")

# 9. Things candle and light reject on a first build (WiX 3 error classes)
WIX_ID = re.compile(r"^[A-Za-z_][A-Za-z0-9_.]*$")
GUID = re.compile(r"^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$")
ID_KINDS = {"Property", "Component", "File", "Directory", "CustomAction", "Binary", "Feature", "Dialog",
            "Control", "ServiceInstall", "ServiceControl", "DirectorySearch", "FileSearch", "TextStyle"}
for e in all_el:
    if tag(e) in ID_KINDS and e.get("Id") and e.get("Id") != "*":
        i = e.get("Id")
        if not WIX_ID.match(i):
            err(f"{tag(e)} Id '{i}' has characters WiX refuses (CNDL0014)")
        if len(i) > 72:
            err(f"{tag(e)} Id '{i}' is longer than 72 characters")
        if tag(e) == "Property" and i != i.upper() and e.get("Secure") == "yes":
            err(f"public Property {i} must be upper case")
for e in all_el:
    if tag(e) == "Product" and not GUID.match(e.get("UpgradeCode", "")):
        err("Product UpgradeCode is not a GUID")
    if tag(e) == "Component" and e.get("Guid") not in ("*",) and not GUID.match(e.get("Guid", "")):
        err(f"Component {e.get('Id')}: Guid must be * or a GUID")
    if tag(e) == "Publish" and not (e.get("Event") or e.get("Property")):
        err("Publish without Event or Property")

# Preprocessor variables: every $(var.X) must be defined by build-msi.ps1 (CNDL0150)
text = WXS.read_text(encoding="windows-1252")
used = set(re.findall(r"\$\(var\.(\w+)\)", text))
for v in used:
    if f"-d{v}=" not in build:
        err(f"main.wxs uses $(var.{v}) but build-msi.ps1 does not pass -d{v}=")
if any(ord(ch) > 127 for ch in text):
    err("main.wxs has non-ASCII characters (the file is declared windows-1252)")

# Extension namespaces: util: elements need the declared namespace and WixUtilExtension
UTIL_NS = "http://schemas.microsoft.com/wix/UtilExtension"
if UTIL_NS not in text:
    err("xmlns:util is not declared")
if any(e.tag.startswith("{" + UTIL_NS + "}") for e in all_el) and "WixUtilExtension.dll" not in build:
    err("util: elements need -ext WixUtilExtension")
for e in all_el:  # WiX 3 has no other namespaces than wi and util here
    ns = e.tag[1:].split("}")[0] if e.tag.startswith("{") else ""
    if ns not in (NS["w"], UTIL_NS):
        err(f"element {e.tag} is in an unexpected namespace")

# A custom WixUI set must supply what the stock sets (WixUI_Minimal, WixUI_InstallDir) supply
# themselves; WixUI_Common holds only bitmaps and UI texts.
ui = next((e for e in all_el if tag(e) == "UI" and e.get("Id")), None)
if ui is None:
    err("no <UI Id=...> element")
else:
    refs = {e.get("Id") for e in ui.iter() if tag(e) == "DialogRef"}
    for needed in sorted(REQUIRED_DIALOG_REFS):
        if needed not in refs:
            err(f"UI is missing <DialogRef Id='{needed}'/> (light: unresolved reference; ICE20)")
    used_stock = set()
    for e in all_el:
        if tag(e) == "Publish":
            for v in (e.get("Dialog"), e.get("Value") if e.get("Event") in ("NewDialog", "SpawnDialog") else None):
                if v in STOCK_DIALOGS:
                    used_stock.add(v)
        if tag(e) == "Show" and e.get("Dialog") in STOCK_DIALOGS:
            used_stock.add(e.get("Dialog"))
    for d in sorted(used_stock - refs):
        err(f"stock dialog {d} is used but not referenced with <DialogRef/>")
    styles = {e.get("Id") for e in ui.iter() if tag(e) == "TextStyle"}
    for e in all_el:
        for m in re.findall(r"\{\\(\w+)\}", e.get("Text") or ""):
            if m not in styles:
                err(f"control text uses font {m} but the UI has no <TextStyle Id='{m}'/>")
    prop = {e.get("Id"): e.get("Value") for e in ui.iter() if tag(e) == "Property"}
    if prop.get("DefaultUIFont") not in styles:
        err("UI needs <Property Id='DefaultUIFont' Value=...> naming a TextStyle")
    if not any(tag(e) == "Publish" and e.get("Dialog") == "ExitDialog" and e.get("Control") == "Finish"
               and e.get("Event") == "EndDialog" for e in ui.iter()):
        err("ExitDialog/Finish never ends the dialog (stock sets publish EndDialog Return, Order 999)")
    if "ARPNOMODIFY" in {e.get("Id") for e in all_el if tag(e) == "Property"} and not any(
            tag(e) == "Publish" and e.get("Dialog") == "MaintenanceTypeDlg" and e.get("Control") == "RepairButton"
            for e in ui.iter()):
        err("MaintenanceTypeDlg/RepairButton has no Publish")
    # Publish on controls of stock dialogs: the control must exist in the stock dialog
    for e in ui.iter():
        if tag(e) == "Publish" and e.get("Dialog") in STOCK_CONTROLS:
            if e.get("Control") not in STOCK_CONTROLS[e.get("Dialog")]:
                err(f"Publish on stock dialog {e.get('Dialog')}: it has no control {e.get('Control')}")

# Sequence tables: every Custom/Show has a position, deferred actions sit between
# InstallInitialize and InstallFinalize, and nothing is anchored on an action that is not there.
STD_ACTIONS = {"InstallInitialize", "InstallFinalize", "InstallFiles", "ProgressDlg", "InstallExecute"}
for e in all_el:
    if tag(e) in ("Custom", "Show"):
        pos = e.get("Before") or e.get("After") or e.get("Sequence") or e.get("OnExit")
        if not pos:
            err(f"{tag(e)} {e.get('Action') or e.get('Dialog')} has no Before/After/Sequence/OnExit")
        anchor = e.get("Before") or e.get("After")
        if anchor and anchor not in (STD_ACTIONS | actions | known_dialogs):
            err(f"{tag(e)} anchored on unknown action {anchor}")
# Deferred, rollback and commit actions must sit between InstallInitialize and InstallFinalize:
# the chain of actions anchored (After) on InstallInitialize or InstallFiles, directly or through
# each other (WytUndoEnroll is After WytEnroll, which is After InstallInitialize).
chain = {"InstallInitialize", "InstallFiles"}
grew = True
while grew:
    grew = False
    for c in all_el:
        if tag(c) == "Custom" and c.get("After") in chain and c.get("Action") not in chain:
            chain.add(c.get("Action"))
            grew = True
for e in all_el:
    if tag(e) == "CustomAction" and e.get("Execute") in ("deferred", "rollback", "commit"):
        users = [c for c in all_el if tag(c) == "Custom" and c.get("Action") == e.get("Id")]
        if not users or any(c.get("After") not in chain for c in users):
            err(f"{e.get('Execute')} action {e.get('Id')} must be scheduled after InstallInitialize/InstallFiles")
# The rollback of the enrollment must exist and be scheduled right after the immediate WytEnroll.
if not any(tag(c) == "Custom" and c.get("Action") == "WytUndoEnroll" and c.get("After") == "WytEnroll" for c in all_el):
    err("WytUndoEnroll must be scheduled After WytEnroll")

if errors:
    print("\n".join("FAIL: " + m for m in errors))
    sys.exit(1)
print(f"OK: {WXS.name}: {len(dialogs)} dialogs, {len(actions)} custom actions, "
      f"{len(exports)} DLL exports, all references resolve")
