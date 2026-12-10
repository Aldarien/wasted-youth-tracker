// Copy buttons: <button type="button" data-copy-target="element-id" hidden>Copy</button>.
// The buttons are hidden in the HTML and shown here, so a browser without scripting shows no
// button that does nothing. data-copied and data-copy-failed carry the translated feedback.
function copyText(text, doc, nav) {
  if (nav && nav.clipboard && typeof nav.clipboard.writeText === "function") {
    return nav.clipboard.writeText(text);
  }
  // Fallback for pages without the clipboard API (plain http on a LAN): select and copy.
  return new Promise(function (resolve, reject) {
    const area = doc.createElement("textarea");
    area.value = text;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.opacity = "0";
    doc.body.appendChild(area);
    area.select();
    let ok = false;
    try {
      ok = doc.execCommand("copy");
    } catch (e) {
      ok = false;
    }
    doc.body.removeChild(area);
    ok ? resolve() : reject(new Error("copy failed"));
  });
}

function setupCopyButtons(doc, nav) {
  doc = doc || document;
  nav = nav || (typeof navigator === "undefined" ? null : navigator);
  doc.querySelectorAll("button[data-copy-target]").forEach(function (button) {
    const target = doc.getElementById(button.getAttribute("data-copy-target"));
    if (!target) {
      return;
    }
    // The label may be an icon, so it is kept as markup, not text.
    const label = button.innerHTML;
    const copied = button.getAttribute("data-copied") || "Copied";
    const failed = button.getAttribute("data-copy-failed") || "Select and copy by hand";
    button.hidden = false;
    button.addEventListener("click", function () {
      copyText(target.textContent.trim(), doc, nav).then(
        function () { button.textContent = copied; },
        function () { button.textContent = failed; }
      );
      setTimeout(function () { button.innerHTML = label; }, 2000);
    });
  });
}

if (typeof document !== "undefined") {
  setupCopyButtons();
}
