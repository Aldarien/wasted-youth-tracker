//! Reads the address bar of a browser window with UI Automation (Windows only).
//!
//! Chrome, Edge and Firefox expose the address bar as an Edit control: Chrome and Edge name it
//! "Address and search bar", Firefox's has the automation id `urlbar-input`. The text read is what
//! the address bar shows (Chrome leaves out `https://`), which is all the block lists need: host
//! and path. Anything that fails gives `None`: no address, no site rule (the title heuristic of
//! the service still supplies a host).

use std::ffi::c_void;

use windows::core::VARIANT;
use windows::Win32::Foundation::HWND;
use windows::Win32::System::Com::{
    CoCreateInstance, CoInitializeEx, CLSCTX_INPROC_SERVER, COINIT_MULTITHREADED,
};
use windows::Win32::UI::Accessibility::{
    CUIAutomation, IUIAutomation, IUIAutomationCondition, IUIAutomationElement,
    IUIAutomationValuePattern, TreeScope_Descendants, UIA_ControlTypePropertyId,
    UIA_EditControlTypeId, UIA_ValuePatternId,
};

/// Longest address-bar text that is believed (the rest is cut by the caller too).
const MAX_ADDRESS_CHARS: usize = 2048;

pub struct AddressReader {
    uia: IUIAutomation,
    edit: IUIAutomationCondition,
}

impl std::fmt::Debug for AddressReader {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("AddressReader").finish_non_exhaustive()
    }
}

impl AddressReader {
    /// Needs COM on the calling thread; keep the reader on that thread.
    pub fn new() -> Option<Self> {
        // SAFETY: plain COM calls on the current thread; failures give `None`.
        unsafe {
            let _ = CoInitializeEx(None, COINIT_MULTITHREADED);
            let uia: IUIAutomation =
                CoCreateInstance(&CUIAutomation, None, CLSCTX_INPROC_SERVER).ok()?;
            let edit = uia
                .CreatePropertyCondition(
                    UIA_ControlTypePropertyId,
                    &VARIANT::from(UIA_EditControlTypeId.0),
                )
                .ok()?;
            Some(Self { uia, edit })
        }
    }

    /// The text of the address bar of the top-level window `id`.
    pub fn address(&self, id: u64) -> Option<String> {
        // SAFETY: UI Automation calls on a window handle that may vanish at any moment; every
        // call is fallible and a failure is just "unknown".
        unsafe {
            let root = self
                .uia
                .ElementFromHandle(HWND(id as usize as *mut c_void))
                .ok()?;
            let found = root.FindAll(TreeScope_Descendants, &self.edit).ok()?;
            for i in 0..found.Length().ok()? {
                let Ok(el) = found.GetElement(i) else {
                    continue;
                };
                if !is_address_bar(&el) {
                    continue;
                }
                let pattern: IUIAutomationValuePattern =
                    el.GetCurrentPatternAs(UIA_ValuePatternId).ok()?;
                let text = pattern.CurrentValue().ok()?.to_string();
                let text = text.trim();
                return (!text.is_empty() && text.chars().count() <= MAX_ADDRESS_CHARS)
                    .then(|| text.to_owned());
            }
            None
        }
    }
}

/// Chrome and Edge call it "Address and search bar", Firefox's field has the id `urlbar-input`.
fn is_address_bar(el: &IUIAutomationElement) -> bool {
    // SAFETY: property reads on a live element.
    unsafe {
        let name = el
            .CurrentName()
            .map(|n| n.to_string().to_lowercase())
            .unwrap_or_default();
        let id = el
            .CurrentAutomationId()
            .map(|n| n.to_string())
            .unwrap_or_default();
        name.contains("address") || id == "urlbar-input"
    }
}
