<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'key_desc_app_name' => 'Główna nazwa systemu wyświetlana w tytułach kart przeglądarki i nagłówkach.',
    'key_desc_app_name_panel' => 'Nazwa wyświetlana w obrębie warstwy administracyjnej Panel.',
    'key_desc_app_name_helpdesk' => 'Nazwa wyświetlana w portalu obsługi zgłoszeń Helpdesk.',
    'key_desc_app_name_crm' => 'Nazwa wyświetlana w operacyjnym systemie CRM.',
    'key_desc_app_name_shop' => 'Nazwa wyświetlana w warstwie sprzedażowej Sklepu.',
    'key_desc_system_serial_number' =>
        'Unikalny, niezmienny numer seryjny wygenerowany podczas instalacji tej warstwy (tylko do odczytu).',
    'key_desc_app_profile_helpdesk' => 'Niemodyfikowalny identyfikator profilu warstwy Helpdesk.',
    'key_desc_app_profile_shop' => 'Niemodyfikowalny identyfikator profilu warstwy Sklep.',
    'key_desc_default_landing_route' => 'Wewnętrzny adres URL otwierany domyślnie po zalogowaniu użytkownika.',
    'key_desc_default_landing_route_hd' => 'Domyślna ścieżka startowa dla operatorów i klientów Helpdesk.',
    'key_desc_default_theme_guest' => 'Domyślny motyw graficzny prezentowany niezalogowanym użytkownikom.',
    'key_desc_default_theme_authenticated' =>
        'Domyślny motyw graficzny dla zalogowanych użytkowników bez własnego wyboru.',
    'key_desc_default_currency' => 'Podstawowy kod waluty rozliczeniowej ISO 4217 w systemie.',
    'key_desc_timezone' => 'Domyślna strefa czasowa IANA dla dat, harmonogramów i znaczników audytu.',
    'key_desc_session_lifetime_seconds' => 'Maksymalny czas bezczynności w sekundach przed wygaśnięciem sesji.',
    'key_desc_auth_max_login_attempts' => 'Maksymalna liczba błędnych prób logowania przed włączeniem limitu.',
    'key_desc_cron_max_execution_time' => 'Maksymalny dopuszczalny czas trwania pojedynczego zadania CRON w sekundach.',
    'key_desc_datagrid_default_limit' => 'Domyślna liczba rekordów prezentowanych na jednej stronie widoku listy.',
    'key_desc_record_360_timeline_default_limit' =>
        'Początkowa liczba wpisów wyświetlana na jednej stronie w Zintegrowanej osi czasu 360°.',
    'key_desc_record_360_relation_default_limit' =>
        'Domyślny limit rekordów w zakładkach prawej kolumny 360°, powyżej którego pojawia się mini-paginacja.',
    'key_desc_engine_audit_read_log' =>
        'Zapisuje każde wyświetlenie listy i szczegółów rekordu w dzienniku audytu odczytów.',
    'key_desc_audit_retention_days' => 'Liczba dni przechowywania wpisów audytu operacji tworzenia, edycji i usuwania.',
    'key_desc_security_log_retention_days' =>
        'Liczba dni przechowywania logów uwierzytelniania i zdarzeń bezpieczeństwa.',
    'key_desc_record_sections_display_mode' => 'Sposób prezentacji zakładek sekcji wewnątrz formularzy rekordów.',
    'key_desc_mail_sync_interval' => 'Częstotliwość sprawdzania nowych wiadomości pocztowych w tle (w sekundach).',
    'key_desc_global_search_limit' => 'Maksymalna liczba podpowiedzi na moduł w globalnej wyszukiwarce Spotlight.',
    'key_desc_bulk_edit_limit' => 'Maksymalna liczba rekordów możliwych do zmiany w jednej operacji masowej.',
    'key_desc_auth_lockout_enabled' => 'Automatycznie blokuje konto po przekroczeniu progu nieudanych logowań lub MFA.',
    'key_desc_auth_lockout_max_attempts' => 'Liczba błędnych haseł w oknie obserwacji wyzwalająca blokadę konta.',
    'key_desc_auth_lockout_mfa_max_attempts' => 'Liczba błędnych kodów MFA wyzwalająca adaptacyjną blokadę konta.',
    'key_desc_auth_lockout_window_seconds' =>
        'Okno czasowe w sekundach służące do zliczania kolejnych nieudanych prób.',
    'key_desc_auth_lockout_duration_seconds' => 'Czas w sekundach, przez który zablokowane konto pozostaje zawieszone.',
    'key_desc_auth_lockout_ip_threshold' => 'Maksymalna liczba nieudanych prób z jednego adresu IP przed blokadą IP.',
    'key_desc_auth_lockout_allow_self_unlock' =>
        'Pozwala użytkownikowi odblokować konto jednorazowym linkiem wysłanym na e-mail.',
    'key_desc_debug.log_driver' => 'Źródło danych używane do odczytu logów diagnostycznych warstw.',
    'key_desc_debug.log_path' => 'Ścieżka względna wewnątrz katalogu storage/logs dla plików logów.',
    'key_desc_debug.log_path.panel' => 'Bezpieczna ścieżka względna w storage/logs dla logów warstwy Panel.',
    'key_desc_debug.log_path.helpdesk' => 'Bezpieczna ścieżka względna w storage/logs dla logów warstwy Helpdesk.',
    'key_desc_debug.log_path.crm' => 'Bezpieczna ścieżka względna w storage/logs dla logów warstwy CRM.',
    'key_desc_debug.log_path.shop' => 'Bezpieczna ścieżka względna w storage/logs dla logów warstwy Sklep.',
    'key_desc_debug.max_lines_preview' => 'Maksymalna liczba ostatnich wierszy pobierana w podglądzie logów na żywo.',
    'key_desc_debug.capture_sql' => 'Zapisuje wykonywane zapytania SQL oraz ich czas w pliku queries.log.',
    'key_desc_helpdesk_ticket_sla_notify' =>
        'Wysyła automatyczne powiadomienia przy zbliżającym się przekroczeniu czasu SLA.',
    'key_desc_helpdesk_default_priority' => 'Domyślny priorytet nadawany nowym zgłoszeniom w portalu Helpdesk.',
    'key_desc_helpdesk_default_channel' => 'Domyślny kanał wpływu przypisywany nowym zgłoszeniom Helpdesk.',
    'key_desc_shop.company_name' => 'Pełna nazwa firmy prezentowana w stopce sklepu, regulaminach i na fakturach.',
    'key_desc_shop.brand_name' =>
        'Publiczna nazwa marki używana w sufiksie <title> oraz Schema.org Organization.name (z fallbackiem do firmy).',
    'key_desc_shop.company_nip' => 'Numer identyfikacji podatkowej sprzedawcy (NIP lub europejski VAT UE).',
    'key_desc_shop.company_krs' => 'Numer wpisu do KRS lub adnotacja o wpisie do ewidencji CEIDG.',
    'key_desc_shop.company_street' => 'Ulica oraz numer budynku i lokalu siedziby sprzedawcy.',
    'key_desc_shop.company_postal_code' => 'Kod pocztowy zarejestrowanej siedziby sprzedawcy.',
    'key_desc_shop.company_city' => 'Miejscowość zarejestrowanej siedziby sprzedawcy.',
    'key_desc_shop.contact_email' => 'Publiczny adres e-mail biura obsługi wyświetlany w stopce i zakładce kontaktu.',
    'key_desc_shop.contact_phone' => 'Publiczny numer telefonu infolinii wyświetlany w sekcji kontaktu sklepu.',
    'key_desc_shop.support_hours' => 'Informacja o godzinach dostępności wsparcia klienta w sklepie.',
    'key_desc_shop.bank_iban' => 'Numer rachunku bankowego IBAN prezentowany przy płatnościach przelewem.',
    'key_desc_shop.default_locale' => 'Domyślny język sklepu dla odwiedzających bez zapisanej preferencji językowej.',
    'key_desc_shop.default_country' =>
        'Domyślny kod kraju ISO-3166-1 alpha-2, gdy klient nie wybrał kraju i przeglądarka go nie podpowiada.',
    'key_desc_shop.require_terms_acceptance' => 'Wymaga zaznaczenia akceptacji regulaminu przed złożeniem zamówienia.',
    'key_desc_shop.terms_page_slug' => 'Przyjazny slug URL strony CMS zawierającej Regulamin sklepu.',
    'key_desc_shop.privacy_page_slug' => 'Przyjazny slug URL strony CMS z Polityką prywatności i cookies.',
    'key_desc_shop.returns_page_slug' => 'Przyjazny slug URL strony CMS opisującej zwroty i reklamacje.',
    'key_desc_shop.shipping_page_slug' => 'Przyjazny slug URL strony CMS z metodami dostawy i płatności.',
    'key_desc_shop.contact_page_slug' => 'Przyjazny slug URL strony CMS z danymi kontaktowymi sklepu.',
    'key_desc_shop.cookie_banner_enabled' => 'Wyświetla baner zarządzania zgodami na pliki cookies zgodny z RODO.',
    'key_desc_shop.wishlist_enabled' =>
        'Wyświetla skróty listy życzeń w nagłówku, koncie oraz ikonę serca na kartach produktów.',
    'key_desc_shop.newsletter_doi_ttl_hours' =>
        'Czas ważności w godzinach dla linku potwierdzającego zapis Double Opt-In.',
    'key_desc_shop.newsletter_unsub_token_ttl_hours' =>
        'Czas ważności w godzinach dla publicznego linku potwierdzającego wypisanie.',
    'key_desc_shop.newsletter_resend_cooldown_seconds' =>
        'Minimalny odstęp w sekundach pomiędzy ponownymi wysyłkami e-maila potwierdzającego.',
    'key_desc_shop.newsletter_retention_days' =>
        'Liczba dni przechowywania wypisanych lub niepotwierdzonych rekordów zgód newslettera.',
    'key_desc_shop.newsletter_default_category' =>
        'Domyślny kod kategorii ze słownika #221 przypisywany standardowym zapisom w sklepie.',
    'key_label_price_display_mode' => 'Tryb wyświetlania cen (Netto / Brutto)',
    'key_desc_price_display_mode' =>
        'Określa domyślny tryb prezentacji cen katalogowych (brutto lub netto) oraz blokadę przełącznika.',
    'Default to Gross (incl. VAT, switchable)' => 'Domyślnie Brutto (z VAT, z przełącznikiem)',
    'Default to Net (+ VAT, switchable)' => 'Domyślnie Netto (+ VAT, z przełącznikiem)',
    'Gross Only (incl. VAT, switcher disabled)' => 'Tylko Brutto (z VAT, przełącznik ukryty)',
    'Net Only (+ VAT, switcher disabled)' => 'Tylko Netto (+ VAT, przełącznik ukryty)',
    'badge_unused_tier' => 'Nieaktywne w tej warstwie',
    'inactive_no_pricing_module_hint' => 'Nieaktywne (brak włączonego modułu cennikowego w tej warstwie)',
];
