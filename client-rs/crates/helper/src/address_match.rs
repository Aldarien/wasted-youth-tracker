//! Which UI Automation element is the address bar of a browser window. Kept apart from the Windows
//! code so it is tested everywhere.
//!
//! Chrome and Edge name the field "Address and search bar", Firefox and LibreWolf give it the id
//! `urlbar-input` and a name like "Search with DuckDuckGo or enter address". The names follow the
//! browser's language, so the common words for "address" are accepted too.

/// Lower-case fragments of the name of the address bar in the main browser languages.
const NAME_HINTS: [&str; 8] = [
    "address",  // English
    "adress",   // German, French (adresse), Swedish, Dutch (adres is below)
    "adres",    // Dutch, Polish, Turkish
    "direcci",  // Spanish (dirección, direcciones), Catalan (adreça is covered by adre below)
    "adre",     // Catalan, Romanian
    "endere",   // Portuguese (endereço)
    "indirizz", // Italian
    "url",      // some builds call it just "URL"
];

pub fn is_address_bar(name: &str, automation_id: &str) -> bool {
    let id = automation_id.to_lowercase();
    if id == "urlbar-input" || id == "urlbar" {
        return true;
    }
    let name = name.to_lowercase();
    // "url" alone is too short to trust inside a longer name ("Curly braces"): it must be the whole name
    // or a word of it.
    NAME_HINTS
        .iter()
        .filter(|h| **h != "url")
        .any(|h| name.contains(h))
        || name
            .split(|c: char| !c.is_alphanumeric())
            .any(|w| w == "url")
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn chrome_and_edge_names() {
        assert!(is_address_bar("Address and search bar", ""));
        assert!(is_address_bar("Barra de direcciones y de búsqueda", ""));
        assert!(is_address_bar("Barre d’adresse et de recherche", ""));
        assert!(is_address_bar("Adress- und Suchleiste", ""));
        assert!(is_address_bar("Barra de endereço e pesquisa", ""));
        assert!(is_address_bar("Barra degli indirizzi", ""));
    }

    #[test]
    fn firefox_and_librewolf_are_found_by_id_whatever_the_language() {
        assert!(is_address_bar("", "urlbar-input"));
        assert!(is_address_bar(
            "Buscar con DuckDuckGo o ingresar dirección",
            "urlbar-input"
        ));
        assert!(is_address_bar("Algo en otro idioma", "URLBAR-INPUT"));
        assert!(is_address_bar("Buscar o ingresar dirección", ""));
    }

    #[test]
    fn other_edit_fields_are_not_the_address_bar() {
        assert!(!is_address_bar("Search", ""));
        assert!(!is_address_bar("Find in page", "findbar-textbox"));
        assert!(!is_address_bar("Curly braces", ""));
        assert!(is_address_bar("URL", ""));
    }
}
